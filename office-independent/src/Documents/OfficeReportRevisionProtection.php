<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportRevisionProtection
{
    public static function assertEditable(
        ?string $approvalStatus
    ):void {
        if (!in_array(
            $approvalStatus,
            [null,'rejected'],
            true
        )) {
            throw new \RuntimeException(
                'report_revision_locked'
            );
        }
    }

    public static function assertNewRevision(
        int $current,
        int $expected,
        int $next
    ):void {
        if ($current<0
            || $expected!==$current
            || $next!==$current+1) {
            throw new \RuntimeException(
                'report_revision_conflict'
            );
        }
    }
}
