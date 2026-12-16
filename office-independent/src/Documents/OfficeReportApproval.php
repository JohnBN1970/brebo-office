<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportApproval
{
    public static function submit(
        string $actor,
        int $revision,
        string $snapshot
    ): array {
        if (trim($actor)==='' || $revision<1 || $snapshot==='') {
            throw new \InvalidArgumentException('invalid_submission');
        }

        return [
            'status'=>'submitted',
            'submitted_by'=>$actor,
            'submitted_at'=>gmdate('c'),
            'revision'=>$revision,
            'snapshot_hash'=>hash('sha256',$snapshot)
        ];
    }

    public static function review(
        array $submission,
        string $reviewer,
        int $revision,
        string $snapshot,
        bool $approved,
        string $comment=''
    ): array {
        if (($submission['status']??'')!=='submitted') {
            throw new \RuntimeException('invalid_review_status');
        }

        if (trim($reviewer)===''
            || $reviewer===$submission['submitted_by']) {
            throw new \RuntimeException('four_eyes_required');
        }

        self::assertSnapshot($submission,$revision,$snapshot);

        if (!$approved && trim($comment)==='') {
            throw new \InvalidArgumentException('rejection_reason_required');
        }

        $submission['status']=$approved?'approved':'rejected';
        $submission['reviewed_by']=$reviewer;
        $submission['reviewed_at']=gmdate('c');
        $submission['review_comment']=$comment;

        return $submission;
    }

    public static function assertSnapshot(
        array $approval,
        int $revision,
        string $snapshot
    ): void {
        if (($approval['revision']??0)!==$revision
            || !hash_equals(
                (string)($approval['snapshot_hash']??''),
                hash('sha256',$snapshot)
            )) {
            throw new \RuntimeException('report_revision_changed');
        }
    }

    public static function assertIssuable(
        array $approval,
        int $revision,
        string $snapshot
    ): void {
        if (($approval['status']??'')!=='approved') {
            throw new \RuntimeException('report_not_approved');
        }

        if (empty($approval['reviewed_by'])
            || empty($approval['submitted_by'])
            || $approval['reviewed_by']===$approval['submitted_by']) {
            throw new \RuntimeException('four_eyes_required');
        }

        self::assertSnapshot($approval,$revision,$snapshot);
    }
}
