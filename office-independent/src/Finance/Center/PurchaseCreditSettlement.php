<?php
declare(strict_types=1);

namespace Brebo\Office\Finance\Center;

use DomainException;

final class PurchaseCreditSettlement
{
    public static function calculate(
        int $originalGross,
        int $paid,
        int $credited,
        int $gAccount = 0
    ): array {
        if ($originalGross <= 0 ||
            min($paid,$credited,$gAccount) < 0 ||
            $paid > $originalGross ||
            $credited > $originalGross ||
            $gAccount > $originalGross) {
            throw new DomainException(
                'Invalid settlement amounts.'
            );
        }

        $adjustedGross = $originalGross - $credited;
        $balance = $adjustedGross - $paid;

        $open = max(0,$balance);
        $refund = max(0,-$balance);

        $review = $gAccount > 0 && $credited > 0;

        $state = match(true) {
            $review => 'g_account_review',
            $refund > 0 => 'refund_due',
            $open === 0 => 'settled',
            default => 'payment_due',
        };

        return [
            'original_gross_cents'=>$originalGross,
            'paid_cents'=>$paid,
            'credited_cents'=>$credited,
            'adjusted_gross_cents'=>$adjustedGross,
            'open_payable_cents'=>$open,
            'refund_due_cents'=>$refund,
            'g_account_cents'=>$gAccount,
            'state'=>$state,
            'review_required'=>$review,
            'payment_limit_cents'=>$review ? null : $open,
            'automatic_payment_authorized'=>false,
            'automatic_refund_authorized'=>false,
        ];
    }

    public static function validatePayment(
        array $settlement,
        int $requested
    ): void {
        if ($requested <= 0 ||
            ($settlement['review_required'] ?? true) ||
            !is_int(
                $settlement['payment_limit_cents'] ?? null
            ) ||
            $requested >
                $settlement['payment_limit_cents']) {
            throw new DomainException(
                'Payment exceeds verified settlement limit.'
            );
        }
    }
}
