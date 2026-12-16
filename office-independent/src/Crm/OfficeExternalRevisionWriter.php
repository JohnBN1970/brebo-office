<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
require_once __DIR__.'/OfficeExternalRevisionGuard.php';
final class OfficeExternalRevisionWriter
{
    public function __construct(private \PDO $db) {}
    // Caller must authorize the actor and perform the actual recall in the same transaction.
    public function recordRecall(int $deal,int $requestId,int $actor): int
    {
        if (!$this->db->inTransaction() || min($deal,$requestId,$actor)<1) throw new \LogicException('Authorized transaction required.');
        $q=$this->db->prepare('SELECT id FROM office_crm_opportunities WHERE id=? FOR UPDATE');
        $q->execute([$deal]);
        if (!$q->fetchColumn()) throw new \DomainException('Deal missing.');
        $q=$this->db->prepare('SELECT * FROM office_crm_deal_change_requests WHERE opportunity_id=? AND id=? FOR UPDATE');
        $q->execute([$deal,$requestId]);
        $request=$q->fetch(\PDO::FETCH_ASSOC);
        $q=$this->db->prepare('SELECT * FROM office_crm_deal_release_snapshots WHERE opportunity_id=? ORDER BY release_sequence DESC LIMIT 1 FOR UPDATE');
        $q->execute([$deal]);
        $release=$q->fetch(\PDO::FETCH_ASSOC);
        if (!$request || !$release) throw new \DomainException('Request or release missing.');
        $q=$this->db->prepare('SELECT MAX(formal_revision) FROM office_crm_deal_revision_events WHERE opportunity_id=?');
        $q->execute([$deal]);
        $current=max((int)$q->fetchColumn(),(int)$release['formal_revision']);
        $next=OfficeExternalRevisionGuard::validate($request,$release,$deal,$current);
        $q=$this->db->prepare('INSERT INTO office_crm_deal_revision_events (opportunity_id,change_request_id,previous_release_id,formal_revision,recalled_by) VALUES (?,?,?,?,?)');
        if (!$q->execute([$deal,$requestId,$release['id'],$next,$actor])) throw new \RuntimeException('Revision event not persisted.');
        return $next;
    }
}
