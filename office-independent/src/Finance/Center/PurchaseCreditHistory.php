<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

require_once __DIR__.'/PurchaseCreditOriginal.php';

final class PurchaseCreditHistory
{
    public static function project(
        array $original,
        array $creditPostings
    ): array {
        $history = [];
        $seenPostings = [];
        $seenLines = [];

        foreach ($original['lines'] as $id=>$line) {
            $history[$id] = [];
        }

        foreach ($creditPostings as $posting) {
            if (($posting['source_kind'] ?? '')
                !== 'purchase_credit') {
                continue;
            }

            if (($posting['status'] ?? '')
                !== 'booked') {
                continue;
            }

            $snapshot = json_decode(
                (string)($posting['snapshot_json'] ?? ''),
                true
            );

            if (!is_array($snapshot)) {
                throw new DomainException(
                    'Invalid credit snapshot.'
                );
            }

            if ((int)($snapshot['original_posting_id'] ?? 0)
                !== $original['original_posting_id']) {
                continue;
            }

            if ((int)($snapshot['supplier_id'] ?? 0)
                !== $original['supplier_id'] ||
                ($snapshot['currency'] ?? '') !== 'EUR') {
                throw new DomainException(
                    'Credit supplier or currency mismatch.'
                );
            }

            if (($snapshot['original_source_hash'] ?? '')
                !== $original['original_source_hash']) {
                throw new DomainException(
                    'Original posting has changed.'
                );
            }

            $postingId = (int)($posting['id'] ?? 0);

            if ($postingId < 1 ||
                isset($seenPostings[$postingId])) {
                throw new DomainException(
                    'Duplicate or invalid credit posting.'
                );
            }

            $seenPostings[$postingId] = true;

            $references = $snapshot['credit_line_references']
                ?? null;

            if (!is_array($references) ||
                $references === []) {
                throw new DomainException(
                    'Credit line references missing.'
                );
            }

            $usedReferences = [];

            foreach ($posting['lines'] ?? [] as $line) {
                $lineId = (int)($line['id'] ?? 0);

                if ($lineId < 1 ||
                    isset($seenLines[$lineId])) {
                    throw new DomainException(
                        'Duplicate credit line.'
                    );
                }

                $seenLines[$lineId] = true;

                $originalLineId = (int)(
                    $references[$lineId] ?? 0
                );

                if ($originalLineId < 1) {
                    throw new DomainException(
                        'Original credit line reference missing.'
                    );
                }

                $usedReferences[$lineId] = true;

                if ((int)($line['office_project_id'] ?? 0)
                    !== $original['project_id']) {
                    if (isset($history[$originalLineId])) {
                        throw new DomainException(
                            'Credit project mismatch.'
                        );
                    }

                    continue;
                }

                if (!isset($history[$originalLineId])) {
                    throw new DomainException(
                        'Unknown original invoice line.'
                    );
                }

                $amounts = [];

                foreach ([
                    'net_cents',
                    'vat_cents',
                    'gross_cents'
                ] as $key) {
                    $value = filter_var(
                        $line[$key] ?? null,
                        FILTER_VALIDATE_INT
                    );

                    if ($value === false ||
                        $value > 0 ||
                        $value === PHP_INT_MIN) {
                        throw new DomainException(
                            'Invalid signed credit amount.'
                        );
                    }

                    $amounts[$key] = -$value;
                }

                $previous = $history[$originalLineId];

                PurchaseCreditOriginal::validateLineCredit(
                    $original,
                    $originalLineId,
                    $previous,
                    $amounts
                );

                $history[$originalLineId][] = [
                    'id'=>$lineId,
                    'credit_posting_id'=>$postingId,
                    'original_line_id'=>$originalLineId,
                ] + $amounts;
            }

            if (count($usedReferences) !==
                count($references)) {
                throw new DomainException(
                    'Credit references do not match posting.'
                );
            }
        }

        return [
            'original_posting_id'=>
                $original['original_posting_id'],
            'history_by_line'=>$history,
            'credit_posting_count'=>count($seenPostings),
            'history_projection_valid'=>true,
            'credit_history_complete'=>false,
            'booking_authorized'=>false,
        ];
    }
}
