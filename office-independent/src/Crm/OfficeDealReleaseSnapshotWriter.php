<?php
declare(strict_types=1);
namespace Brebo\Office\Crm;
final class OfficeDealReleaseSnapshotWriter
{
    public function __construct(private \PDO $db) {}
    // Caller authorizes release and constructs the authoritative persisted snapshot in this transaction.
    public function append(int $deal,int $actor,int $expectedVersion,array $snapshot): int
    {
        if (!$this->db->inTransaction() || min($deal,$actor)<1 || $expectedVersion<0 || !$snapshot) throw new \LogicException('Authorized release transaction required.');
        $q=$this->db->prepare('SELECT revision FROM office_crm_opportunities WHERE id=? FOR UPDATE');
        $q->execute([$deal]);
        $version=$q->fetchColumn();
        if ($version===false || (int)$version!==$expectedVersion) throw new \DomainException('Deal version mismatch.');
        $q=$this->db->prepare('SELECT release_sequence,formal_revision FROM office_crm_deal_release_snapshots WHERE opportunity_id=? ORDER BY release_sequence DESC LIMIT 1 FOR UPDATE');
        $q->execute([$deal]);
        $previous=$q->fetch(\PDO::FETCH_ASSOC);
        $q=$this->db->prepare('SELECT formal_revision,change_request_id FROM office_crm_deal_revision_events WHERE opportunity_id=? ORDER BY formal_revision DESC LIMIT 1 FOR UPDATE');
        $q->execute([$deal]);
        $event=$q->fetch(\PDO::FETCH_ASSOC);
        $revision=max((int)($previous['formal_revision']??0),(int)($event['formal_revision']??0));
        $sequence=(int)($previous['release_sequence']??0)+1;
        $request=$event && (int)$event['formal_revision']===$revision ? (int)$event['change_request_id'] : null;
        $json=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);
        $q=$this->db->prepare('INSERT INTO office_crm_deal_release_snapshots (opportunity_id,formal_revision,release_sequence,data_version,change_request_id,snapshot_json,snapshot_sha256,released_by) VALUES (?,?,?,?,?,?,?,?)');
        if (!$q->execute([$deal,$revision,$sequence,$expectedVersion,$request,$json,hash('sha256',$json),$actor])) throw new \RuntimeException('Release snapshot not persisted.');
        return $sequence;
    }
}
