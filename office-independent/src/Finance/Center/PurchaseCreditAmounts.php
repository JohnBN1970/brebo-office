<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

final class PurchaseCreditAmounts
{
    private static function validate(array $amounts): void
    {
        foreach (['net_cents','vat_cents','gross_cents'] as $key) {
            if (!isset($amounts[$key]) ||
                !is_int($amounts[$key]) ||
                $amounts[$key] < 0) {
                throw new DomainException(
                    'Invalid credit amount: '.$key
                );
            }
        }

        if ($amounts['vat_cents'] >
            $amounts['gross_cents'] ||
            $amounts['net_cents'] !==
                $amounts['gross_cents'] -
                $amounts['vat_cents']) {
            throw new DomainException(
                'Financial totals do not reconcile.'
            );
        }
    }

    public static function calculate(
        array $original,
        array $previousCredits,
        array $requested
    ): array {
        self::validate($original);
        self::validate($requested);

        if ($requested['gross_cents'] === 0) {
            throw new DomainException(
                'Credit amount must be positive.'
            );
        }

        $remaining = [
            'net_cents'=>$original['net_cents'],
            'vat_cents'=>$original['vat_cents'],
            'gross_cents'=>$original['gross_cents'],
        ];

        $seen = [];

        foreach ($previousCredits as $credit) {
            self::validate($credit);

            $id = $credit['id'] ?? null;

            if (!is_int($id) ||
                $id < 1 ||
                isset($seen[$id])) {
                throw new DomainException(
                    'Invalid or duplicate previous credit.'
                );
            }

            $seen[$id] = true;

            foreach ($remaining as $key=>$value) {
                if ($credit[$key] > $value) {
                    throw new DomainException(
                        'Existing credits exceed invoice.'
                    );
                }

                $remaining[$key] -= $credit[$key];
            }
        }

        foreach ($remaining as $key=>$value) {
            if ($requested[$key] > $value) {
                throw new DomainException(
                    'Credit exceeds remaining '.$key
                );
            }

            $remaining[$key] -= $requested[$key];
        }

        self::validate($remaining);

        return [
            'credit_net_cents'=>-$requested['net_cents'],
            'credit_vat_cents'=>-$requested['vat_cents'],
            'credit_gross_cents'=>-$requested['gross_cents'],
            'remaining'=>$remaining,
            'fully_credited'=>
                $remaining['gross_cents'] === 0,
            'booking_authorized'=>false,
        ];
    }
}
