<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceEvidenceMatcher
{
    /**
     * Evidence and supplier mapping must be supplied
     * by trusted server-side verification services.
     *
     * This class does not verify documents itself.
     */
    public static function match(
        int $projectId,
        array $orders,
        array $invoiceLines,
        array $evidence,
        array $supplierMap
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        $byId = [];
        $byReference = [];
        $normalizedOrders = [];
        $review = [];
        $links = [];

        $hasInvoices = $invoiceLines !== [];

        foreach ($orders as $order) {
            $id = $order['order_id'];

            if (isset($byId[$id]) ||
                $order['project_id'] !== $projectId) {
                throw new \DomainException(
                    'Invalid or duplicate order.'
                );
            }

            $byId[$id] = $order;
            $byReference[$order['order_ref']][] = $id;

            $relation = $order['supplier_relation_id'];
            $supplier = $supplierMap[$relation] ?? null;

            if (!is_int($supplier) || $supplier < 1) {
                if ($hasInvoices) {
                    $review[] = [
                        'order_id' => $id,
                        'reason' => 'supplier_mapping_missing',
                    ];
                }

                // Preserve the commitment without inventing
                // a financial supplier identity.
                continue;
            }

            $normalizedOrders[] = $order + [
                'supplier_id' => $supplier,
            ];
        }

        $evidenceByLine = [];

        foreach ($evidence as $item) {
            $id = $item['invoice_line_id'];

            if (isset($evidenceByLine[$id])) {
                throw new \DomainException(
                    'Duplicate invoice evidence.'
                );
            }

            $evidenceByLine[$id] = $item;
        }

        $seen = [];

        foreach ($invoiceLines as $line) {
            $id = $line['invoice_line_id'];

            if (isset($seen[$id]) ||
                $line['project_id'] !== $projectId) {
                throw new \DomainException(
                    'Invalid or duplicate invoice line.'
                );
            }

            $seen[$id] = true;
            $item = $evidenceByLine[$id] ?? [];
            $reason = null;
            $orderId = null;

            if (($item['verified'] ?? false) !== true ||
                !is_string($item['evidence_ref'] ?? null) ||
                trim($item['evidence_ref']) === '') {
                $reason = 'verified_evidence_missing';
            } elseif (
                ($item['project_id'] ?? null) !== $projectId
            ) {
                $reason = 'project_mismatch';
            } elseif (
                ($item['amount_cents'] ?? null)
                    !== $line['amount_cents']
            ) {
                $reason = 'amount_mismatch';
            } else {
                $reference = $item['order_ref'] ?? '';
                $candidates = $byReference[$reference] ?? [];

                if (count($candidates) !== 1) {
                    $reason = 'order_reference_not_unique';
                } else {
                    $orderId = $candidates[0];
                    $order = $byId[$orderId];

                    $supplier = $supplierMap[
                        $order['supplier_relation_id']
                    ] ?? null;

                    if ($supplier !== $line['supplier_id'] ||
                        ($item['supplier_id'] ?? null)
                            !== $supplier) {
                        $reason = 'supplier_mismatch';
                    }
                }
            }

            if ($reason !== null) {
                $review[] = [
                    'invoice_line_id' => $id,
                    'amount_cents' => $line['amount_cents'],
                    'reason' => $reason,
                ];
                continue;
            }

            $links[] = [
                'invoice_line_id' => $id,
                'order_id' => $orderId,
                'project_id' => $projectId,
                'supplier_id' => $line['supplier_id'],
                'amount_cents' => $line['amount_cents'],
                'verified' => true,
                'evidence_ref' => $item['evidence_ref'],
            ];
        }

        foreach ($evidenceByLine as $id => $item) {
            if (!isset($seen[$id])) {
                throw new \DomainException(
                    'Evidence without canonical invoice line.'
                );
            }
        }

        return [
            'orders' => $normalizedOrders,
            'verified_links' => $links,
            'review_lines' => $review,
            'matching_complete' => $review === [],
        ];
    }
}
