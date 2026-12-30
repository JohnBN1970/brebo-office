<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficeApprovedLabourCostPostingService.php';
require_once __DIR__.'/OfficeLabourShiftAggregatePostingService.php';
require_once __DIR__.'/OfficeLabourBudgetDebitPostingService.php';

final class OfficeApprovedHoursFinanceRouter
{
    public function __construct(private PDO $db) {}

    public function postInsideTransaction(
        int $bookingId
    ): void {
        if ($bookingId < 1 ||
            !$this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction required'
            );
        }

        $legacy = getenv(
            'OFFICE_TEST_LABOUR_BUDGET_DEBIT_ENABLED'
        ) === 'enabled';

        $aggregate = getenv(
            'OFFICE_TEST_LABOUR_SHIFT_AGGREGATE_ENABLED'
        ) === 'enabled';

        $actual = getenv(
            'OFFICE_TEST_ACTUAL_LABOUR_COST_POSTING_ENABLED'
        ) === 'enabled';

        if ((int)$legacy +
            (int)$aggregate +
            (int)$actual > 1) {
            throw new DomainException(
                'Conflicting labour posting modes'
            );
        }

        if ($actual) {
            (new OfficeApprovedLabourCostPostingService(
                $this->db
            ))->postInsideTransaction($bookingId);

        } elseif ($aggregate) {
            (new OfficeLabourShiftAggregatePostingService(
                $this->db
            ))->postInsideTransaction($bookingId);

        } elseif ($legacy) {
            (new OfficeLabourBudgetDebitPostingService(
                $this->db
            ))->postInsideTransaction($bookingId);
        }
    }
}
