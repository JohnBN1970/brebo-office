<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceSnapshotProof
{
    public static function ledger(
        array $proof,
        bool $snapshotCompleted
    ): array {
        $complete =
            $snapshotCompleted &&
            ($proof['ledger_line_count_matches']
                ?? null) === true &&
            ($proof['ledger_lines_compared']
                ?? null) === true &&
            ($proof['ledger_line_identity_matches']
                ?? null) === true &&
            ($proof['ledger_amounts_match']
                ?? null) === true;

        return [
            'ledger_scope_complete'=>$complete,
            'ledger_totals_verified'=>$complete,
            'finance_complete'=>$complete,
            'ledger_snapshot_verified'=>$complete,
        ];
    }
}
