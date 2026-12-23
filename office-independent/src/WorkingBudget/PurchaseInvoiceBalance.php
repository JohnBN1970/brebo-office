<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceBalance
{
    public static function calculate(
        int $ordered,
        array $documents,
        bool $closed = false
    ): array {
        if ($ordered < 0) {
            throw new \InvalidArgumentException('Invalid order amount.');
        }

        $invoices = [];
        $credits = [];
        $seen = [];
        $review = [];
        $matched = 0;

        foreach ($documents as $doc) {
            $id = $doc['id'] ?? null;
            $amount = $doc['amount_cents'] ?? null;
            $kind = $doc['kind'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($seen[$id]) ||
                !is_int($amount) || $amount <= 0 ||
                !in_array($kind, ['invoice','credit'], true)) {
                throw new \InvalidArgumentException(
                    'Invalid or duplicate document.'
                );
            }

            $seen[$id] = true;

            if (($doc['verified'] ?? false) !== true) {
                $review[] = $id;
                continue;
            }

            if ($kind === 'invoice') {
                if ($amount > PHP_INT_MAX - $matched) {
                    throw new \OverflowException('Amount overflow.');
                }

                $invoices[$id] = $amount;
                $matched += $amount;
            } else {
                $credits[] = $doc;
            }
        }

        foreach ($credits as $credit) {
            $original = $credit['original_id'] ?? null;
            $amount = $credit['amount_cents'];

            if (!is_int($original) ||
                !isset($invoices[$original]) ||
                $amount > $invoices[$original]) {
                $review[] = $credit['id'];
                continue;
            }

            $invoices[$original] -= $amount;
            $matched -= $amount;
        }

        return [
            'ordered_cents' => $ordered,
            'matched_net_cents' => $matched,
            'open_commitment_cents' => $closed
                ? 0
                : max(0, $ordered - $matched),
            'overrun_cents' => max(0, $matched - $ordered),
            'review_document_ids' => $review,
            'forecast_ready' => $review === [],
            'closed' => $closed,
        ];
    }
}
