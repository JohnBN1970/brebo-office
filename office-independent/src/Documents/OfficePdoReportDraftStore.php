<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;

final class OfficePdoReportDraftStore implements OfficeReportDraftStore
{
    public function __construct(private readonly PDO $pdo) {}

    public function read(string $contextType, string $contextId, string $reportId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT revision, actor_id, draft_json, created_at FROM office_report_draft_revisions WHERE context_type=? AND context_id=? AND report_id=? ORDER BY revision DESC LIMIT 1');
        $stmt->execute([$contextType, $contextId, $reportId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $row['revision'] = (int)$row['revision'];
        $row['draft'] = json_decode($row['draft_json'], true, 512, JSON_THROW_ON_ERROR);
        unset($row['draft_json']);
        return $row;
    }

    public function append(string $contextType, string $contextId, string $reportId,
        int $expectedRevision, string $actor, array $draft): int
    {
        if ($expectedRevision < 0 || $expectedRevision >= 4294967295) {
            throw new InvalidArgumentException('invalid_report_revision');
        }
        $current = $this->read($contextType, $contextId, $reportId);
        if (($current['revision'] ?? 0) !== $expectedRevision) {
            throw new RuntimeException('report_revision_conflict');
        }
        $next = $expectedRevision + 1;
        $stmt = $this->pdo->prepare('INSERT INTO office_report_draft_revisions (context_type, context_id, report_id, revision, actor_id, draft_json) VALUES (?, ?, ?, ?, ?, ?)');
        try {
            // The composite primary key makes competing appends of the same
            // revision mutually exclusive, including concurrent creation.
            if (!$stmt->execute([$contextType, $contextId, $reportId, $next, $actor, json_encode($draft, JSON_THROW_ON_ERROR)])) {
                if (($stmt->errorInfo()[1] ?? null) === 1062) {
                    throw new RuntimeException('report_revision_conflict');
                }
                throw new RuntimeException('report_revision_write_failed');
            }
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0) === 1062) {
                throw new RuntimeException('report_revision_conflict', 0, $e);
            }
            throw $e;
        }
        return $next;
    }
}
