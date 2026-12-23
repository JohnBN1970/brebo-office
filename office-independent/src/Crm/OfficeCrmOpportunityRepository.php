<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
use PDO;
use InvalidArgumentException;
require_once __DIR__.'/OfficeCrmProjectHandoff.php';
require_once __DIR__.'/OfficeCrmScope.php';

final class OfficeCrmOpportunityRepository {
    public function __construct(private PDO $db) {}
    private const OPEN_FILTER = "o.status='open' AND o.stage IN ('prospect','opportunity','proposal','negotiation','onhold')";
    public function countOpen(?int $actorId=null): int {
        $scope = new OfficeCrmScope($this->db);
        $filter = getenv('OFFICE_BASE_PATH') === '/office'
            ? '1=1'
            : $scope->dealFilter((int)($actorId ?? 0));
        $raw=$this->db->query("SELECT COUNT(*) FROM office_crm_opportunities o JOIN office_crm_relations r ON r.id=o.relation_id WHERE ".self::OPEN_FILTER." AND (".$filter.")")->fetchColumn();
        if ((!is_int($raw)&&!is_string($raw))||!ctype_digit((string)$raw)||(float)$raw>PHP_INT_MAX) throw new \RuntimeException('Deal count unavailable');
        return (int)$raw;
    }
    public function listForViews(bool $openOnly=false,?int $actorId=null): array {
        $filter=$openOnly?self::OPEN_FILTER:"(o.status='open' OR (o.status IN ('closed','won') AND o.stage IN ('won','lost')))";
        $scope = new OfficeCrmScope($this->db);
        $filter = '('.$filter.') AND ('
            .(getenv('OFFICE_BASE_PATH') === '/office'
            ? '1=1'
            : $scope->dealFilter((int)($actorId ?? 0))).')';
        $stmt=$this->db->query("SELECT o.id,o.relation_id,o.title AS name,o.stage,o.next_action,DATE(o.next_action_at) AS due_date,r.display_name AS relation_name FROM office_crm_opportunities o JOIN office_crm_relations r ON r.id=o.relation_id WHERE ".$filter." ORDER BY o.next_action_at IS NULL,o.next_action_at,o.id LIMIT 500");
        $items=$stmt->fetchAll(PDO::FETCH_ASSOC);
        // Derive Intake/Calculatie/Offerte from actual artifacts. Manual terminal states remain explicit.
        if (getenv('OFFICE_CALC_CRM_SCHEMA_VERIFIED')==='enabled'
            && getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')==='enabled') {
            require_once __DIR__.'/OfficeCrmOpportunityProgress.php';
            $items=OfficeCrmOpportunityProgress::enrich($this->db,$items,(int)($actorId??0));
        }
        // Resolve only persisted project links, from either accepted transfer path.
        $handoff = new OfficeCrmProjectHandoff($this->db);
        foreach ($items as &$item) {
            if ($item['stage'] !== 'won') continue;
            try {
                $projectId = $handoff->projectId((int)$item['id']);
                if ($projectId !== null) $item['project_id'] = $projectId;
            } catch (\PDOException $e) {
                // Fail closed in the display: do not claim a project exists.
            }
        }
        unset($item);
        return $items;
    }
    public function create(int $relationId,string $title,?int $contactId=null): int {
        $title=trim($title);
        if ($relationId<1 || $title==='' || mb_strlen($title)>255 || ($contactId!==null && $contactId<1)) throw new InvalidArgumentException('Ongeldige deal.');
        $stmt=$this->db->prepare("INSERT INTO office_crm_opportunities (relation_id,contact_id,title,stage,currency) VALUES (?,?,?,'prospect','EUR')");
        $stmt->execute([$relationId,$contactId,$title]);
        return (int)$this->db->lastInsertId();
    }
    public function transition(int $id,string $from,string $to,?int $actorId=null,?array $evaluation=null,?string $effectiveFrom=null,?int $manualRevision=null,?callable $contractWrite=null): bool {
        $decisionFrom=$effectiveFrom??$from;
        $manual=$manualRevision!==null;
        if ($contractWrite!==null && (!$manual || $to!=='won')) return false;
        if ($manual) {
            require_once __DIR__.'/OfficeDealContract.php';
            if (!OfficeDealContract::enabled() || !$actorId || $manualRevision<1 || $id<1
                || !in_array($from,OfficeDealContract::PHASES,true)
                || !in_array($to,OfficeDealContract::PHASES,true)
                || ($to===$decisionFrom && $contractWrite===null)) return false;
        } elseif ($id<1 || !OfficeCrmFunnel::canTransition($decisionFrom,$to)) return false;
        if (($from==='onhold'||$to==='onhold') && getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')!=='enabled') {
            throw new \DomainException('On hold vereist vastgelegde hervatfase; fasehistorie is niet vrijgegeven.');
        }
        $recordAward=$to==='won' && getenv('OFFICE_CRM_AWARD_HISTORY_SCHEMA_VERIFIED')==='enabled';
         $recordHistory=getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')==='enabled';
        $recordLoss=$to==='lost' && getenv('OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED')==='enabled';
        if ($recordLoss) {
            require_once __DIR__.'/OfficeDealEvaluationPolicy.php';
            if (!$evaluation || !is_string($evaluation['primary']??null) || !is_array($evaluation['reasons']??null) || !is_string($evaluation['explanation']??null) || strlen($evaluation['explanation'])>60000) throw new \DomainException('Verliesreden verplicht.');
            OfficeDealEvaluationPolicy::validateLoss($evaluation['primary'],$evaluation['reasons'],$evaluation['explanation']);
        }
        $recordAwardEvaluation=$to==='won' && getenv('OFFICE_CRM_DEAL_EVALUATION_SCHEMA_VERIFIED')==='enabled';
        $transactional=$recordAward || $recordHistory || $recordLoss || $recordAwardEvaluation;
        if ($transactional) {
            if (!$actorId || $this->db->inTransaction()) throw new \DomainException('Award transaction requires operator');
            $this->db->beginTransaction();
        }
        try {
            if ($transactional) {
                $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
                $actor=$this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 AND can_edit_crm=1'.$lock);
                $actor->execute([$actorId]);
                if (!$actor->fetchColumn()) throw new \DomainException('CRM write permission required');
            }
            $where=$manual ? "revision=? AND ".(in_array($from,['won','lost'],true)?"status IN ('closed',?)":"status='open'") : "status='open'";
            $args=[$to,in_array($to,['won','lost'],true)?'closed':'open',$id,$from];
            if($manual){
                $args[]=$manualRevision;
                if(in_array($from,['won','lost'],true))$args[]=$from;
            }
            $stmt=$this->db->prepare("UPDATE office_crm_opportunities SET stage=?,status=?,revision=revision+1 WHERE id=? AND stage=? AND ".$where);
            $stmt->execute($args);
            $ok=$stmt->rowCount()===1;
            if ($transactional) {
                if ($ok) {
                    if ($contractWrite!==null) $contractWrite();
                    if ($manual && $decisionFrom!==$to) {
                        (new OfficeDealMutationHistory($this->db))->record($id,$actorId,$manualRevision+1,['manual_phase'=>$decisionFrom],['manual_phase'=>$to],'manual');
                    }
                    if ($recordHistory && $decisionFrom!==$to) {
                        $event=$this->db->prepare('INSERT INTO office_crm_opportunity_stage_events (opportunity_id,actor_operator_id,old_stage,new_stage) VALUES (?,?,?,?)');
                        $event->execute([$id,$actorId,$decisionFrom,$to]);
                    }
                    if ($recordAward) {
                    require_once __DIR__.'/OfficeCrmAwardRecorder.php';
                    (new OfficeCrmAwardRecorder($this->db))->record($id,$actorId);
                    }
                    if ($recordLoss) {
                        $event=$this->db->prepare("INSERT INTO office_crm_deal_evaluations (opportunity_id,outcome,primary_reason,reasons_json,explanation,currency,data_version,recorded_by) SELECT id,'lost',?,?,?,currency,revision,? FROM office_crm_opportunities WHERE id=? AND stage='lost'");
                        $event->execute([$evaluation['primary'],json_encode(array_values(array_unique($evaluation['reasons'])),JSON_THROW_ON_ERROR),trim($evaluation['explanation']),$actorId,$id]);
                        if ($event->rowCount()!==1) throw new \RuntimeException('Evaluation not recorded.');
                    }
                    if ($recordAwardEvaluation && $decisionFrom!==$to) {
                        // Until offer release and change completeness are proven, never infer direct award.
                        $event=$this->db->prepare("INSERT INTO office_crm_deal_evaluations (opportunity_id,outcome,primary_reason,reasons_json,explanation,currency,data_version,recorded_by) SELECT id,'won','unknown',?,'',currency,revision,? FROM office_crm_opportunities WHERE id=? AND stage='won'");
                        $event->execute([json_encode(['unknown'],JSON_THROW_ON_ERROR),$actorId,$id]);
                        if ($event->rowCount()!==1) throw new \RuntimeException('Award evaluation not recorded.');
                    }
                    $this->db->commit();
                } else $this->db->rollBack();
            }
            return $ok;
        } catch (\Throwable $e) {
            if ($transactional && $this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
