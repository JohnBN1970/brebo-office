<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceReceiptReconciliation
{
    public static function combine(
        int $projectId,
        array $financial,
        array $receipts
    ): array {
        if ($projectId < 1 ||
            ($financial['project_id'] ?? null)
                !== $projectId ||
            ($receipts['project_id'] ?? null)
                !== $projectId) {
            throw new DomainException(
                'Reconciliation project mismatch.'
            );
        }

        if (($receipts['receipt_cost_cents'] ?? null)
                !== 0 ||
            ($receipts['commitment_adjustment_cents']
                ?? null) !== 0 ||
            ($receipts['financial_booking_created']
                ?? null) !== false ||
            ($receipts['receipt_evidence_only']
                ?? null) !== true) {
            throw new DomainException(
                'Receipt financial isolation failed.'
            );
        }

        $orders = $receipts['orders'] ?? null;
        $lines = $receipts['lines'] ?? null;
        $review = $receipts['review_lines'] ?? null;

        if (!is_array($orders) ||
            !is_array($lines) ||
            !is_array($review)) {
            throw new DomainException(
                'Receipt evidence incomplete.'
            );
        }

        $result = $financial;

        $result['receipt_evidence'] = [
            'orders'=>$orders,
            'lines'=>$lines,
            'order_count'=>count($orders),
            'order_line_count'=>count($lines),
            'review_lines'=>$review,
            'review_count'=>count($review),
            'receipt_cost_cents'=>0,
            'commitment_adjustment_cents'=>0,
            'financial_booking_created'=>false,
            'consistent_snapshot_verified'=>
                ($receipts['consistent_snapshot_verified']
                    ?? false) === true,
        ];

        return $result;
    }
}
