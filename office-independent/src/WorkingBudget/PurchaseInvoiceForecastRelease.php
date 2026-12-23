<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

require_once __DIR__.'/PurchaseInvoiceCompleteness.php';

final class PurchaseInvoiceForecastRelease
{
    public static function apply(
        array $reconciliation,
        array $evidence
    ): array {
        $result = $reconciliation;

        $result['forecast_ready'] = false;
        $result['open_commitment_cents'] = null;
        $result['automatic_order_amount'] = false;

        $evidence['review_count'] =
            $result['review_count'] ?? null;

        $evidence['unmatched_cents'] =
            $result['unmatched_purchase_cents']
                ?? null;

        $proof =
            PurchaseInvoiceCompleteness::evaluate(
                $evidence
            );

        $result['completeness'] = $proof;

        $result['finance_complete'] =
            $proof['finance_complete'];

        $result['procurement_complete'] =
            $proof['procurement_complete'];

        $reasons = $proof['blocking_reasons'];

        $amount = $result['provisional_open_cents']
            ?? null;

        if (!is_int($amount) || $amount < 0) {
            $reasons[] =
                'invalid_open_commitment';
        }

        if (($result['matching_complete'] ?? null)
                !== true) {
            $reasons[] =
                'invoice_matching_incomplete';
        }

        if (($result['credit_projection_valid'] ?? null)
                !== true) {
            $reasons[] =
                'credit_projection_invalid';
        }

        if (array_key_exists(
            'credit_history_projection_valid', $result
        )) {
            if ($result['credit_history_projection_valid']
                    !== true ||
                !is_int(
                    $result['credit_posting_count'] ?? null
                ) ||
                !is_int(
                    $result['validated_credit_posting_count']
                        ?? null
                ) ||
                $result['credit_posting_count'] < 0 ||
                $result['credit_posting_count'] !==
                    $result['validated_credit_posting_count']) {
                $reasons[] =
                    'credit_history_not_fully_validated';
            }
        }

        $posted = $result['posted_purchase_cents']
            ?? null;

        $matched = $result['matched_purchase_cents']
            ?? null;

        if (!is_int($posted) ||
            !is_int($matched) ||
            $posted < 0 ||
            $matched < 0 ||
            $posted !== $matched) {
            $reasons[] =
                'purchase_cost_reconciliation_incomplete';
        }

        $orders = $result['orders'] ?? null;

        if (!is_array($orders)) {
            $reasons[] = 'order_evidence_missing';
        } else {
            $total = 0;
            $valid = true;

            foreach ($orders as $order) {
                $open = $order['open_commitment_cents']
                    ?? null;

                if (!is_int($open) ||
                    $open < 0 ||
                    $total > PHP_INT_MAX - $open) {
                    $valid = false;
                    break;
                }

                $total += $open;
            }

            if (!$valid || $total !== $amount) {
                $reasons[] =
                    'order_commitment_total_mismatch';
            }
        }

        // Compare all issued orders with the
        // resulting reconciliation balances.
        if (array_key_exists('source_orders', $result)) {
            $sourceOrders = $result['source_orders'];
            $expected = [];
            $actual = [];
            $identityValid = is_array($sourceOrders)
                && is_array($orders);

            if ($identityValid) {
                foreach ($sourceOrders as $source) {
                    $id = $source['order_id'] ?? null;
                    $value = $source['awarded_cents'] ?? null;

                    if (!is_int($id) || $id < 1 ||
                        isset($expected[$id]) ||
                        !is_int($value) || $value < 0) {
                        $identityValid = false;
                        break;
                    }

                    $expected[$id] = $value;
                }

                foreach ($orders as $order) {
                    $id = $order['order_id'] ?? null;
                    $value = $order['ordered_cents'] ?? null;

                    if (!is_int($id) || $id < 1 ||
                        isset($actual[$id]) ||
                        !is_int($value) || $value < 0) {
                        $identityValid = false;
                        break;
                    }

                    $actual[$id] = $value;
                }

                ksort($expected);
                ksort($actual);

                $identityValid = $identityValid
                    && $expected === $actual;
            }

            if (!$identityValid) {
                $reasons[] =
                    'issued_order_identity_mismatch';
            }
        }

        $result['completeness_blocking_reasons'] =
            array_values(array_unique($reasons));

        if ($reasons !== []) {
            $result['state'] = 'provisional';

            return $result;
        }

        $result['forecast_ready'] = true;
        $result['automatic_order_amount'] = true;
        $result['open_commitment_cents'] = $amount;
        $result['state'] = 'reconciled';

        $result['credit_history_complete'] = true;
        $result['credit_booking_supported'] =
            ($result['credit_booking_supported'] ?? false) === true;

        return $result;
    }
}
