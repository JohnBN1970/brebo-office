<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeExternalChangeRequestWriter
{
    public function __construct(private \PDO $db) {}
    // Caller must authorize registration and commit or roll back the transaction.
    public function register(int $deal,int $actor,string $requester,string $receivedAt,string $reason,string $evidence,array $impact): int
    {
        if (!$this->db->inTransaction() || min($deal,$actor)<1) throw new \LogicException('Authorized transaction required.');
        $requester=trim($requester); $reason=trim($reason); $evidence=trim($evidence);
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$receivedAt);
        if (!$date || $date->format('Y-m-d H:i:s')!==$receivedAt || $requester==='' || mb_strlen($requester)>255 || $reason==='' || strlen($reason)>60000 || $evidence==='' || mb_strlen($evidence)>512) throw new \InvalidArgumentException('Invalid external request.');
        $assessment=[];
        foreach (['scope','cost','planning'] as $key) {
            if (!is_string($impact[$key]??null) || trim($impact[$key])==='' || mb_strlen($impact[$key])>4000) throw new \InvalidArgumentException('Impact assessment required: '.$key);
            $assessment[$key]=trim($impact[$key]);
        }
        $q=$this->db->prepare('SELECT id FROM office_crm_opportunities WHERE id=? AND status='open' AND stage IN ('proposal','negotiation') FOR UPDATE');
        $q->execute([$deal]);
        if (!$q->fetchColumn()) throw new \DomainException('Open Deal in offer or negotiation phase required.');
        $q=$this->db->prepare('INSERT INTO office_crm_deal_change_requests (opportunity_id,external_requester,received_at,reason,evidence_reference,impact_assessment,registered_by) VALUES (?,?,?,?,?,?,?)');
        if (!$q->execute([$deal,$requester,$receivedAt,$reason,$evidence,json_encode($assessment,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$actor])) throw new \RuntimeException('Request not persisted.');
        return (int)$this->db->lastInsertId();
    }
}
