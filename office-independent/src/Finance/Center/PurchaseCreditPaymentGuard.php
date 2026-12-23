<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

final class PurchaseCreditPaymentGuard
{
    public static function requirePaymentAllowed(
        array $posting,
        array $creditPostings
    ): void {
        if (($posting['source_kind'] ?? null)
            === 'purchase_credit') {
            throw new DomainException(
                'Creditnota vereist afzonderlijke verrekening.'
            );
        }

        if (($posting['source_kind'] ?? null)
            !== 'purchase') {
            return;
        }

        $id = (int)($posting['id'] ?? 0);

        if ($id < 1) {
            throw new DomainException(
                'Ongeldige oorspronkelijke factuur.'
            );
        }

        foreach ($creditPostings as $credit) {
            if (($credit['source_kind'] ?? null)
                    !== 'purchase_credit' ||
                ($credit['status'] ?? null)
                    !== 'booked') {
                continue;
            }

            $snapshot = json_decode(
                (string)($credit['snapshot_json'] ?? ''),
                true
            );

            if (!is_array($snapshot) ||
                (int)($snapshot['original_posting_id'] ?? 0)
                    < 1) {
                throw new DomainException(
                    'Creditreferentie niet controleerbaar.'
                );
            }

            if ((int)$snapshot['original_posting_id']
                === $id) {
                throw new DomainException(
                    'Factuur heeft een creditnota; '
                    .'controleer eerst de verrekening.'
                );
            }
        }
    }
}
