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

    public function listReports(string $contextType,string $contextId): array
    {
        $stmt=$this->pdo->prepare(
            'SELECT report_id,MAX(revision) AS revision,
                    MAX(created_at) AS updated_at
             FROM office_report_draft_revisions
             WHERE context_type=? AND context_id=?
             GROUP BY report_id
             ORDER BY updated_at DESC,report_id ASC'
        );
        $stmt->execute([$contextType,$contextId]);
        $reports=$stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($reports as &$report) {
            $saved=$this->read(
                $contextType,$contextId,$report['report_id']
            );

            $draft=$saved['draft']??[];

            $report['title']=$draft['title']
                ??$report['report_id'];

            $report['report_type']=$draft['report_type']
                ??'free';
        }

        unset($report);
        return $reports;
    }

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
        if ($contextType !== 'deal') {
            if (!$this->approvalProtectionEnabled()) {
                return $this->appendRevision(
                    $contextType,$contextId,$reportId,
                    $expectedRevision,$actor,$draft
                );
            }

            $ownsTransaction=!$this->pdo->inTransaction();

            if ($ownsTransaction) {
                $this->pdo->beginTransaction();
            }

            try {
                $revision=$this->appendRevision(
                    $contextType,$contextId,$reportId,
                    $expectedRevision,$actor,$draft
                );

                if ($ownsTransaction) {
                    $this->pdo->commit();
                }

                return $revision;

            } catch (\Throwable $error) {
                if ($ownsTransaction && $this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }

                throw $error;
            }
        }

        if ($this->pdo->inTransaction()) {
            throw new RuntimeException('report_transaction_conflict');
        }

        $this->pdo->beginTransaction();

        try {
            $lock = $this->pdo->prepare(
                'SELECT stage,status FROM office_crm_opportunities WHERE id=? FOR UPDATE'
            );
            $lock->execute([$contextId]);
            $deal = $lock->fetch(PDO::FETCH_ASSOC);

            if (!is_array($deal)
                || $deal['status'] !== 'open'
                || in_array($deal['stage'], ['won','lost'], true)) {
                throw new RuntimeException('report_deal_locked');
            }

            foreach ([
                'SELECT 1 FROM office_crm_direct_project_transfers WHERE opportunity_id=?',
                'SELECT 1 FROM office_calc_crm_acceptance_transfers WHERE crm_opportunity_id=?'
            ] as $sql) {
                $transfer = $this->pdo->prepare($sql);
                $transfer->execute([$contextId]);

                if ($transfer->fetchColumn() !== false) {
                    throw new RuntimeException('report_deal_locked');
                }
            }

            $revision = $this->appendRevision(
                $contextType, $contextId, $reportId,
                $expectedRevision, $actor, $draft
            );

            $this->pdo->commit();
            return $revision;

        } catch (\Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function approvalProtectionEnabled():bool
    {
        return getenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED')==='enabled';
    }

    private function lockEditableRevision(
        string $type,
        string $id,
        string $report,
        int $expected
    ):void {
        if (!$this->pdo->inTransaction()) {
            throw new RuntimeException('transaction_required');
        }

        $query=$this->pdo->prepare(
            'SELECT revision
             FROM office_report_draft_revisions
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
             ORDER BY revision DESC
             LIMIT 1 FOR UPDATE'
        );

        $query->execute([$type,$id,$report]);

        $current=$query->fetchColumn();
        $current=$current===false?0:(int)$current;

        if ($current!==$expected) {
            throw new RuntimeException('report_revision_conflict');
        }

        if ($current===0) {
            return;
        }

        $query=$this->pdo->prepare(
            'SELECT status
             FROM office_report_approvals
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?
             FOR UPDATE'
        );

        $query->execute([$type,$id,$report,$current]);

        $status=$query->fetchColumn();

        require_once __DIR__.'/OfficeReportRevisionProtection.php';

        OfficeReportRevisionProtection::assertEditable(
            $status===false?null:(string)$status
        );
    }

    private function appendRevision(
        string $contextType, string $contextId, string $reportId,
        int $expectedRevision, string $actor, array $draft
    ): int {
        if ($expectedRevision < 0 || $expectedRevision >= 4294967295) {
            throw new InvalidArgumentException('invalid_report_revision');
        }
        if ($this->approvalProtectionEnabled()) {
            $this->lockEditableRevision(
                $contextType,$contextId,$reportId,
                $expectedRevision
            );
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
