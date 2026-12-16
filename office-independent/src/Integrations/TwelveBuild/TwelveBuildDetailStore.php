<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use PDO;

/** Separate bounded source-details reader. Main invitation import and CRM never depend on it. */
final class TwelveBuildDetailStore
{
    private const MAX_PER_RUN=20;
    private const MAX_SECONDS=180;
    public function __construct(private readonly PDO $db){}

    public function check(): void
    {
        if(PHP_SAPI!=='cli'||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'||$this->db->inTransaction()
            ||$this->db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')
            throw new \RuntimeException('TWELVEBUILD_DETAILS_TEST_DB_REQUIRED');
        $this->db->query('SELECT external_id,source_last_updated,source_collection,seen_generation,fetched_at,payload_json FROM office_twelvebuild_details LIMIT 0');
        $this->db->query('SELECT generation,last_success_at FROM office_twelvebuild_sync_state WHERE id=1');
        $this->db->query('SELECT external_id,source_last_updated,collection,seen_generation FROM office_twelvebuild_invitations LIMIT 0');
    }

    public function synchronize(TwelveBuildInvitations $api): array
    {
        $this->check();
        if((int)$this->db->query("SELECT GET_LOCK('office_test_twelvebuild_details',0)")->fetchColumn()!==1)
            throw new \RuntimeException('TWELVEBUILD_DETAILS_BUSY');
        try{
            $start=microtime(true);
            $state=$this->db->query('SELECT generation,last_success_at,recent_count,archive_count FROM office_twelvebuild_sync_state WHERE id=1')->fetch(PDO::FETCH_ASSOC);
            if(!is_array($state)||(int)$state['generation']<1||$state['last_success_at']===null)
                throw new \RuntimeException('TWELVEBUILD_DETAILS_SOURCE_UNAVAILABLE');
            $recent=$api->all('recent');$archive=$api->all('archive');
            $merged=TwelveBuildInvitationMapping::combine($recent,$archive);
            $raw=[];$normalized=[];
            foreach($merged as $mapped)$normalized['id:'.$mapped['external_id']]=$mapped;
            foreach(['recent'=>$recent,'archive'=>$archive] as $group=>$rows){
                foreach($rows as $row){
                    $mapped=TwelveBuildInvitationMapping::fromRow($row,$group);
                    $key='id:'.$mapped['external_id'];
                    if(($normalized[$key]??null)===$mapped&&!isset($raw[$key]))$raw[$key]=$row;
                }
            }
            $query=$this->db->prepare("SELECT i.external_id,i.source_last_updated,i.collection,i.seen_generation,
                d.source_last_updated AS detail_revision,d.source_collection AS detail_collection,d.fetched_at
                FROM office_twelvebuild_invitations i LEFT JOIN office_twelvebuild_details d ON d.external_id=i.external_id
                WHERE i.seen_generation=? AND (d.external_id IS NULL OR d.source_last_updated<>i.source_last_updated
                  OR d.source_collection<>i.collection OR d.fetched_at<UTC_TIMESTAMP()-INTERVAL 1 DAY
                  OR (i.collection='recent' AND d.fetched_at<UTC_TIMESTAMP()-INTERVAL 10 MINUTE))
                ORDER BY CASE WHEN d.external_id IS NULL THEN 0
                    WHEN d.source_last_updated<>i.source_last_updated OR d.source_collection<>i.collection THEN 1 ELSE 2 END,
                    d.fetched_at,i.external_id LIMIT ".(self::MAX_PER_RUN+1));
            $query->execute([$state['generation']]);$candidates=$query->fetchAll(PDO::FETCH_ASSOC);
            $stats=['synced'=>0,'documents'=>0,'messages'=>0,'attachments'=>0,'failed'=>0,'deferred'=>0,
                'failed_documents'=>0,'failed_messages'=>0,'failed_mapping'=>0,'failed_publish'=>0];
            foreach($candidates as $index=>$saved){
                if($index>=self::MAX_PER_RUN||microtime(true)-$start>self::MAX_SECONDS){$stats['deferred']++;continue;}
                $id=$saved['external_id'];$key='id:'.$id;$mapped=$normalized[$key]??null;
                if(!is_array($mapped)||!isset($raw[$key])||$mapped['source_last_updated']!==$saved['source_last_updated']
                    ||$mapped['collection']!==$saved['collection']){$stats['deferred']++;continue;}
                $stage='documents';
                try{
                    $documents=$api->projectDocuments($id);
                    $stage='messages';$messages=$api->communication($id);
                    $stage='mapping';$payload=TwelveBuildDetailMapping::build($raw[$key],$documents,$messages);
                    $stage='publish';
                    if(!$this->publish($saved,$payload)){$stats['deferred']++;continue;}
                    $stats['synced']++;
                    $stats['documents']+=count($payload['documents']);$stats['messages']+=count($payload['communication']);
                    foreach($payload['communication'] as $message)$stats['attachments']+=count($message['attachments']);
                }catch(\Throwable){$stats['failed']++;$stats['failed_'.$stage]++;}
            }
            return $stats;
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_details')");}
    }

    /** The source revision and generation must still match. No half-written detail or stale overwrite. */
    private function publish(array $saved,array $payload): bool
    {
        if((int)$this->db->query("SELECT GET_LOCK('office_test_twelvebuild_sync',0)")->fetchColumn()!==1)return false;
        try{
            $this->db->beginTransaction();
            $q=$this->db->prepare('SELECT i.external_id,i.source_last_updated,i.collection,i.seen_generation
                FROM office_twelvebuild_invitations i JOIN office_twelvebuild_sync_state s
                ON s.id=1 AND s.generation=i.seen_generation WHERE i.external_id=? FOR UPDATE');
            $q->execute([$saved['external_id']]);$current=$q->fetch(PDO::FETCH_ASSOC);
            if(!is_array($current)||$current['external_id']!==$saved['external_id']
                ||$current['source_last_updated']!==$saved['source_last_updated']||$current['collection']!==$saved['collection']
                ||(string)$current['seen_generation']!==(string)$saved['seen_generation']){
                $this->db->rollBack();return false;
            }
            if($payload['invitation']['id']!==$current['external_id']||$payload['invitation']['lastUpdated']!==$current['source_last_updated'])
                throw new \UnexpectedValueException('12Build detail revision mismatch.');
            $q=$this->db->prepare('INSERT INTO office_twelvebuild_details
                (external_id,source_last_updated,source_collection,seen_generation,fetched_at,payload_json)
                VALUES (?,?,?,?,UTC_TIMESTAMP(),?) ON DUPLICATE KEY UPDATE
                source_last_updated=VALUES(source_last_updated),source_collection=VALUES(source_collection),
                seen_generation=VALUES(seen_generation),fetched_at=VALUES(fetched_at),payload_json=VALUES(payload_json)');
            $q->execute([$current['external_id'],$current['source_last_updated'],$current['collection'],$current['seen_generation'],TwelveBuildDetailMapping::encode($payload)]);
            $this->db->commit();return true;
        }catch(\Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();throw $error;
        }finally{$this->db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')");}
    }
}
