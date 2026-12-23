<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

final class LedgerPostingAmounts
{
    private static function add(
        int $a,
        int $b
    ): int {
        if (($b > 0 && $a > PHP_INT_MAX - $b) ||
            ($b < 0 && $a < PHP_INT_MIN - $b)) {
            throw new DomainException(
                'Financial amount overflow.'
            );
        }

        return $a + $b;
    }

    public static function calculate(
        string $kind,
        array $lines
    ): array {
        if ($lines === []) {
            throw new DomainException(
                'Posting lines required.'
            );
        }

        $credit = $kind === 'purchase_credit';

        $net = 0;
        $vat = 0;

        foreach ($lines as $line) {
            $n = $line['net_cents'] ?? null;
            $v = $line['vat_cents'] ?? null;

            if (!is_int($n) || !is_int($v)) {
                throw new DomainException(
                    'Integer cents required.'
                );
            }

            if ($credit) {
                if ($n > 0 || $v > 0) {
                    throw new DomainException(
                        'Credit lines must be negative.'
                    );
                }
            } elseif ($n < 0 || $v < 0) {
                throw new DomainException(
                    'Regular posting must be positive.'
                );
            }

            $net = self::add($net,$n);
            $vat = self::add($vat,$v);
        }

        $gross = self::add($net,$vat);

        if (($credit && $gross >= 0) ||
            (!$credit && $gross <= 0)) {
            throw new DomainException(
                'Invalid posting total.'
            );
        }

        return [
            'net_cents'=>$net,
            'vat_cents'=>$vat,
            'gross_cents'=>$gross,
        ];
    }
}
