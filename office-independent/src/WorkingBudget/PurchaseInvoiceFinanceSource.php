<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceFinanceSource
{
    /**
     * Input must originate from the existing authorized
     * Finance Ledger postings() method.
     *
     * No database writes or independent authorization.
     */
    public static function project(
        int $projectId,
        array $postings
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        $lines = [];
        $review = [];
        $seen = [];
        $total = 0;

        foreach ($postings as $posting) {
            if (($posting['source_kind'] ?? null) !== 'purchase'
                || ($posting['status'] ?? null) !== 'booked') {
                continue;
            }

            $snapshot = json_decode(
                (string)($posting['snapshot_json'] ?? ''),
                true
            );

            foreach ($posting['lines'] ?? [] as $line) {
                if ((int)($line['office_project_id'] ?? 0)
                    !== $projectId) {
                    continue;
                }

                $id = filter_var(
                    $line['id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $amount = filter_var(
                    $line['net_cents'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($id === false || $id < 1 ||
                    isset($seen[$id]) ||
                    $amount === false || $amount < 0) {
                    throw new \DomainException(
                        'Invalid or duplicate finance line.'
                    );
                }

                $seen[$id] = true;

                if ($total > PHP_INT_MAX - $amount) {
                    throw new \OverflowException(
                        'Finance total overflow.'
                    );
                }

                $total += $amount;

                $supplier = filter_var(
                    $snapshot['supplier_id'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($supplier === false || $supplier < 1 ||
                    ($snapshot['currency'] ?? null) !== 'EUR') {
                    $review[] = [
                        'invoice_line_id' => $id,
                        'amount_cents' => $amount,
                        'reason' => 'supplier_or_currency_unverified',
                    ];
                    continue;
                }

                $lines[] = [
                    'invoice_line_id' => $id,
                    'posting_id' => (int)$posting['id'],
                    'project_id' => $projectId,
                    'supplier_id' => $supplier,
                    'status' => 'posted',
                    'source' => 'office_financecenter',
                    'currency' => 'EUR',
                    'vat_basis' => 'excluding',
                    'amount_cents' => $amount,
                    'cost_type' => null,
                ];
            }
        }

        return [
            'project_id' => $projectId,
            'posted_purchase_cents' => $total,
            'posted_lines' => $lines,
            'review_lines' => $review,
            'projection_complete' => $review === [],
            'finance_complete' => false,
        ];
    }
}
