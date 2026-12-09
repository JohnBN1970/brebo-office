<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
require_once __DIR__.'/OfficeDealEvaluationPolicy.php';
final class OfficeDealEvaluationChangeWriter
{
    public function __construct(private \PDO $db) {}
    // Caller authorizes the operation and persists the corresponding commercial change in this transaction.
    public function record(int $deal,int $actor,?int $request,string $reason,int $saleDelta,int $costDelta,string $explanation=''): int
    {
        if (!$this->db->inTransaction() || min($deal,$actor)<1) throw new \LogicException('Authorized transaction required.');
        if (!in_array($reason,OfficeDealEvaluationPolicy::CHANGE_REASONS,true) || strlen($explanation)>60000 || ($request!==null && $request<1)) throw new \InvalidArgumentException('Invalid change.');
        if ($reason==='commercial' && $costDelta!==0) throw new \DomainException('Commercial adjustment cannot alter cost basis.');
        $q=$this->db->prepare("SELECT currency FROM office_crm_opportunities WHERE id=? AND status='open' AND stage='negotiation' FOR UPDATE");
        $q->execute([$deal]);
        $currency=$q->fetchColumn();
        if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D',$currency)) throw new \DomainException('Open negotiation required.');
        $q=$this->db->prepare('INSERT INTO office_crm_deal_evaluation_changes (opportunity_id,change_request_id,reason_code,explanation,currency,sale_delta_cents,cost_delta_cents,recorded_by) VALUES (?,?,?,?,?,?,?,?)');
        $q->execute([$deal,$request,$reason,trim($explanation),$currency,$saleDelta,$costDelta,$actor]);
        if ($q->rowCount()!==1) throw new \RuntimeException('Change not recorded.');
        return (int)$this->db->lastInsertId();
    }
}
