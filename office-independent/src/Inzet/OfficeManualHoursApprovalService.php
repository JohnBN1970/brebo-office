<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficeManualHoursReviewGuard.php';
require_once __DIR__.'/OfficeManualHoursDailyAllocation.php';
require_once __DIR__.'/OfficeManualHoursOvertimeGuard.php';

final class OfficeManualHoursApprovalService
{
    public function __construct(private PDO $db) {}

    public function approve(
        int $id,
        string $reviewer,
        int $revision,
        string $reason
    ): int {
        $reason = trim($reason);

        if ($reason === '' ||
            mb_strlen($reason,'UTF-8') > 1000) {
            throw new DomainException(
                'Motivatie voor goedkeuring vereist'
            );
        }

        if ($this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction already active'
            );
        }

        $this->db->beginTransaction();

        try {
            $row = (new OfficeManualHoursReviewGuard(
                $this->db
            ))->verify($id,$reviewer,$revision);

            $allocation =
                (new OfficeManualHoursDailyAllocation(
                    $this->db
                ))->calculate(
                    (int)$row['person_id'],
                    $row['work_date'],
                    (int)$row['net_seconds']
                );

            $overtime =
                (new OfficeManualHoursOvertimeGuard(
                    $this->db
                ))->verify($row,$allocation);

            // Financial approval remains blocked until
            // reciprocal overlap and overtime validation
            // have passed integration acceptance.
            throw new DomainException(
                'Manual hours approval not yet released'
            );

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
