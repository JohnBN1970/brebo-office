<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceProcurementCompleteness
{
    private static function index(array $orders): array
    {
        $result = [];
        $usedLines = [];

        foreach ($orders as $order) {
            $id = $order['order_id'] ?? null;
            $amount = $order['awarded_cents'] ?? null;
            $lines = $order['order_line_ids'] ?? null;

            if (!is_int($id) || $id <= 0 ||
                isset($result[$id]) ||
                !is_int($amount) || $amount < 0 ||
                !is_array($lines) || $lines === []) {
                throw new DomainException(
                    'Invalid procurement order.'
                );
            }

            foreach ($lines as $line) {
                if (!is_int($line) || $line <= 0 ||
                    isset($usedLines[$line])) {
                    throw new DomainException(
                        'Duplicate or invalid order line.'
                    );
                }

                $usedLines[$line] = true;
            }

            sort($lines,SORT_NUMERIC);

            $result[$id] = [
                'amount' => $amount,
                'lines' => $lines,
            ];
        }

        ksort($result);

        return $result;
    }

    public static function compare(
        array $canonical,
        array $projected,
        bool $scopeVerified,
        bool $totalsVerified,
        bool $consistentSnapshot
    ): array {
        $expected = self::index($canonical);
        $actual = self::index($projected);

        $matches = $expected === $actual;

        $scopeComplete =
            $scopeVerified &&
            $consistentSnapshot &&
            $matches;

        $amountsComplete =
            $scopeComplete &&
            $totalsVerified;

        return [
            'procurement_scope_complete' =>
                $scopeComplete,
            'procurement_totals_verified' =>
                $amountsComplete,
            'procurement_complete' =>
                $scopeComplete && $amountsComplete,
            'order_projection_matches' =>
                $matches,
        ];
    }
}
