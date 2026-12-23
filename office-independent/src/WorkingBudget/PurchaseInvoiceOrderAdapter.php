<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/FinanceCostAllocation.php';

final class PurchaseInvoiceOrderAdapter
{
    private static function positiveId(mixed $id): bool
    {
        return is_int($id) && $id > 0;
    }

    public static function project(
        int $projectId,
        array $orders,
        array $postedLines,
        array $verifiedLinks
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException('Invalid project.');
        }

        $orderIndex = [];
        $lineIndex = [];
        $links = [];
        $review = [];
        $normalized = [];

        foreach ($orders as $order) {
            $id = $order['order_id'] ?? null;

            if (!self::positiveId($id) ||
                isset($orderIndex[$id]) ||
                ($order['project_id'] ?? null) !== $projectId ||
                !self::positiveId($order['supplier_id'] ?? null)) {
                throw new \InvalidArgumentException(
                    'Invalid order source.'
                );
            }

            $orderIndex[$id] = $order;
        }

        foreach ($postedLines as $line) {
            $id = $line['invoice_line_id'] ?? null;

            if (!self::positiveId($id) ||
                isset($lineIndex[$id]) ||
                ($line['project_id'] ?? null) !== $projectId ||
                !self::positiveId($line['supplier_id'] ?? null) ||
                ($line['status'] ?? null) !== 'posted' ||
                ($line['source'] ?? null) !== 'office_financecenter' ||
                ($line['currency'] ?? null) !== 'EUR' ||
                ($line['vat_basis'] ?? null) !== 'excluding' ||
                !is_int($line['amount_cents'] ?? null) ||
                $line['amount_cents'] < 0) {
                throw new \InvalidArgumentException(
                    'Invalid posted invoice line.'
                );
            }

            $lineIndex[$id] = $line;
        }

        foreach ($verifiedLinks as $link) {
            $id = $link['invoice_line_id'] ?? null;

            if (!self::positiveId($id) ||
                !isset($lineIndex[$id]) ||
                isset($links[$id])) {
                throw new \InvalidArgumentException(
                    'Unknown or duplicate invoice link.'
                );
            }

            $links[$id] = $link;
        }

        foreach ($lineIndex as $id => $line) {
            $link = $links[$id] ?? null;
            $orderId = $link['order_id'] ?? null;
            $order = self::positiveId($orderId)
                ? ($orderIndex[$orderId] ?? null)
                : null;

            $reason = null;

            if ($link === null) {
                $reason = 'missing_link';
            } elseif (($link['verified'] ?? false) !== true) {
                $reason = 'unverified_link';
            } elseif ($order === null) {
                $reason = 'unknown_order';
            } elseif (
                $order['supplier_id'] !== $line['supplier_id']
            ) {
                $reason = 'supplier_mismatch';
            } elseif (
                ($link['project_id'] ?? null) !== $projectId
            ) {
                $reason = 'project_mismatch';
            } elseif (
                ($link['amount_cents'] ?? null)
                    !== $line['amount_cents']
            ) {
                $reason = 'amount_mismatch';
            } elseif (
                !is_string($link['evidence_ref'] ?? null) ||
                trim($link['evidence_ref']) === ''
            ) {
                $reason = 'missing_evidence';
            }

            if ($reason !== null) {
                $review[] = [
                    'invoice_line_id'=>$id,
                    'amount_cents'=>$line['amount_cents'],
                    'reason'=>$reason,
                ];
            }

            $line['order_id'] = $reason === null
                ? $orderId
                : null;

            $normalized[] = $line;
        }

        $result = FinanceCostAllocation::summarize(
            $projectId,
            $normalized
        );

        $result['review_lines'] = $review;
        $result['matching_complete'] = $review === [];

        return $result;
    }
}
