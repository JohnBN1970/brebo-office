<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use DomainException;

require_once __DIR__.'/PurchaseInvoiceFinanceSource.php';
require_once __DIR__.'/PurchaseInvoiceProcurementSource.php';

final class PurchaseInvoiceCanonicalVerifier
{
    /**
     * All source arrays must originate from authorized
     * server-side readers. Candidate identifies a
     * proposed allocation; it cannot grant verification.
     */
    public static function verify(
        int $projectId,
        array $candidate,
        array $postings,
        array $procurementRows,
        array $supplierMap,
        array $document
    ): array {
        if ($projectId < 1) {
            throw new DomainException('Invalid project.');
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

        $line = null;
        $posting = null;
        $order = null;

        foreach ($finance['posted_lines'] as $item) {
            if ($item['invoice_line_id'] ===
                ($candidate['invoice_line_id'] ?? null)) {
                $line = $item;
                break;
            }
        }

        if ($line === null) {
            throw new DomainException(
                'Booked invoice line unavailable.'
            );
        }

        foreach ($postings as $item) {
            if ((int)($item['id'] ?? 0) ===
                $line['posting_id']) {
                $posting = $item;
                break;
            }
        }

        foreach ($procurement['orders'] as $item) {
            if ($item['order_id'] ===
                ($candidate['order_id'] ?? null)) {
                $order = $item;
                break;
            }
        }

        if ($posting === null || $order === null) {
            throw new DomainException(
                'Canonical posting or issued order unavailable.'
            );
        }

        $supplierId = $supplierMap[
            $order['supplier_relation_id']
        ] ?? null;

        if ($supplierId !== $line['supplier_id']) {
            throw new DomainException(
                'Supplier identity mismatch.'
            );
        }

        if (($document['integrity_verified'] ?? false)
                !== true ||
            ($document['project_id'] ?? null)
                !== $projectId ||
            ($document['document_id'] ?? null)
                !== ($candidate['document_id'] ?? null)) {
            throw new DomainException(
                'Original document not verified.'
            );
        }

        $postingHash = $posting['source_hash'] ?? '';
        $documentHash = $document['sha256'] ?? '';

        foreach ([$postingHash,$documentHash] as $hash) {
            if (!is_string($hash) ||
                !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
                throw new DomainException(
                    'Canonical source hash unavailable.'
                );
            }
        }

        $reference = $candidate['source_reference'] ?? '';

        if (!is_string($reference) ||
            trim($reference) === '' ||
            strlen($reference) > 255) {
            throw new DomainException(
                'Document line reference required.'
            );
        }

        if (($candidate['amount_cents'] ?? null)
                !== $line['amount_cents'] ||
            $line['amount_cents'] < 1) {
            throw new DomainException(
                'Invoice amount mismatch.'
            );
        }

        return [
            // Structural checks do not prove document meaning.
            // Human review must be established separately.
            'verified' => false,
            'structural_checks_passed' => true,
            'invoice_line_id' => $line['invoice_line_id'],
            'posting_id' => $line['posting_id'],
            'project_id' => $projectId,
            'order_id' => $order['order_id'],
            'order_ref' => $order['order_ref'],
            'supplier_id' => $line['supplier_id'],
            'amount_cents' => $line['amount_cents'],
            'source_document_id' =>
                $document['document_id'],
            'source_sha256' => $documentHash,
            'source_reference' => $reference,
            'posting_source_hash' => $postingHash,
        ];
    }
}
