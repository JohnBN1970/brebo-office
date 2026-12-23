<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceCompleteness
{
    public static function evaluate(array $evidence): array
    {
        $required = [
            'ledger_scope_complete',
            'ledger_totals_verified',
            'procurement_scope_complete',
            'procurement_totals_verified',
            'supplier_mapping_complete',
            'document_verification_complete',
            'allocation_audit_complete',
            'credit_history_complete',
            'credit_booking_supported',
            'consistent_snapshot',
        ];

        $blocking = [];

        foreach ($required as $key) {
            if (($evidence[$key] ?? null) !== true) {
                $blocking[] = $key;
            }
        }

        $review = $evidence['review_count'] ?? null;

        if (!is_int($review) || $review !== 0) {
            $blocking[] = 'unresolved_review';
        }

        $unmatched = $evidence['unmatched_cents'] ?? null;

        if (!is_int($unmatched) || $unmatched !== 0) {
            $blocking[] = 'unmatched_purchase_costs';
        }

        return [
            'finance_complete' =>
                ($evidence['ledger_scope_complete'] ?? null) === true
                && ($evidence['ledger_totals_verified'] ?? null) === true,

            'procurement_complete' =>
                ($evidence['procurement_scope_complete'] ?? null) === true
                && ($evidence['procurement_totals_verified'] ?? null) === true,

            'forecast_ready' => $blocking === [],
            'blocking_reasons' => $blocking,
        ];
    }
}
