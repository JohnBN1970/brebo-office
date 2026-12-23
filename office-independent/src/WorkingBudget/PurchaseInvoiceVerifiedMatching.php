<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

require_once __DIR__.'/PurchaseInvoiceSupplierMapping.php';
require_once __DIR__.'/PurchaseInvoiceProjectService.php';

final class PurchaseInvoiceVerifiedMatching
{
    /**
     * Internal projection only.
     * Inputs must originate from authorized server-side
     * readers and reviewed allocation records.
     */
    public static function project(
        int $projectId,
        array $finance,
        array $procurement,
        array $relations,
        array $suppliers,
        array $supplierLinks,
        array $allocations,
        array $documents
    ): array {
        if ($projectId < 1 ||
            ($finance['project_id'] ?? null) !== $projectId ||
            ($procurement['project_id'] ?? null) !== $projectId) {
            throw new \DomainException(
                'Project source mismatch.'
            );
        }

        $mapping = PurchaseInvoiceSupplierMapping::project(
            $relations,
            $suppliers,
            $supplierLinks
        );

        $review = $mapping['review_lines'];
        $evidence = [];
        $seen = [];
        $sourceLines = [];

        $projection = PurchaseInvoiceFinanceSource::project(
            $projectId,
            $finance['postings']
        );

        foreach ($projection['posted_lines'] as $line) {
            $sourceLines[$line['invoice_line_id']] = $line;
        }

        foreach ($allocations as $allocation) {
            $id = $allocation['invoice_line_id'] ?? null;

            if (!is_int($id) ||
                $id < 1 ||
                isset($seen[$id])) {
                throw new \DomainException(
                    'Invalid or duplicate allocation.'
                );
            }

            $seen[$id] = true;

            $documentId = $allocation['document_id'] ?? null;

            $document = is_int($documentId)
                ? ($documents[$documentId] ?? [])
                : [];

            $line = $sourceLines[$id] ?? [];

            $hash = $allocation['document_sha256'] ?? '';

            $valid =
                ($allocation['reviewed'] ?? false) === true &&
                ($allocation['project_id'] ?? null) === $projectId &&
                ($document['integrity_verified'] ?? false) === true &&
                ($document['project_id'] ?? null) === $projectId &&
                ($document['document_id'] ?? null) === $documentId &&
                is_string($hash) &&
                preg_match('/^[a-f0-9]{64}$/D', $hash) &&
                is_string($document['sha256'] ?? null) &&
                hash_equals($document['sha256'], $hash) &&
                isset($line['posting_id']) &&
                ($allocation['posting_id'] ?? null)
                    === $line['posting_id'] &&
                ($allocation['supplier_id'] ?? null)
                    === ($line['supplier_id'] ?? null) &&
                ($allocation['amount_cents'] ?? null)
                    === ($line['amount_cents'] ?? null) &&
                is_string($allocation['order_ref'] ?? null) &&
                trim($allocation['order_ref']) !== '' &&
                is_string($allocation['reviewed_by'] ?? null) &&
                trim($allocation['reviewed_by']) !== '' &&
                is_string($allocation['reviewed_at'] ?? null) &&
                trim($allocation['reviewed_at']) !== '';

            if (!$valid) {
                $review[] = [
                    'invoice_line_id' => $id,
                    'reason' => 'allocation_evidence_unverified',
                ];

                continue;
            }

            $evidence[] = [
                'invoice_line_id' => $id,
                'project_id' => $projectId,
                'supplier_id' => $line['supplier_id'],
                'amount_cents' => $line['amount_cents'],
                'order_ref' => $allocation['order_ref'],
                'verified' => true,
                'evidence_ref' =>
                    'document:'.$documentId.':'.$hash,
            ];
        }

        $result = PurchaseInvoiceProjectService::project(
            $projectId,
            $finance['postings'],
            $procurement['rows'],
            $evidence,
            $mapping['supplier_map'],
            []
        );

        $result['review_lines'] = array_merge(
            $result['review_lines'],
            $review
        );

        $result['review_count'] =
            count($result['review_lines']);

        $result['supplier_mapping_complete'] =
            $mapping['mapping_complete'];

        $result['document_verification_complete'] =
            $review === [] &&
            $result['unmatched_purchase_cents'] === 0;

        $result['matching_complete'] =
            $result['matching_complete'] &&
            $review === [];

        // Full finance, procurement and credit completeness
        // have not yet been established.
        $result['forecast_ready'] = false;
        $result['open_commitment_cents'] = null;
        $result['source_mode'] = 'reviewed_projection';

        return $result;
    }
}
