<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceReceiptDashboard
{
    public static function project(
        array $snapshot
    ): array {
        $evidence = $snapshot['receipt_evidence']
            ?? null;

        if ($evidence === null) {
            return [
                'available'=>false,
                'status'=>'unavailable',
            ];
        }

        if (($evidence['receipt_cost_cents']
                ?? null) !== 0 ||
            ($evidence['commitment_adjustment_cents']
                ?? null) !== 0 ||
            ($evidence['financial_booking_created']
                ?? null) !== false) {
            throw new DomainException(
                'Receipt financial isolation failed.'
            );
        }

        $orders = $evidence['orders'] ?? null;
        $lines = $evidence['lines'] ?? null;

        if (!is_array($orders) ||
            !is_array($lines)) {
            throw new DomainException(
                'Receipt evidence incomplete.'
            );
        }

        $counts = [
            'order_count'=>count($orders),
            'order_line_count'=>count($lines),
            'received_orders'=>0,
            'partial_orders'=>0,
            'pending_orders'=>0,
            'excess_orders'=>0,
            'received_lines'=>0,
            'partial_lines'=>0,
            'pending_lines'=>0,
            'excess_lines'=>0,
        ];

        $states = [];

        foreach ($orders as $order) {
            $id = $order['order_id'] ?? null;

            if (!is_int($id) ||
                $id < 1 ||
                isset($states[$id])) {
                throw new DomainException(
                    'Invalid receipt order identity.'
                );
            }

            $states[$id] = [
                'received'=>0,
                'partially_received'=>0,
                'not_received'=>0,
                'excess'=>0,
            ];
        }

        $map = [
            'received'=>'received_lines',
            'partially_received'=>'partial_lines',
            'not_received'=>'pending_lines',
            'excess'=>'excess_lines',
        ];

        foreach ($lines as $line) {
            $id = $line['order_id'] ?? null;
            $status = $line['status'] ?? '';

            if (!is_int($id) ||
                !isset($states[$id]) ||
                !isset($map[$status])) {
                throw new DomainException(
                    'Invalid receipt line state.'
                );
            }

            $states[$id][$status]++;
            $counts[$map[$status]]++;
        }

        foreach ($states as $state) {
            if (array_sum($state) === 0) {
                throw new DomainException(
                    'Order has no receipt lines.'
                );
            }

            if ($state['excess'] > 0) {
                $counts['excess_orders']++;
            } elseif (
                $state['received'] ===
                array_sum($state)
            ) {
                $counts['received_orders']++;
            } elseif (
                $state['not_received'] ===
                array_sum($state)
            ) {
                $counts['pending_orders']++;
            } else {
                $counts['partial_orders']++;
            }
        }

        $review = $evidence['review_lines'] ?? [];

        if (!is_array($review)) {
            throw new DomainException(
                'Invalid receipt review evidence.'
            );
        }

        return array_merge(
            $counts,
            [
                'available'=>true,
                'status'=>count($review)>0
                    ? 'review_required'
                    : 'available',
                'review_count'=>count($review),
                'review_lines'=>$review,
                'receipt_cost_cents'=>0,
                'commitment_adjustment_cents'=>0,
                'financial_booking_created'=>false,
                'snapshot_verified'=>
                    ($evidence[
                        'consistent_snapshot_verified'
                    ] ?? false) === true,
            ]
        );
    }
}
