<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Buildings\OfficeBuildingAudit;
use Brebo\Office\Buildings\OfficeBuildingCreateService;
use Brebo\Office\Buildings\OfficePdokAddressLookup;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeArchiveAddressReview.php';
require_once __DIR__.'/../Buildings/OfficeBuildingCreateService.php';
require_once __DIR__.'/../Buildings/OfficeBuildingAudit.php';

/** Apply a saved source-bound decision to the existing register and audit.
 * No document, relation, project, address-update or invoice creation here.
 */
final class OfficeArchiveBuildingApply
{
    public function __construct(private readonly PDO $db,
        private readonly ?OfficeArchiveAddressReview $review=null,
        private readonly ?OfficePdokAddressLookup $lookup=null) {}

    public static function enabled(): bool
    {
        if (getenv('OFFICE_BASE_PATH')!=='/office-test') return false;
        foreach (['OFFICE_TEST_ARCHIVE_BUILDING_APPLY_ENABLED','OFFICE_TEST_ARCHIVE_UPLOAD_ENABLED',
            'OFFICE_TEST_ARCHIVE_ADDRESS_REVIEW_ENABLED','OFFICE_NATIVE_PROJECTS_ENABLED',
            'OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_BUILDING_CREATE_ENABLED',
            'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED','OFFICE_BUILDING_BAG_SCHEMA_VERIFIED',
            'OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'] as $flag)
            if (getenv($flag)!=='enabled') return false;
        return true;
    }

    private function lockSuffix(): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    }

    private function authorize(int $actor): void
    {
        if (!$this->db->inTransaction()||$actor<1) throw new DomainException('address_apply_forbidden');
        $q=$this->db->prepare('SELECT a.id FROM office_operator_accounts a
            JOIN office_test_site_administrators s ON s.operator_id=a.id
            WHERE a.id=? AND a.active=1 AND a.can_edit_crm=1'.$this->lockSuffix());
        $q->execute([$actor]);
        if ($q->fetchColumn()===false) throw new DomainException('address_apply_forbidden');
    }

    /** Hold the actual existing building and one current write grant until commit. */
    private function target(int $actor,string $id): array
    {
        $lock=$this->lockSuffix();
        $q=$this->db->prepare('SELECT id,building_name,street_address,postal_code,city,bag_id
            FROM office_buildings WHERE id=? AND active=1'.$lock);
        $q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new DomainException('address_apply_target_unavailable');
        $q=$this->db->prepare('SELECT building_id FROM office_building_register_grants WHERE building_id=? AND operator_id=?'.$lock);
        $q->execute([$id,$actor]);
        if ($q->fetchColumn()===false) {
            $q=$this->db->prepare("SELECT pb.building_id FROM office_project_buildings pb
                JOIN office_projects p ON p.id=pb.project_id
                JOIN office_project_memberships m ON m.project_id=p.id
                WHERE pb.building_id=? AND m.operator_id=? AND m.permission='manage' LIMIT 1".$lock);
            $q->execute([$id,$actor]);
            if ($q->fetchColumn()===false) throw new DomainException('address_apply_target_unavailable');
        }
        return $row;
    }

    private function existingReceipt(string $key): ?array
    {
        $expr=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ?"JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.archive_import_key'))"
            :"json_extract(after_json,'$.archive_import_key')";
        $q=$this->db->prepare("SELECT building_id,operator_id,event_type,after_json
            FROM office_building_audit_events WHERE context_type='register'
            AND event_type IN ('created','linked') AND ".$expr."=? ORDER BY id LIMIT 2".$this->lockSuffix());
        $q->execute([$key]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>1) throw new DomainException('address_apply_receipt_conflict');
        return $rows[0]??null;
    }

    /** Stable receipt identity shared with downstream dossier association. */
    private function origin(int $actor,array $context): array
    {
        $e=$context['evidence']??null;$record=$context['record']??null;
        if (!is_array($e)||!is_array($record)||($record['owner']??null)!==(string)$actor
            ||($record['proposal_id']??null)!==($e['id']??null)
            ||($record['source_sha256']??null)!==($e['source_sha256']??null)
            ||($record['import_authorized']??null)!==false
            ||($record['canonical_records_created']??null)!==false
            ||!is_array($record['decision']??null))
            throw new DomainException('address_apply_decision_changed');
        foreach ([$context['archive_sha256']??null,$e['id']??null,$e['source_sha256']??null,
            $record['manifest_sha256']??null,$record['record_hash']??null] as $hash)
            if (!is_string($hash)||!preg_match('/^[a-f0-9]{64}$/D',$hash))
                throw new DomainException('address_apply_decision_changed');
        $decision=$record['decision'];
        if (!in_array($decision['choice']??null,['existing_candidate','new_candidate'],true))
            throw new DomainException('address_apply_not_selected');
        $key=hash('sha256','office-archive-building-v1:'.$context['archive_sha256'].':'.$e['id']);
        return ['key'=>$key,'archive_sha256'=>$context['archive_sha256'],
            'manifest_sha256'=>$record['manifest_sha256'],'proposal_id'=>$e['id'],
            'source_sha256'=>$e['source_sha256'],'decision_hash'=>$record['record_hash'],
            'decision_revision'=>$record['revision'],'choice'=>$decision['choice']];
    }

    public static function projectEnabled(): bool
    {
        return self::enabled() && getenv('OFFICE_TEST_ARCHIVE_PROJECT_ASSOCIATION_ENABLED')==='enabled';
    }

    /** A committed building receipt must still match the current address and rights. */
    private function confirmedBuilding(int $actor,array $context,array $origin): array
    {
        $prior=$this->existingReceipt($origin['key']);
        if ($prior===null) throw new DomainException('archive_project_building_not_confirmed');
        $saved=json_decode((string)$prior['after_json'],true,16,JSON_THROW_ON_ERROR);
        if ((string)$prior['operator_id']!==(string)$actor||($saved['archive_import']??null)!==$origin)
            throw new DomainException('address_apply_receipt_conflict');
        $row=$this->target($actor,(string)$prior['building_id']);
        $decision=$context['record']['decision'];$address=$decision['official_address']??null;
        $normalize=static fn(mixed $v):string=>mb_strtolower(trim((string)preg_replace('/\s+/u',' ',(string)$v)),'UTF-8');
        if (!is_array($address)
            ||$normalize($address['street_address']??null)!==$normalize($row['street_address'])
            ||strtoupper(str_replace(' ','',(string)($address['postal_code']??'')))!==strtoupper(str_replace(' ','',(string)$row['postal_code']))
            ||$normalize($address['city']??null)!==$normalize($row['city'])
            ||(($decision['choice']==='new_candidate'||$decision['match_basis']==='same_bag_address')
                ?$row['bag_id']!==($address['bag_id']??null):!empty($row['bag_id'])))
            throw new DomainException('address_apply_target_changed');
        return $row;
    }

    /**
     * Historical dossier association, not project creation or assignment of a
     * building to a new project. Project membership and existing building link
     * remain authoritative. One reviewed dossier may select one existing project.
     */
    public function projectContext(int $actor,array $context,?string $projectId=null,?string $expected=null,?\Closure $documentTransfer=null): array
    {
        if (!self::projectEnabled()||$this->db->inTransaction()) throw new DomainException('archive_project_not_enabled');
        if (($projectId===null)!==($expected===null)||($projectId!==null
            &&(!preg_match('/^[1-9][0-9]{0,18}$/D',$projectId)||!preg_match('/^[a-f0-9]{64}$/D',$expected))))
            throw new DomainException('archive_project_invalid_selection');
        $origin=$this->origin($actor,$context);
        $candidate=$context['evidence']['candidate_id']??null;$dossier=$context['dossier']??null;
        if (!is_string($candidate)||!preg_match('/^[a-f0-9]{64}$/D',$candidate)
            ||!is_array($dossier)||($dossier['candidate_id']??null)!==$candidate)
            throw new DomainException('archive_project_dossier_review_required');
        $key=hash('sha256','office-archive-project-v1:'.$origin['archive_sha256'].':'.$candidate);
        $this->db->beginTransaction();
        try {
            $this->authorize($actor);
            $building=$this->confirmedBuilding($actor,$context,$origin);
            $buildingId=(string)$building['id'];
            $lock=$this->lockSuffix();
            $q=$this->db->prepare("SELECT p.id,p.code,p.title,p.status,m.permission
                FROM office_projects p JOIN office_project_buildings pb ON pb.project_id=p.id
                JOIN office_project_memberships m ON m.project_id=p.id
                WHERE pb.building_id=? AND m.operator_id=? AND m.permission IN ('read','manage')
                ORDER BY p.id LIMIT 51".$lock);
            $q->execute([$buildingId,$actor]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            $limited=count($rows)>50;$projects=[];$selected=null;
            foreach (array_slice($rows,0,50) as $p) {
                $p['id']=(string)$p['id'];$p['can_confirm']=$p['permission']==='manage';unset($p['permission']);
                $p['fingerprint']=OfficeArchiveAddressReview::fingerprint(['project'=>$p,'building_id'=>$buildingId,
                    'manifest_sha256'=>$origin['manifest_sha256'],'candidate_id'=>$candidate]);
                $projects[]=$p;
                if ($p['id']===$projectId) $selected=$p;
            }
            $expr=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ?"JSON_UNQUOTE(JSON_EXTRACT(after_json,'$.archive_project_key'))"
                :"json_extract(after_json,'$.archive_project_key')";
            $q=$this->db->prepare("SELECT building_id,context_id,after_json FROM office_building_audit_events
                WHERE context_type='project' AND event_type='linked' AND ".$expr."=? ORDER BY id LIMIT 2".$lock);
            $q->execute([$key]);$receipts=$q->fetchAll(PDO::FETCH_ASSOC);
            if (count($receipts)>1) throw new DomainException('archive_project_receipt_conflict');
            $receipt=$receipts[0]??null;
            $prior=null;
            if ($receipt!==null) {
                $json=json_decode((string)$receipt['after_json'],true,16,JSON_THROW_ON_ERROR);
                $prior=$json['archive_project']??null;
                if (!is_array($prior)||($prior['key']??null)!==$key
                    ||($prior['archive_sha256']??null)!==$origin['archive_sha256']
                    ||($prior['candidate_id']??null)!==$candidate
                    ||($prior['manifest_sha256']??null)!==$origin['manifest_sha256']
                    ||($prior['project_id']??null)!==(string)$receipt['context_id'])
                    throw new DomainException('archive_project_receipt_conflict');
            }
            if ($projectId===null) {
                if ($documentTransfer!==null) throw new DomainException('archive_document_project_required');
                $visiblePrior=null;
                foreach ($projects as $p) if ($prior!==null&&$p['id']===$prior['project_id']) $visiblePrior=$p['id'];
                $this->db->commit();
                return ['state'=>'project_candidates','building_id'=>$buildingId,'dossier'=>$dossier,
                    'projects'=>$projects,'match_limit_reached'=>$limited,'association_exists'=>$prior!==null,
                    'associated_project_id'=>$visiblePrior,'documents_linked'=>false];
            }
            if ($limited||$selected===null||!$selected['can_confirm']
                ||!hash_equals($selected['fingerprint'],$expected))
                throw new DomainException('archive_project_selection_changed_or_forbidden');
            if ($prior!==null) {
                if ($prior['project_id']!==$projectId) throw new DomainException('archive_project_already_associated');
                if ($documentTransfer!==null) {
                    if (($prior['building_receipt_key']??null)!==$origin['key']||($prior['decision_hash']??null)!==$origin['decision_hash'])
                        throw new DomainException('archive_document_association_changed');
                    $result=$documentTransfer((int)$projectId);
                    $this->db->commit();
                    return $result;
                }
                $this->db->commit();
                return ['state'=>'already_associated','project_id'=>$projectId,'documents_linked'=>false];
            }
            if ($documentTransfer!==null) throw new DomainException('archive_document_project_required');
            $association=['key'=>$key,'archive_sha256'=>$origin['archive_sha256'],
                'candidate_id'=>$candidate,'manifest_sha256'=>$origin['manifest_sha256'],
                'project_id'=>$projectId,'building_id'=>$buildingId,'building_receipt_key'=>$origin['key'],
                'source_sha256'=>$origin['source_sha256'],'decision_hash'=>$origin['decision_hash'],
                'project_fingerprint'=>$expected];
            $after=['archive_project_key'=>$key,'archive_project'=>$association];
            (new OfficeBuildingAudit($this->db))->record((int)$buildingId,$actor,'linked','project',(int)$projectId,null,$after);
            $this->db->commit();
            return ['state'=>'associated','project_id'=>$projectId,'documents_linked'=>false];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    /** Only call from OfficeArchiveUpload::withAddressDecision, with trusted context. */
    public function apply(int $actor,array $context): array
    {
        if (!self::enabled()||$this->db->inTransaction()) throw new DomainException('address_apply_not_enabled');
        $origin=$this->origin($actor,$context);
        $key=$origin['key'];$e=$context['evidence'];$decision=$context['record']['decision'];
        $this->db->beginTransaction();
        try {
            $this->authorize($actor);
            // The canonical audit is the receipt. An interrupted HTTP response
            // cannot produce a second creation/link on retry.
            $prior=$this->existingReceipt($key);
            if ($prior!==null) {
                $saved=json_decode((string)$prior['after_json'],true,16,JSON_THROW_ON_ERROR);
                if ((string)$prior['operator_id']!==(string)$actor||($saved['archive_import']??null)!==$origin)
                    throw new DomainException('address_apply_receipt_conflict');
                $this->target($actor,(string)$prior['building_id']);
                $this->db->commit();
                return ['state'=>'already_applied','building_id'=>(string)$prior['building_id'],
                    'created'=>$prior['event_type']==='created'];
            }
            $review=($this->review??new OfficeArchiveAddressReview($this->db,$this->lookup))->review($actor,$e);
            $fresh=OfficeArchiveAddressReview::decision($decision['choice'],$decision['building_id'],
                $decision['reason'],$decision['review_fingerprint'],$review);
            // Compare the entire saved snapshot, including selected target and
            // address. No invisible fallback to a different object.
            if ($fresh!==$decision) throw new DomainException('address_apply_decision_changed');
            $this->authorize($actor);
            if ($decision['choice']==='new_candidate') {
                $address=$fresh['official_address'];
                // Unique BAG key is the existing hard identity boundary.
                // Belgian new creation needs a separate canonical verified
                // identity writer; do not silently create an unverified record.
                if ($address['source']!=='nl'||!is_string($address['bag_id']))
                    throw new DomainException('address_apply_new_flemish_not_ready');
                $name=$address['street_address'];
                if (strlen($name)>160) throw new DomainException('address_apply_name_review_required');
                $input=['building_name'=>$name,'bag_id'=>$address['bag_id'],
                    'street_address'=>$address['street_address'],'postal_code'=>$address['postal_code'],'city'=>$address['city']];
                $id=(new OfficeBuildingCreateService($this->db,$this->lookup))->createForOperatorInTransaction(
                    $input,$actor,static fn()=>true,$origin,$address);
                $created=true;
            } else {
                $id=$fresh['building_id'];
                $row=$this->target($actor,$id);
                $address=$fresh['official_address'];
                $basis=$fresh['match_basis'];
                $match=['id'=>(string)$row['id'],'name'=>$row['building_name'],
                    'street_address'=>$row['street_address'],'postal_code'=>$row['postal_code'],
                    'city'=>$row['city'],'basis'=>$basis];
                if (!hash_equals($fresh['target_fingerprint'],OfficeArchiveAddressReview::fingerprint($match))
                    ||($basis==='same_bag_address'&&$row['bag_id']!==$address['bag_id'])
                    ||($basis==='same_address_components'&&!empty($row['bag_id'])))
                    throw new DomainException('address_apply_target_changed');
                // This confirms the archive address-to-building association in
                // the existing audit only. No project/document link is implied.
                $after=$row;
                $after['archive_import_key']=$key;
                $after['archive_import']=$origin;
                (new OfficeBuildingAudit($this->db))->record((int)$id,$actor,'linked','register',null,$row,$after);
                $created=false;
            }
            $this->db->commit();
            return ['state'=>'applied','building_id'=>(string)$id,'created'=>$created];
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }
}
