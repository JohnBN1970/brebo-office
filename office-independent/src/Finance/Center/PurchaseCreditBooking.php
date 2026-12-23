<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

require_once __DIR__.'/PurchaseCreditHistory.php';

final class PurchaseCreditBooking
{
    public static function prepare(
        array $original,
        array $history,
        string $invoiceNumber,
        array $requestedLines
    ): array {
        $invoiceNumber = trim($invoiceNumber);

        if ($invoiceNumber === '' ||
            strlen($invoiceNumber) > 128 ||
            $requestedLines === []) {
            throw new DomainException(
                'Credit invoice reference and lines required.'
            );
        }

        if (($history['history_projection_valid'] ?? false)
                !== true ||
            ($history['original_posting_id'] ?? null)
                !== $original['original_posting_id']) {
            throw new DomainException(
                'Original credit history mismatch.'
            );
        }

        $totals = [
            'net_cents'=>0,
            'vat_cents'=>0,
            'gross_cents'=>0,
        ];

        $lines = [];
        $seen = [];

        foreach ($requestedLines as $request) {
            $id = $request['original_line_id'] ?? null;

            if (!is_int($id) ||
                $id < 1 ||
                isset($seen[$id]) ||
                !isset($original['lines'][$id]) ||
                !isset($history['history_by_line'][$id])) {
                throw new DomainException(
                    'Invalid or duplicate original line.'
                );
            }

            $seen[$id] = true;

            $result =
                PurchaseCreditOriginal::validateLineCredit(
                    $original,
                    $id,
                    $history['history_by_line'][$id],
                    $request
                );

            $line = [
                'original_line_id'=>$id,
                'office_project_id'=>$original['project_id'],
                'category'=>$original['lines'][$id]['category']
                    ?? null,
            ];

            foreach ($totals as $key=>$total) {
                $amount = $result['credit_'.$key];

                if ($amount > 0 ||
                    $total < PHP_INT_MIN - $amount) {
                    throw new DomainException(
                        'Credit total overflow.'
                    );
                }

                $line[$key] = $amount;
                $totals[$key] += $amount;
            }

            $lines[] = $line;
        }

        usort(
            $lines,
            fn(array $a,array $b): int =>
                $a['original_line_id']
                <=> $b['original_line_id']
        );

        $proposal = [
            'source_kind'=>'purchase_credit',
            'original_posting_id'=>
                $original['original_posting_id'],
            'original_source_hash'=>
                $original['original_source_hash'],
            'supplier_id'=>$original['supplier_id'],
            'project_id'=>$original['project_id'],
            'invoice_number'=>$invoiceNumber,
            'currency'=>'EUR',
            'lines'=>$lines,
        ] + $totals;

        $proposal['proposal_hash'] = hash(
            'sha256',
            json_encode(
                $proposal,
                JSON_THROW_ON_ERROR
            )
        );

        $proposal['state'] = 'prepared';
        $proposal['booking_authorized'] = false;
        $proposal['transaction_required'] = true;
        $proposal['duplicate_check_required'] = true;
        $proposal['credit_history_complete'] = false;

        return $proposal;
    }
}
