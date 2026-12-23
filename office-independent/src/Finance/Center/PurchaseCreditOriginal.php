<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

require_once __DIR__.'/PurchaseCreditAmounts.php';

final class PurchaseCreditOriginal
{
    private static function positiveId(
        mixed $value
    ): int {
        $id = filter_var(
            $value,
            FILTER_VALIDATE_INT
        );

        if ($id === false || $id < 1) {
            throw new DomainException(
                'Invalid financial identity.'
            );
        }

        return $id;
    }

    public static function validate(
        array $original,
        int $projectId,
        int $supplierId
    ): array {
        if ($projectId < 1 || $supplierId < 1) {
            throw new DomainException(
                'Invalid project or supplier.'
            );
        }

        if (($original['source_kind'] ?? '') !== 'purchase' ||
            ($original['status'] ?? '') !== 'booked') {
            throw new DomainException(
                'Original booked purchase required.'
            );
        }

        $postingId = self::positiveId(
            $original['id'] ?? null
        );

        $snapshot = json_decode(
            (string)($original['snapshot_json'] ?? ''),
            true
        );

        if (!is_array($snapshot) ||
            self::positiveId(
                $snapshot['supplier_id'] ?? null
            ) !== $supplierId) {
            throw new DomainException(
                'Original supplier mismatch.'
            );
        }

        if (($snapshot['currency'] ?? '') !== 'EUR') {
            throw new DomainException(
                'Unsupported original currency.'
            );
        }

        $hash = (string)(
            $original['source_hash'] ?? ''
        );

        if (!preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            throw new DomainException(
                'Original source hash missing.'
            );
        }

        $lines = [];
        $seen = [];

        foreach ($original['lines'] ?? [] as $line) {
            $lineId = self::positiveId(
                $line['id'] ?? null
            );

            if (isset($seen[$lineId])) {
                throw new DomainException(
                    'Duplicate original posting line.'
                );
            }

            $seen[$lineId] = true;

            if ((int)(
                $line['office_project_id'] ?? 0
            ) !== $projectId) {
                continue;
            }

            $amounts = [];

            foreach ([
                'net_cents',
                'vat_cents',
                'gross_cents',
            ] as $key) {
                $amount = filter_var(
                    $line[$key] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($amount === false || $amount < 0) {
                    throw new DomainException(
                        'Invalid original line amount.'
                    );
                }

                $amounts[$key] = $amount;
            }

            if ($amounts['vat_cents'] >
                $amounts['gross_cents'] ||
                $amounts['net_cents'] !==
                    $amounts['gross_cents'] -
                    $amounts['vat_cents']) {
                throw new DomainException(
                    'Original line totals invalid.'
                );
            }

            $lines[$lineId] = [
                'original_line_id'=>$lineId,
                'project_id'=>$projectId,
                'category'=>$line['category'] ?? null,
            ] + $amounts;
        }

        if ($lines === []) {
            throw new DomainException(
                'No original lines for project.'
            );
        }

        return [
            'original_posting_id'=>$postingId,
            'original_source_hash'=>$hash,
            'supplier_id'=>$supplierId,
            'project_id'=>$projectId,
            'currency'=>'EUR',
            'lines'=>$lines,
            'booking_authorized'=>false,
        ];
    }

    public static function validateLineCredit(
        array $original,
        int $originalLineId,
        array $previousCredits,
        array $requested
    ): array {
        $line = $original['lines'][$originalLineId]
            ?? null;

        if (!is_array($line)) {
            throw new DomainException(
                'Unknown original invoice line.'
            );
        }

        foreach ($previousCredits as $credit) {
            if (($credit['original_line_id'] ?? null)
                !== $originalLineId) {
                throw new DomainException(
                    'Previous credit line mismatch.'
                );
            }
        }

        return PurchaseCreditAmounts::calculate(
            $line,
            $previousCredits,
            $requested
        );
    }
}
