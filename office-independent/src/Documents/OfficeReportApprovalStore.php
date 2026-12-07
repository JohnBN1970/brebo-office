<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApprovalStore
{
    public function __construct(
        private readonly \PDO $pdo
    ) {}

    private function requireTransaction():void
    {
        if (!$this->pdo->inTransaction()) {
            throw new \RuntimeException('transaction_required');
        }
    }

    private function snapshot(
        string $type,
        string $id,
        string $report,
        int $revision
    ):string {
        $this->requireTransaction();

        $query=$this->pdo->prepare(
            'SELECT revision,draft_json
             FROM office_report_draft_revisions
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
             ORDER BY revision DESC
             LIMIT 1 FOR UPDATE'
        );

        $query->execute([$type,$id,$report]);

        $row=$query->fetch(\PDO::FETCH_ASSOC);

        if (!$row || (int)$row['revision']!==$revision) {
            throw new \RuntimeException('report_revision_changed');
        }

        return $row['draft_json'];
    }

    public function submit(
        string $type,
        string $id,
        string $report,
        int $revision,
        string $actor
    ):array {
        $snapshot=$this->snapshot(
            $type,$id,$report,$revision
        );

        $approval=OfficeReportApproval::submit(
            $actor,$revision,$snapshot
        );

        $query=$this->pdo->prepare(
            'INSERT INTO office_report_approvals
             (
                context_type,context_id,report_id,
                revision,status,snapshot_hash,
                submitted_by,submitted_at
             )
             VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(6))'
        );

        $query->execute([
            $type,$id,$report,$revision,
            $approval['status'],
            $approval['snapshot_hash'],
            $actor
        ]);

        return $approval;
    }

    public function review(
        string $type,
        string $id,
        string $report,
        int $revision,
        string $reviewer,
        bool $approved,
        string $comment=''
    ):array {
        $snapshot=$this->snapshot(
            $type,$id,$report,$revision
        );

        $query=$this->pdo->prepare(
            'SELECT *
             FROM office_report_approvals
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?
             FOR UPDATE'
        );

        $query->execute([$type,$id,$report,$revision]);

        $row=$query->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            throw new \RuntimeException('approval_not_found');
        }

        $row['revision']=(int)$row['revision'];

        require_once __DIR__.'/OfficeReportApprovalAuthorization.php';

        $authors=$this->pdo->prepare(
            'SELECT DISTINCT actor_id
             FROM office_report_draft_revisions
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision<=?'
        );

        $authors->execute([$type,$id,$report,$revision]);

        foreach ($authors->fetchAll(\PDO::FETCH_COLUMN) as $author) {
            OfficeReportApprovalAuthorization::requireIndependentReviewer(
                $reviewer,
                (string)$author,
                (string)$row['submitted_by']
            );
        }

        $result=OfficeReportApproval::review(
            $row,$reviewer,$revision,$snapshot,
            $approved,$comment
        );

        $update=$this->pdo->prepare(
            'UPDATE office_report_approvals
             SET status=?,
                 reviewed_by=?,
                 reviewed_at=UTC_TIMESTAMP(6),
                 review_comment=?
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?
               AND status=\'submitted\''
        );

        $update->execute([
            $result['status'],
            $reviewer,$comment,
            $type,$id,$report,$revision
        ]);

        if ($update->rowCount()!==1) {
            throw new \RuntimeException('approval_conflict');
        }

        return $result;
    }
}
