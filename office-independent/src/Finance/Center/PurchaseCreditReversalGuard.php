<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

require_once __DIR__.'/PurchaseCreditPaymentGuard.php';

final class PurchaseCreditReversalGuard
{
    public static function requireReversalAllowed(
        array $posting,
        array $creditPostings
    ): void {
        if (($posting['source_kind'] ?? null)
            === 'purchase_credit') {
            throw new DomainException(
                'Creditnota vereist gecontroleerde correctie.'
            );
        }

        PurchaseCreditPaymentGuard::requirePaymentAllowed(
            $posting,
            $creditPostings
        );
    }
}
