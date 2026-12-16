<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use PDO;

/** Internal CRM registration, separate from read-only provider credentials and staging grants. */
final class OfficeTwelveBuildAutoLead
{
    private const LIMIT=1000;
    public function __construct(private readonly PDO $db) {}

    /** Exact active native source and existing schema required. No fabricated verified human link. */
    public function check(): int
    {
        if(PHP_SAPI!=='cli'||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$this->db->inTransaction()
            ||$this->db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new \RuntimeException('TWELVEBUILD_AUTO_TEST_DB_REQUIRED');
        $source=$this->db->query("SELECT id FROM office_crm_lead_sources WHERE code='platform' AND BINARY code='platform' AND active=1")->fetchAll(PDO::FETCH_COLUMN);
        if(count($source)!==1||(int)$source[0]<1)throw new \RuntimeException('TWELVEBUILD_AUTO_SOURCE_UNAVAILABLE');
        foreach([
            'SELECT external_id,lead_id FROM office_twelvebuild_auto_lead_links LIMIT 0',
            'SELECT id,source_id,external_reference,title,stage,status FROM office_crm_leads LIMIT 0',
            'SELECT lead_id,actor_operator_id,event_type,new_stage,note FROM office_crm_lead_events LIMIT 0',
            'SELECT id,source,source_request_id FROM office_intake_requests LIMIT 0',
            'SELECT intake_id,lead_id,verified_by,verified_at FROM office_intake_lead_links LIMIT 0',
            'SELECT id,chamber_of_commerce FROM office_crm_relations LIMIT 0',
            'SELECT generation,last_success_at,recent_count FROM office_twelvebuild_sync_state WHERE id=1',
            'SELECT external_id,collection,project_name,contractor_name,contractor_coc,seen_generation FROM office_twelvebuild_invitations LIMIT 0',
        ] as $sql)$this->db->query($sql);
        $keys=$this->db->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_twelvebuild_auto_lead_links'
            AND NON_UNIQUE=0 AND SUB_PART IS NULL ORDER BY INDEX_NAME,SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC);
        if($keys!==[['INDEX_NAME'=>'PRIMARY','COLUMN_NAME'=>'external_id'],['INDEX_NAME'=>'uq_twelvebuild_auto_lead','COLUMN_NAME'=>'lead_id']])
            throw new \RuntimeException('TWELVEBUILD_AUTO_UNIQUE_KEYS_UNVERIFIED');
        if((int)$this->db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND ENGINE='InnoDB' AND TABLE_NAME IN ('office_twelvebuild_auto_lead_links','office_crm_leads','office_crm_lead_events',
            'office_twelvebuild_sync_state','office_twelvebuild_invitations')")->fetchColumn()!==5)
            throw new \RuntimeException('TWELVEBUILD_AUTO_TRANSACTION_ENGINE_UNVERIFIED');
        return (int)$source[0];
    }

    private function exists(string $sql,array $params): bool
    {
        $q=$this->db->prepare($sql);$q->execute($params);return $q->fetchColumn()!==false;
    }

    /** Same source lock as sync and human handoff; one transaction covers lead, event and unique source link. */
    public function registerCurrent(): array
    {
        $source=$this->check();
        if((int)$this->db->query("SELECT GET_LOCK('office_test_twelvebuild_sync',0)")->fetchColumn()!==1)
            throw new \RuntimeException('TWELVEBUILD_AUTO_SOURCE_BUSY');
        try {
            $this->db->beginTransaction();
            if(!$this->exists("SELECT id FROM office_crm_lead_sources WHERE id=? AND BINARY code='platform' AND active=1 FOR UPDATE",[$source]))
                throw new \RuntimeException('TWELVEBUILD_AUTO_SOURCE_UNAVAILABLE');
            $state=$this->db->query('SELECT generation,last_success_at,recent_count FROM office_twelvebuild_sync_state WHERE id=1 FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
            if(!is_array($state)||(int)$state['generation']<1||$state['last_success_at']===null||(int)$state['recent_count']>self::LIMIT)
                throw new \RuntimeException('TWELVEBUILD_AUTO_SNAPSHOT_UNAVAILABLE');
            $q=$this->db->prepare("SELECT external_id,project_name,contractor_name,contractor_coc FROM office_twelvebuild_invitations
                WHERE collection='recent' AND seen_generation=? ORDER BY external_id LIMIT ".(self::LIMIT+1));
            $q->execute([$state['generation']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(count($rows)!==(int)$state['recent_count']||count($rows)>self::LIMIT)
                throw new \RuntimeException('TWELVEBUILD_AUTO_SNAPSHOT_INCONSISTENT');
            $stats=['created'=>0,'already_registered'=>0,'review_required'=>0];
            foreach($rows as $row){
                $id=$row['external_id'];
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,127}$/D',$id))throw new \RuntimeException('TWELVEBUILD_AUTO_ID_INVALID');
                if($this->exists('SELECT lead_id FROM office_twelvebuild_auto_lead_links WHERE external_id=?',[$id])){
                    $stats['already_registered']++;continue;
                }
                $reference='12build:'.$id;
                $canonical='twelvebuild:'.hash('sha256',$reference);
                // Human-reviewed intake is a separate existing workflow. Never create a competing lead.
                if($this->exists("SELECT id FROM office_intake_requests WHERE BINARY source='twelvebuild' AND BINARY source_request_id=? LIMIT 1",[$canonical])
                    ||$this->exists('SELECT id FROM office_crm_leads WHERE BINARY external_reference=? LIMIT 1',[$reference])){
                    $stats['review_required']++;continue;
                }
                // Follow the existing CRM policy: do not create a new lead for a possible known customer.
                // Exact KvK across every relation status; absent/invalid values also require human review.
                $coc=$row['contractor_coc'];
                if(!is_string($coc)||preg_match('/^[0-9]{8}$/D',$coc)!==1
                    ||$this->exists('SELECT id FROM office_crm_relations WHERE chamber_of_commerce=? AND BINARY chamber_of_commerce=? LIMIT 1',[$coc,$coc])){
                    $stats['review_required']++;continue;
                }
                $title=$row['project_name'];
                if(!is_string($title)||trim($title)===''||!mb_check_encoding($title,'UTF-8')||mb_strlen($title,'UTF-8')>255
                    ||preg_match('/[\x00-\x1f\x7f]/',$title))throw new \RuntimeException('TWELVEBUILD_AUTO_TITLE_INVALID');
                $description="Automatisch ontvangen via 12Build. Bronreferentie: ".$reference
                    ."\nAannemer (bronwaarde): ".($row['contractor_name']??'Niet opgegeven')
                    ."\nKvK (bronwaarde): ".$coc."\nIdentiteit, discipline en opvolging nog te beoordelen.";
                $insert=$this->db->prepare("INSERT INTO office_crm_leads
                    (source_id,source_detail,external_reference,title,description,stage,status)
                    VALUES (?,'12Build',?,?,?,'new','active')");
                $insert->execute([$source,$reference,$title,$description]);
                $lead=(int)$this->db->lastInsertId();
                if($lead<1)throw new \RuntimeException('TWELVEBUILD_AUTO_LEAD_ID_UNAVAILABLE');
                $event=$this->db->prepare("INSERT INTO office_crm_lead_events
                    (lead_id,actor_operator_id,event_type,new_stage,note) VALUES (?,NULL,'created','new',?)");
                $event->execute([$lead,'Automatisch aangemaakt door de 12Build-leadservice; geen menselijke identiteitsverificatie. '.$reference]);
                $link=$this->db->prepare('INSERT INTO office_twelvebuild_auto_lead_links(external_id,lead_id) VALUES (?,?)');
                $link->execute([$id,$lead]);
                $stats['created']++;
            }
            $this->db->commit();
            return $stats;
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }finally{
            $this->db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')");
        }
    }
}
