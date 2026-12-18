<?php
declare(strict_types=1);
namespace Brebo\Office\Process;

use PDO;
use RuntimeException;
use InvalidArgumentException;

/**
 * Persists supplementary FR-201 facts without duplicating lead master data.
 * Caller MUST authenticate operator, authorize lead access and validate CSRF.
 */
final class OfficeFr201Repository
{
    public function __construct(private readonly PDO $db) {}

    /** @return array{revision:int,data:array<string,string>} */
    public function load(int $leadId): array
    {
        if ($leadId < 1) throw new InvalidArgumentException('Invalid lead');
        $query = $this->db->prepare('SELECT revision,data_json FROM office_crm_lead_fr201 WHERE lead_id=?');
        $query->execute([$leadId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['revision'=>0,'data'=>[]];
        $data = json_decode((string)$row['data_json'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) throw new RuntimeException('Invalid FR-201 data');
        return ['revision'=>(int)$row['revision'],'data'=>$data];
    }

    /**
     * Expected revision 0 creates the supplement; later writes require exact
     * revision match. Every accepted change appends an immutable audit snapshot.
     */
    public function save(int $leadId, string $actor, int $expectedRevision, array $values, string $reason, string $decision = ''): int
    {
        if ($leadId < 1 || trim($actor) === '' || $expectedRevision < 0 || trim($reason) === ''
            || mb_strlen($reason, 'UTF-8') > 500) {
            throw new InvalidArgumentException('Missing identity, revision or change reason');
        }
        require_once __DIR__.'/OfficeFr201Intake.php';
        require_once __DIR__.'/OfficeLeadQualification.php';
        require_once __DIR__.'/OfficeLeadQualificationReview.php';
        $allowed = OfficeFr201Intake::fields();
        // CRM master facts must be edited in CRM, not silently overridden here.
        $masterFields = ['channel','source_reference','contact_name','contact_email','customer_question','relation_id','owner_user_id','received_at'];
        $data = [];
        foreach ($values as $key => $value) {
            if (is_string($key) && isset(OfficeLeadQualificationReview::FIELDS[$key])) {
                $data[$key] = OfficeLeadQualificationReview::normalize($key,$value);
                continue;
            }
            if (is_string($key) && OfficeLeadQualification::accepts($key)) {
                $data[$key] = OfficeLeadQualification::normalize($key,$value);
                continue;
            }
            if (!array_key_exists($key, $allowed) || in_array($key, $masterFields, true)
                || !is_string($value) || mb_strlen($value, 'UTF-8') > 10000) {
                throw new InvalidArgumentException('Invalid FR-201 field');
            }
            $data[$key] = trim($value);
        }
        $lock=' FOR UPDATE';
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
            $dbs=$this->db->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC);
            if(count($dbs)!==1||$dbs[0]['file']!=='') throw new RuntimeException('In-memory fixture required');
            $lock='';
        }
        $this->db->beginTransaction();
        try {
            // Serialize with the existing lead conversion and recheck current ownership.
            $lead=$this->db->prepare("SELECT owner_operator_id,stage FROM office_crm_leads WHERE id=? AND status='active' AND converted_opportunity_id IS NULL".$lock);
            $lead->execute([$leadId]);
            $leadRow=$lead->fetch(PDO::FETCH_ASSOC);
            $owner=$leadRow['owner_operator_id']??false;
            if ($owner===false || !hash_equals($actor,(string)$owner)) throw new RuntimeException('Lead niet meer bewerkbaar');
            // Merge partial updates with the locked stored supplement.
            // Missing browser fields must never erase earlier intake facts.
            $locked=$this->db->prepare($lock===''?'SELECT revision,data_json FROM office_crm_lead_fr201 WHERE lead_id=?':'SELECT revision,data_json FROM office_crm_lead_fr201 WHERE lead_id=? FOR UPDATE');
            $locked->execute([$leadId]);
            $current=$locked->fetch(PDO::FETCH_ASSOC);
            if ($current !== false && $expectedRevision === 0) {
                throw new RuntimeException('FR-201 bestaat al; ververs het formulier');
            }
            if ($current === false && $expectedRevision !== 0) {
                throw new RuntimeException('FR-201 revision no longer exists');
            }
            if ($current !== false && (int)$current['revision'] !== $expectedRevision) {
                throw new RuntimeException('FR-201 is gewijzigd; ververs het formulier');
            }
            if ($current !== false) {
                $existing=json_decode((string)$current['data_json'],true,512,JSON_THROW_ON_ERROR);
                if (!is_array($existing)) throw new RuntimeException('Invalid stored FR-201 data');
                $data=array_replace($existing,$data);
            }
            $review = $decision!=='' || array_intersect_key($values,OfficeLeadQualificationReview::FIELDS)!==[];
            if ($review || isset($data['decision'])) {
                $permission=$this->db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1'.$lock);
                $permission->execute([$actor]);
                if (!$permission->fetchColumn()) throw new RuntimeException('Geen CRM-schrijfrecht');
                $relation=OfficeLeadQualificationReview::relation($this->db,$leadId,true);
                $identity=OfficeLeadQualificationReview::identity($relation);
                if (($data['cir_identity']??$identity)!==$identity && (($data['cir_status']??'unknown')!=='unknown'||($data['debtt_status']??'unknown')!=='unknown')) {
                    throw new InvalidArgumentException('Wis oude controle bij gewijzigde relatie-identiteit');
                }
                OfficeLeadQualificationReview::checks($data,$relation);
                $data['cir_identity']=$identity;
                if (($data['cir_status']??'unknown')==='unknown') foreach (['cir_date','cir_reference'] as $key) unset($data[$key]);
                if (($data['debtt_status']??'unknown')==='unknown') foreach (['debtt_date','debtt_result'] as $key) unset($data[$key]);
                foreach (['decision','decision_actor','decision_at','decision_reason','decision_relation','decision_identity','decision_lead'] as $key) unset($data[$key]);
                if ($decision!=='') {
                    if (!isset(OfficeLeadQualificationReview::DECISIONS[$decision])||($decision==='continue'&&(!$relation||OfficeLeadQualification::services($data)===[]))) throw new InvalidArgumentException('Besluit vereist actieve relatie en diensten');
                    $data['decision']=$decision;
                    $data['decision_actor']=$actor;
                    $data['decision_at']=gmdate('c');
                    $data['decision_reason']=trim($reason);
                    $data['decision_relation']=(string)($relation['id']??'');
                    $data['decision_identity']=$identity;
                    $data['decision_lead']=OfficeLeadQualificationReview::leadFingerprint($this->db,$leadId);
                    $stage=OfficeLeadQualificationReview::STAGES[$decision];
                    if ($stage!==$leadRow['stage']) {
                        $q=$this->db->prepare('UPDATE office_crm_leads SET stage=? WHERE id=?');
                        $q->execute([$stage,$leadId]);
                        $q=$this->db->prepare("INSERT INTO office_crm_lead_events (lead_id,actor_operator_id,event_type,old_stage,new_stage,note) VALUES (?,?,'stage_changed',?,?,?)");
                        $q->execute([$leadId,$actor,$leadRow['stage'],$stage,trim($reason)]);
                    }
                }
            }
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($expectedRevision === 0) {
                $stmt = $this->db->prepare('INSERT INTO office_crm_lead_fr201 (lead_id,revision,data_json,updated_by) VALUES (?,1,?,?)');
                $stmt->execute([$leadId,$json,$actor]);
                $revision = 1;
            } else {
                $stmt = $this->db->prepare('UPDATE office_crm_lead_fr201 SET revision=revision+1,data_json=?,updated_by=? WHERE lead_id=? AND revision=?');
                $stmt->execute([$json,$actor,$leadId,$expectedRevision]);
                if ($stmt->rowCount() !== 1) throw new RuntimeException('FR-201 is gewijzigd; ververs het formulier');
                $revision = $expectedRevision + 1;
            }
            $event = $this->db->prepare('INSERT INTO office_crm_lead_fr201_events (lead_id,revision,actor_operator_id,reason,data_json) VALUES (?,?,?,?,?)');
            $event->execute([$leadId,$revision,$actor,trim($reason),$json]);
            $this->db->commit();
            return $revision;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}

