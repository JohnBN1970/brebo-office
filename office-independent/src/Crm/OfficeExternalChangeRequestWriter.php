<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeExternalChangeRequestWriter
{
    public function __construct(private \PDO $db) {}
    // Caller must authorize registration and commit or roll back the transaction.
    public function register(int $deal,int $actor,string $requester,string $receivedAt,string $reason,string $evidence,array $impact,?string $effectiveStage=null): int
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
        $q=$this->db->prepare("SELECT stage FROM office_crm_opportunities WHERE id=? AND status='open' FOR UPDATE");
        $q->execute([$deal]);
        $storedStage=$q->fetchColumn();
        $stage=$effectiveStage??(string)$storedStage;
        // The locked stored phase remains authoritative for pause/terminal decisions.
        if (!in_array($storedStage,['prospect','opportunity','proposal','negotiation'],true) || !in_array($stage,['proposal','negotiation'],true)) {
            throw new \DomainException('Open Deal in offer or negotiation phase required.');
        }
        // External changes are valid only after a real dispatch, even if the visible phase
        // is derived from the sent quotation while the stored phase remains prospect/opportunity.
        if (getenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED')!=='enabled') throw new \DomainException('Quotation schema not verified.');
        $sent=$this->db->prepare("SELECT id FROM office_quotations WHERE opportunity_id=? AND status='sent' ORDER BY id DESC LIMIT 1 FOR UPDATE");
        $sent->execute([$deal]);
        if (!$sent->fetchColumn()) throw new \DomainException('Sent quotation required.');
        $q=$this->db->prepare('INSERT INTO office_crm_deal_change_requests (opportunity_id,external_requester,received_at,reason,evidence_reference,impact_assessment,registered_by) VALUES (?,?,?,?,?,?,?)');
        if (!$q->execute([$deal,$requester,$receivedAt,$reason,$evidence,json_encode($assessment,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$actor])) throw new \RuntimeException('Request not persisted.');
        $requestId=(int)$this->db->lastInsertId();
        if ($storedStage==='proposal') {
            $update=$this->db->prepare("UPDATE office_crm_opportunities SET stage='negotiation',revision=revision+1 WHERE id=? AND stage='proposal' AND status='open'");
            $update->execute([$deal]);
            if ($update->rowCount()!==1) throw new \RuntimeException('Negotiation transition failed.');
            if (getenv('OFFICE_CRM_DEAL_STAGE_HISTORY_SCHEMA_VERIFIED')==='enabled') {
                $event=$this->db->prepare("INSERT INTO office_crm_opportunity_stage_events (opportunity_id,actor_operator_id,old_stage,new_stage) VALUES (?,?,'proposal','negotiation')");
                $event->execute([$deal,$actor]);
            }
        }
        return $requestId;
    }
}
