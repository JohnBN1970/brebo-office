<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/PurchaseInvoiceBalance.php';
require_once __DIR__.'/PurchaseInvoiceOrderAdapter.php';

final class PurchaseInvoiceReconciliation
{
    private static function add(int $a, int $b): int
    {
        if ($b < 0 || $a > PHP_INT_MAX - $b) {
            throw new \OverflowException('Invalid total.');
        }
        return $a + $b;
    }

    public static function project(
        int $projectId,
        array $orders,
        array $postedLines,
        array $verifiedLinks,
        array $credits,
        bool $financeComplete = false
    ): array {
        $allocation = PurchaseInvoiceOrderAdapter::project(
            $projectId,
            $orders,
            $postedLines,
            $verifiedLinks
        );

        $review = $allocation['review_lines'];
        $blocked = [];

        foreach ($review as $line) {
            $blocked[$line['invoice_line_id']] = true;
        }

        $links = [];
        foreach ($verifiedLinks as $link) {
            $links[$link['invoice_line_id']] = $link;
        }

        $documents = [];
        $invoiceOrders = [];
        $seen = [];

        foreach ($postedLines as $line) {
            $id = $line['invoice_line_id'];
            $seen[$id] = true;

            if (isset($blocked[$id])) {
                continue;
            }

            $orderId = $links[$id]['order_id'];
            $invoiceOrders[$id] = $orderId;

            if ($line['amount_cents'] === 0) {
                continue;
            }

            $documents[$orderId][] = [
                'id' => $id,
                'kind' => 'invoice',
                'amount_cents' => $line['amount_cents'],
                'verified' => true,
            ];
        }

        foreach ($credits as $credit) {
            $id = $credit['id'] ?? null;
            $original = $credit['original_id'] ?? null;
            $amount = $credit['amount_cents'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($seen[$id]) ||
                !is_int($amount) || $amount < 1) {
                throw new \InvalidArgumentException(
                    'Invalid or duplicate credit.'
                );
            }

            $seen[$id] = true;

            if (($credit['verified'] ?? false) !== true ||
                ($credit['project_id'] ?? null) !== $projectId ||
                !is_int($original) ||
                !isset($invoiceOrders[$original]) ||
                ($credit['order_id'] ?? null) !==
                    $invoiceOrders[$original]) {
                $review[] = [
                    'invoice_line_id' => $id,
                    'amount_cents' => $amount,
                    'reason' => 'credit_requires_review',
                ];
                continue;
            }

            $documents[$invoiceOrders[$original]][] = [
                'id' => $id,
                'kind' => 'credit',
                'original_id' => $original,
                'amount_cents' => $amount,
                'verified' => true,
            ];
        }

        $results = [];
        $ordered = 0;
        $matched = 0;
        $open = 0;
        $overrun = 0;

        foreach ($orders as $order) {
            $id = $order['order_id'];
            $amount = $order['awarded_cents'] ?? null;

            if (!is_int($amount) || $amount < 0) {
                throw new \InvalidArgumentException(
                    'Invalid awarded amount.'
                );
            }

            $balance = PurchaseInvoiceBalance::calculate(
                $amount,
                $documents[$id] ?? [],
                ($order['closed'] ?? false) === true
            );

            foreach ($balance['review_document_ids'] as $docId) {
                $review[] = [
                    'invoice_line_id' => $docId,
                    'reason' => 'credit_balance_requires_review',
                ];
            }

            $results[] = ['order_id' => $id] + $balance;

            $ordered = self::add(
                $ordered,
                $balance['ordered_cents']
            );

            $matched = self::add(
                $matched,
                $balance['matched_net_cents']
            );

            $open = self::add(
                $open,
                $balance['open_commitment_cents']
            );

            $overrun = self::add(
                $overrun,
                $balance['overrun_cents']
            );
        }

        $ready = $financeComplete && $review === [];

        return [
            'project_id' => $projectId,
            'state' => $ready ? 'reconciled' : 'provisional',
            'forecast_ready' => $ready,
            'awarded_cents' => $ordered,
            'matched_net_cents' => $matched,
            'open_commitment_cents' => $ready ? $open : null,
            'provisional_open_cents' => $open,
            'overrun_cents' => $overrun,
            'review_lines' => $review,
            'orders' => $results,
            'finance_allocation' => $allocation,
        ];
    }
}
