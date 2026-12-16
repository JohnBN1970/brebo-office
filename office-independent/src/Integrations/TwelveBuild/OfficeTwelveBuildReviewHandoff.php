<?php
declare(strict_types=1);

namespace Brebo\Office\Integrations\TwelveBuild;

use Brebo\Office\Intake\OfficeCanonicalIntakeAdapter;
use Brebo\Office\Intake\OfficeCanonicalIntakeRepository;
use Brebo\Office\Intake\WebsiteCrmOperatorContext;
use Brebo\Office\Marketing\OfficeMarketingAccess;
use Brebo\Office\Marketing\OfficeMarketingAvailability;
use PDO;

/** Explicit reviewed registration into the existing canonical intake, not a second lead writer. */
final class OfficeTwelveBuildReviewHandoff
{
    public function __construct(private readonly PDO $db) {}

    public static function enabled(): bool
    {
        return OfficeMarketingAvailability::enabled()
            && OfficeMarketingAvailability::intakeLinkReady()
            && getenv('OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_TWELVEBUILD_CRM_HANDOFF_ENABLED')==='enabled';
    }

    /** Fingerprint the actual displayed business fields, not just the provider timestamp. */
    public static function fingerprint(array $row): string
    {
        $fields=['external_id','collection','source_status','source_last_updated','project_name','contractor_name','contractor_coc'];
        $values=[];
        foreach($fields as $field){
            $value=$row[$field]??null;
            if($value!==null&&!is_string($value))throw new \InvalidArgumentException('Invalid reviewed source field.');
            $values[$field]=$value;
        }
        if(!is_string($values['external_id'])||!preg_match('/^[1-9][0-9]{0,127}$/D',$values['external_id'])
            ||$values['collection']!=='recent'||!is_string($values['source_status'])
            ||!is_string($values['source_last_updated'])||!preg_match('/^[0-9]{1,20}$/D',$values['source_last_updated'])
            ||!is_string($values['project_name'])||trim($values['project_name'])==='')throw new \InvalidArgumentException('Invalid reviewed source record.');
        return hash('sha256',json_encode($values,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
    }

    public static function reviewEnvelope(array $row,string $expectedFingerprint,array $disciplines,bool $confirmed): array
    {
        if(!$confirmed||!preg_match('/^[a-f0-9]{64}$/D',$expectedFingerprint)
            ||!hash_equals(self::fingerprint($row),$expectedFingerprint))throw new \DomainException('Review no longer matches the current invitation.');
        require_once __DIR__.'/OfficeTwelveBuildIntakeDraft.php';
        $draft=OfficeTwelveBuildIntakeDraft::fromMappedInvitation([
            'external_id'=>$row['external_id'],'title'=>$row['project_name'],
        ],$disciplines);
        if(!is_array($draft['envelope']))throw new \InvalidArgumentException('Choose a discipline before review.');
        // KvK recognition remains a suggestion. The existing verified lead-link
        // flow performs the separate human identity check. No local id is inferred.
        return $draft['envelope'];
    }

    public function register(WebsiteCrmOperatorContext $operator,string $externalId,string $expectedFingerprint,array $disciplines,bool $confirmed): int
    {
        $operator->requireCrmEdit();
        if(!self::enabled()||$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql'
            ||$this->db->inTransaction()||!preg_match('/^[1-9][0-9]{0,127}$/D',$externalId)
            ||!preg_match('/^[1-9][0-9]{0,18}$/D',$operator->operatorId)||!$confirmed)throw new \DomainException('12Build handoff not authorized.');
        $permission=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1 LIMIT 1');
        $permission->execute([$operator->operatorId]);
        if($permission->fetchColumn()===false||!(new OfficeMarketingAccess($this->db))->allows($operator->operatorId,'review'))
            throw new \DomainException('12Build handoff not authorized.');
        // Same named lock as the read-only synchronization worker; a changing
        // source cannot pass the review check and be registered afterwards.
        if((int)$this->db->query("SELECT GET_LOCK('office_test_twelvebuild_sync',0)")->fetchColumn()!==1)
            throw new \DomainException('Synchronization in progress.');
        try{
            // A previously automatic source association must not be handed to a
            // different lead through the legacy human-link flow.
            if(getenv('OFFICE_TWELVEBUILD_AUTO_LEADS_SCHEMA_VERIFIED')==='enabled'){
                $existing=$this->db->prepare('SELECT lead_id FROM office_twelvebuild_auto_lead_links WHERE external_id=?');
                $existing->execute([$externalId]);
                if($existing->fetchColumn()!==false)throw new \DomainException('Invitation already has an automatic CRM lead.');
            }
            $query=$this->db->prepare("SELECT i.external_id,i.collection,i.source_status,i.source_last_updated,i.project_name,i.contractor_name,i.contractor_coc
                FROM office_twelvebuild_invitations i JOIN office_twelvebuild_sync_state s ON s.id=1 AND s.generation=i.seen_generation
                WHERE s.generation>0 AND s.last_success_at IS NOT NULL AND i.collection='recent' AND i.external_id=?");
            $query->execute([$externalId]);
            $row=$query->fetch(PDO::FETCH_ASSOC);
            if(!is_array($row)||$row['external_id']!==$externalId)throw new \DomainException('Current invitation no longer available.');
            $envelope=self::reviewEnvelope($row,$expectedFingerprint,$disciplines,$confirmed);
            foreach(['OfficeDisciplineCatalog.php','OfficeProcessBlueprint.php','OfficeIntakeProcessPlan.php','OfficeCanonicalIntakeRepository.php','OfficeCanonicalIntakeAdapter.php'] as $file)
                require_once dirname(__DIR__,2).'/Intake/'.$file;
            // Unique (source,source_request_id) + canonical retry conflict handling
            // remain the only durable request identity. No duplicate lead creation.
            return OfficeCanonicalIntakeAdapter::register(new OfficeCanonicalIntakeRepository($this->db),$envelope);
        }finally{
            $this->db->query("SELECT RELEASE_LOCK('office_test_twelvebuild_sync')");
        }
    }
}
