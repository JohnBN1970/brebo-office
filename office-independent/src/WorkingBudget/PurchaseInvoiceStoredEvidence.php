<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use Closure;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceCanonicalVerifier.php';

final class PurchaseInvoiceStoredEvidence
{
    public static function project(
        int $projectId,
        array $storedAllocations,
        array $postings,
        array $procurementRows,
        array $supplierMap,
        Closure $readDocument
    ): array {
        if ($projectId < 1) {
            throw new DomainException('Invalid project.');
        }

        $allocations = [];
        $documents = [];
        $review = [];
        $seen = [];

        foreach ($storedAllocations as $row) {
            $lineId = (int)($row['invoice_line_id'] ?? 0);

            if ($lineId < 1 || isset($seen[$lineId])) {
                throw new DomainException(
                    'Invalid or duplicate stored allocation.'
                );
            }

            $seen[$lineId] = true;

            try {
                if ((int)($row['project_id'] ?? 0)
                    !== $projectId) {
                    throw new DomainException(
                        'Stored project mismatch.'
                    );
                }

                $reviewer = $row['verified_by'] ?? '';
                $reviewedAt = $row['verified_at'] ?? '';

                if (!is_string($reviewer) ||
                    trim($reviewer) === '' ||
                    !is_string($reviewedAt) ||
                    trim($reviewedAt) === '' ||
                    (int)($row['revision'] ?? 0) < 1) {
                    throw new DomainException(
                        'Stored review metadata incomplete.'
                    );
                }

                $documentId =
                    (int)($row['source_document_id'] ?? 0);

                $document = $readDocument(
                    $projectId,
                    $documentId
                );

                $candidate = [
                    'invoice_line_id' => $lineId,
                    'order_id' => (int)$row['order_id'],
                    'document_id' => $documentId,
                    'amount_cents' => (int)$row['amount_cents'],
                    'source_reference' =>
                        $row['source_reference'],
                ];

                $verified =
                    PurchaseInvoiceCanonicalVerifier::verify(
                        $projectId,
                        $candidate,
                        $postings,
                        $procurementRows,
                        $supplierMap,
                        $document
                    );

                foreach ([
                    'posting_id',
                    'order_id',
                    'supplier_id',
                    'amount_cents',
                    'source_document_id'
                ] as $field) {
                    if ($verified[$field] !==
                        (int)($row[$field] ?? 0)) {
                        throw new DomainException(
                            'Stored identity changed.'
                        );
                    }
                }

                foreach ([
                    'source_sha256',
                    'posting_source_hash'
                ] as $field) {
                    if (!is_string($row[$field] ?? null) ||
                        !hash_equals(
                            $verified[$field],
                            $row[$field]
                        )) {
                        throw new DomainException(
                            'Stored source hash changed.'
                        );
                    }
                }

                if ($verified['order_ref'] !==
                    ($row['order_ref'] ?? null)) {
                    throw new DomainException(
                        'Stored order reference changed.'
                    );
                }

                $documents[$documentId] = $document;

                $allocations[] = [
                    'invoice_line_id' => $lineId,
                    'posting_id' => $verified['posting_id'],
                    'project_id' => $projectId,
                    'supplier_id' => $verified['supplier_id'],
                    'amount_cents' => $verified['amount_cents'],
                    'document_id' => $documentId,
                    'document_sha256' =>
                        $verified['source_sha256'],
                    'order_ref' => $verified['order_ref'],

                    // Review metadata is not itself proof
                    // of an authorized historical decision.
                    'reviewed' => false,

                    'reviewed_by' => $reviewer,
                    'reviewed_at' => $reviewedAt,
                    'structural_checks_passed' => true,
                ];

            } catch (DomainException $error) {
                $review[] = [
                    'invoice_line_id' => $lineId,
                    'reason' => 'stored_evidence_invalid',
                ];
            }
        }

        return [
            'allocations' => $allocations,
            'documents' => $documents,
            'review_lines' => $review,
            'structural_checks_complete' => $review === [],
            'historical_review_verified' => false,
        ];
    }
}
