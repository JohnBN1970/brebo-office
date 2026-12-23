<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

final class PurchaseInvoiceReceiptProjection
{
    private static function integer(
        mixed $value,
        int $minimum = 0
    ): int {
        $number = filter_var(
            $value,
            FILTER_VALIDATE_INT
        );

        if ($number === false ||
            $number < $minimum) {
            throw new DomainException(
                'Invalid receipt quantity or identity.'
            );
        }

        return $number;
    }

    private static function add(
        int $a,
        int $b
    ): int {
        if ($a > PHP_INT_MAX - $b) {
            throw new DomainException(
                'Receipt quantity overflow.'
            );
        }

        return $a + $b;
    }

    public static function project(
        int $projectId,
        array $orderLines,
        array $receipts
    ): array {
        if ($projectId < 1) {
            throw new DomainException(
                'Invalid project.'
            );
        }

        $lines = [];
        $orders = [];
        $seen = [];
        $keys = [];
        $review = [];

        foreach ($orderLines as $row) {
            $id = self::integer(
                $row['order_line_id'] ?? null,1
            );

            $order = self::integer(
                $row['order_id'] ?? null,1
            );

            if (self::integer(
                $row['project_id'] ?? null,1
            ) !== $projectId ||
                isset($lines[$id])) {
                throw new DomainException(
                    'Invalid order line scope.'
                );
            }

            $lines[$id] = [
                'order_line_id'=>$id,
                'order_id'=>$order,
                'ordered_quantity_milli'=>
                    self::integer(
                        $row['quantity_milli'] ?? null
                    ),
                'received_quantity_milli'=>0,
                'receipt_count'=>0,
            ];
        }

        foreach ($receipts as $receipt) {
            $id = self::integer(
                $receipt['id'] ?? null,1
            );

            $lineId = self::integer(
                $receipt['order_line_id'] ?? null,1
            );

            $key = trim(
                (string)($receipt['receipt_key'] ?? '')
            );

            if (isset($seen[$id]) ||
                $key === '' ||
                isset($keys[$key])) {
                throw new DomainException(
                    'Duplicate or invalid receipt.'
                );
            }

            $seen[$id] = true;
            $keys[$key] = true;

            if (!isset($lines[$lineId])) {
                $review[] = [
                    'receipt_id'=>$id,
                    'reason'=>'unknown_order_line',
                ];
                continue;
            }

            $quantity = self::integer(
                $receipt['quantity_milli'] ?? null,1
            );

            $lines[$lineId]['received_quantity_milli'] =
                self::add(
                    $lines[$lineId]['received_quantity_milli'],
                    $quantity
                );

            $lines[$lineId]['receipt_count']++;
        }

        foreach ($lines as &$line) {
            $ordered = $line['ordered_quantity_milli'];
            $received = $line['received_quantity_milli'];

            $line['remaining_quantity_milli'] =
                max(0,$ordered-$received);

            $line['excess_quantity_milli'] =
                max(0,$received-$ordered);

            $line['status'] = match(true) {
                $received > $ordered => 'excess',
                $received === 0 => 'not_received',
                $received === $ordered => 'received',
                default => 'partially_received',
            };

            if ($received > $ordered) {
                $review[] = [
                    'order_line_id'=>$line['order_line_id'],
                    'reason'=>'excess_receipt',
                ];
            }

            $order = $line['order_id'];

            if (!isset($orders[$order])) {
                $orders[$order] = [
                    'order_id'=>$order,
                    'line_count'=>0,
                    'completed_line_count'=>0,
                    'receipt_count'=>0,
                ];
            }

            $orders[$order]['line_count']++;

            $orders[$order]['receipt_count'] +=
                $line['receipt_count'];

            if ($line['status'] === 'received') {
                $orders[$order]['completed_line_count']++;
            }
        }

        unset($line);

        return [
            'project_id'=>$projectId,
            'lines'=>$lines,
            'orders'=>$orders,
            'review_lines'=>$review,
            'review_count'=>count($review),
            'receipt_cost_cents'=>0,
            'commitment_adjustment_cents'=>0,
            'financial_booking_created'=>false,
            'receipt_evidence_only'=>true,
        ];
    }
}
