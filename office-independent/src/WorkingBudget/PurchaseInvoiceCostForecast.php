<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceCostForecast
{
    private static function add(int $a, int $b): int
    {
        if ($a < 0 || $b < 0 || $a > PHP_INT_MAX - $b) {
            throw new \OverflowException(
                'Invalid financial total.'
            );
        }

        return $a + $b;
    }

    private static function amount(
        mixed $value
    ): int {
        if (!is_int($value) || $value < 0) {
            throw new \InvalidArgumentException(
                'Invalid financial amount.'
            );
        }

        return $value;
    }

    public static function calculate(
        ?int $budget,
        ?int $contract,
        ?int $posted,
        array $reconciliation,
        array $remaining
    ): array {
        foreach ([$budget, $contract, $posted] as $value) {
            if ($value !== null) {
                self::amount($value);
            }
        }

        $awarded = self::amount(
            $reconciliation['awarded_cents'] ?? null
        );

        $purchasePosted = self::amount(
            $reconciliation['posted_purchase_cents'] ?? null
        );

        $matched = self::amount(
            $reconciliation['matched_purchase_cents'] ?? null
        );

        $unmatched = self::amount(
            $reconciliation['unmatched_purchase_cents'] ?? null
        );

        if ($matched > $purchasePosted ||
            $purchasePosted - $matched !== $unmatched) {
            throw new \DomainException(
                'Purchase reconciliation does not balance.'
            );
        }

        $provisionalOpen = self::amount(
            $reconciliation['provisional_open_cents'] ?? null
        );

        $labor = self::amount(
            $remaining['labor_cents'] ?? null
        );

        $material = self::amount(
            $remaining['material_cents'] ?? null
        );

        $other = self::amount(
            $remaining['other_cents'] ?? null
        );

        $outsideOrders = self::add(
            self::add($labor, $material),
            $other
        );

        $reasons = [];

        if ($budget === null) {
            $reasons[] = 'budget_missing';
        }

        if ($posted === null) {
            $reasons[] = 'posted_costs_missing';
        }

        if ($posted !== null &&
            $posted < $purchasePosted) {
            $reasons[] = 'posted_costs_do_not_reconcile';
        }

        if (($reconciliation['finance_complete'] ?? false)
            !== true) {
            $reasons[] = 'finance_incomplete';
        }

        if (($reconciliation['procurement_complete'] ?? false)
            !== true) {
            $reasons[] = 'procurement_incomplete';
        }

        if (($reconciliation['matching_complete'] ?? false)
            !== true || $unmatched !== 0) {
            $reasons[] = 'invoice_matching_incomplete';
        }

        if (($reconciliation['credit_booking_supported'] ?? false)
            !== true) {
            $reasons[] = 'credit_booking_incomplete';
        }

        if (($reconciliation['forecast_ready'] ?? false)
            !== true) {
            $reasons[] = 'reconciliation_provisional';
        }

        $reviewCount = self::amount(
            $reconciliation['review_count'] ?? null
        );

        if ($reviewCount > 0) {
            $reasons[] = 'open_review_items';
        }

        $open = $reconciliation['open_commitment_cents']
            ?? null;

        if ($open === null) {
            $reasons[] = 'verified_open_commitment_missing';
        } else {
            self::amount($open);

            if ($open !== $provisionalOpen) {
                $reasons[] = 'commitment_totals_differ';
            }
        }

        $ready = $reasons === [];

        $provisionalForecast = null;

        if ($posted !== null &&
            $posted >= $purchasePosted) {
            $provisionalForecast = self::add(
                self::add($posted, $provisionalOpen),
                $outsideOrders
            );
        }

        $forecast = $ready
            ? self::add(
                self::add($posted, $open),
                $outsideOrders
            )
            : null;

        return [
            'state' => $ready
                ? 'verified'
                : 'provisional',

            'forecast_ready' => $ready,

            'budget_cents' => $budget,
            'contract_cents' => $contract,
            'posted_cents' => $posted,

            'awarded_cents' => $awarded,
            'posted_purchase_cents' => $purchasePosted,
            'matched_purchase_cents' => $matched,
            'unmatched_purchase_cents' => $unmatched,

            'open_commitment_cents' => $ready
                ? $open
                : null,

            'provisional_open_cents' => $provisionalOpen,

            'remaining_labor_cents' => $labor,
            'remaining_material_cents' => $material,
            'remaining_other_cents' => $other,

            'remaining_outside_orders_cents'
                => $outsideOrders,

            'forecast_cents' => $forecast,

            'provisional_forecast_cents'
                => $provisionalForecast,

            'budget_space_cents' =>
                $forecast !== null && $budget !== null
                    ? $budget - $forecast
                    : null,

            'expected_margin_cents' =>
                $forecast !== null && $contract !== null
                    ? $contract - $forecast
                    : null,

            'provisional_budget_space_cents' =>
                $provisionalForecast !== null &&
                $budget !== null
                    ? $budget - $provisionalForecast
                    : null,

            'provisional_margin_cents' =>
                $provisionalForecast !== null &&
                $contract !== null
                    ? $contract - $provisionalForecast
                    : null,

            'review_count' => $reviewCount,
            'blocking_reasons' => $reasons,
        ];
    }
}
