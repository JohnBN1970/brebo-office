<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceLedgerCompleteness
{
    private static function index(array $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            $amount = $row['net_cents'] ?? null;
            $kind = $row['source_kind'] ?? null;

            if (!is_int($id) || $id <= 0 ||
                isset($result[$id]) ||
                !is_int($amount) ||
                !in_array($kind, [
                    'purchase',
                    'purchase_credit',
                ], true) ||
                ($kind === 'purchase' && $amount < 0) ||
                ($kind === 'purchase_credit' && $amount > 0)) {
                throw new DomainException(
                    'Invalid canonical purchase line.'
                );
            }

            $result[$id] = [$kind, $amount];
        }

        ksort($result);

        return $result;
    }

    private static function total(array $rows): int
    {
        $total = 0;

        foreach ($rows as [, $amount]) {
            if (($amount > 0 &&
                 $total > PHP_INT_MAX - $amount) ||
                ($amount < 0 &&
                 $total < PHP_INT_MIN - $amount)) {
                throw new DomainException(
                    'Purchase total overflow.'
                );
            }

            $total += $amount;
        }

        return $total;
    }

    public static function compare(
        array $canonical,
        array $visible,
        bool $canonicalScopeVerified,
        bool $consistentSnapshot
    ): array {
        $expected = self::index($canonical);
        $actual = self::index($visible);

        $same = $expected === $actual;

        $expectedTotal = self::total($expected);
        $actualTotal = self::total($actual);

        $scopeComplete =
            $canonicalScopeVerified &&
            $consistentSnapshot &&
            $same;

        $totalsVerified =
            $scopeComplete &&
            $expectedTotal === $actualTotal;

        return [
            'ledger_line_identity_matches' => $same,
            'ledger_amounts_match' =>
                $expectedTotal === $actualTotal,
            'ledger_scope_complete' => $scopeComplete,
            'ledger_totals_verified' => $totalsVerified,
            'consistent_snapshot' => $consistentSnapshot,
            'finance_complete' =>
                $scopeComplete && $totalsVerified,
        ];
    }
}
