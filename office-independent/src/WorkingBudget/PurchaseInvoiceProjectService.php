<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/PurchaseInvoiceFinanceSource.php';
require_once __DIR__.'/PurchaseInvoiceProcurementSource.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceMatcher.php';
require_once __DIR__.'/PurchaseInvoiceReconciliation.php';
require_once __DIR__.'/PurchaseInvoiceCreditSource.php';

final class PurchaseInvoiceProjectService
{
    private static function add(int $a, int $b): int
    {
        if ($b < 0 || $a > PHP_INT_MAX - $b) {
            throw new \OverflowException(
                'Project financial total overflow.'
            );
        }

        return $a + $b;
    }

    /**
     * Server-side projection only.
     * Inputs must originate from authorized source services.
     * No database writes or independent financial bookings.
     */
    public static function project(
        int $projectId,
        array $postings,
        array $procurementRows,
        array $verifiedEvidence,
        array $supplierMap,
        array $credits = []
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        $finance = PurchaseInvoiceFinanceSource::project(
            $projectId,
            $postings
        );

        $procurement =
            PurchaseInvoiceProcurementSource::project(
                $projectId,
                $procurementRows
            );

        $matching = PurchaseInvoiceEvidenceMatcher::match(
            $projectId,
            $procurement['orders'],
            $finance['posted_lines'],
            $verifiedEvidence,
            $supplierMap
        );

        $creditSource = PurchaseInvoiceCreditSource::project(
            $projectId,
            $postings,
            $matching['verified_links']
        );

        $creditHistory =
            PurchaseInvoiceCreditSource::validateHistory(
                $projectId,$postings
            );

        $reconciliation =
            PurchaseInvoiceReconciliation::project(
                $projectId,
                $matching['orders'],
                $finance['posted_lines'],
                $matching['verified_links'],
                $creditSource['credits'],
                false
            );

        $review = array_merge(
            $finance['review_lines'],
            $matching['review_lines'],
            $creditSource['review_lines'],
            $creditHistory['review_lines'],
            $reconciliation['review_lines']
        );

        /*
         * Current canonical ledger does not yet support
         * signed credit postings. Never deduct a detached
         * credit from booked project costs.
         */
        foreach ($credits as $credit) {
            $review[] = [
                'credit_id' => $credit['id'] ?? null,
                'reason' => 'canonical_credit_booking_required',
            ];
        }

        $uniqueReview = [];

        foreach ($review as $item) {
            $key = json_encode(
                $item,
                JSON_THROW_ON_ERROR
            );

            $uniqueReview[$key] = $item;
        }

        $review = array_values($uniqueReview);

        $awarded = 0;
        $unmapped = 0;
        $normalized = [];

        foreach ($matching['orders'] as $order) {
            $normalized[$order['order_id']] = true;
        }

        foreach ($procurement['orders'] as $order) {
            $awarded = self::add(
                $awarded,
                $order['awarded_cents']
            );

            if (!isset(
                $normalized[$order['order_id']]
            )) {
                $unmapped = self::add(
                    $unmapped,
                    $order['awarded_cents']
                );
            }
        }

        // Preserve issued orders that have no invoice
        // allocation without creating fictitious costs.
        $completeOrderBalances = $reconciliation['orders'];
        $representedOrders = [];

        foreach ($completeOrderBalances as $balance) {
            $id = $balance['order_id'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($representedOrders[$id])) {
                throw new \DomainException(
                    'Invalid reconciliation order identity.'
                );
            }

            $representedOrders[$id] = true;
        }

        foreach ($procurement['orders'] as $order) {
            $id = $order['order_id'];

            if (isset($representedOrders[$id])) {
                continue;
            }

            $balance = PurchaseInvoiceBalance::calculate(
                $order['awarded_cents'],
                [],
                $order['closed'] ?? false
            );

            $completeOrderBalances[] = [
                'order_id' => $id,
                'project_id' => $projectId,
                'supplier_mapping_verified' => false,
                'invoice_allocation_verified' => false,
            ] + $balance;

            $representedOrders[$id] = true;
        }

        $provisionalOpen = self::add(
            $reconciliation['provisional_open_cents'],
            $unmapped
        );

        $grossPosted = $finance['posted_purchase_cents'];
        $matched = $reconciliation['matched_net_cents'];
        $creditTotal = 0;
        $creditSeen = [];

        foreach ($postings as $posting) {
            if (($posting['source_kind'] ?? null)
                    !== 'purchase_credit' ||
                ($posting['status'] ?? null)
                    !== 'booked') {
                continue;
            }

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
                    isset($creditSeen[$id]) ||
                    $amount === false ||
                    $amount > 0 ||
                    $amount === PHP_INT_MIN) {
                    throw new \DomainException(
                        'Invalid canonical credit line.'
                    );
                }

                $creditSeen[$id] = true;
                $creditTotal = self::add(
                    $creditTotal,-$amount
                );
            }
        }

        $posted = $grossPosted - $creditTotal;

        if ($posted < 0 || $matched > $posted) {
            $review[] = [
                'reason'=>'net_credit_balance_requires_review',
            ];
        }

        $unmatched = $posted - $matched;

        $purchaseExposure = self::add(
            $posted,
            $provisionalOpen
        );

        return [
            'project_id' => $projectId,
            'state' => 'provisional',
            'currency' => 'EUR',
            'vat_basis' => 'excluding',
            'awarded_cents' => $awarded,
            'posted_purchase_cents' => $posted,
            'gross_posted_purchase_cents' => $grossPosted,
            'booked_credit_cents' => $creditTotal,
            'credit_projection_valid'
                => $creditSource['credit_projection_valid'],
            'credit_history_projection_valid' =>
                $creditHistory['credit_history_projection_valid'],
            'credit_posting_count' =>
                $creditHistory['credit_posting_count'],
            'validated_credit_posting_count' =>
                $creditHistory['validated_credit_posting_count'],
            'credit_history_complete' => false,
            'matched_purchase_cents' => $matched,
            'unmatched_purchase_cents' => $unmatched,
            'unmapped_order_cents' => $unmapped,
            'open_commitment_cents' => null,
            'provisional_open_cents' => $provisionalOpen,
            'provisional_purchase_exposure_cents'
                => $purchaseExposure,
            'overrun_cents'
                => $reconciliation['overrun_cents'],
            'forecast_ready' => false,
            'finance_complete' => false,
            'procurement_complete' => false,
            'matching_complete'
                => $matching['matching_complete']
                    && $finance['projection_complete']
                    && $review === [],
            'credit_booking_supported' => false,
            'review_count' => count($review),
            'review_lines' => $review,
            'orders' => $completeOrderBalances,
            'source_orders' => $procurement['orders'],
        ];
    }
}
