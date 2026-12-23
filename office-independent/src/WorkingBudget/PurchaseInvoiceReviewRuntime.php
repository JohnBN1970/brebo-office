<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;
use Brebo\Office\Finance\Center\Ledger;

require_once dirname(__DIR__).'/Finance/Center/Ledger.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';

require_once dirname(__DIR__).'/Documents/OfficeProjectDocumentService.php';
require_once dirname(__DIR__).'/Documents/OfficeDocumentRegistry.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

require_once __DIR__.'/PurchaseInvoiceLedgerReader.php';
require_once __DIR__.'/PurchaseInvoiceOrderReader.php';
require_once __DIR__.'/PurchaseInvoiceDocumentReader.php';
require_once __DIR__.'/PurchaseInvoiceDocumentAuthorization.php';
require_once __DIR__.'/PurchaseInvoiceReviewService.php';
require_once __DIR__.'/PurchaseInvoiceStoredEvidence.php';
require_once __DIR__.'/PurchaseInvoiceProjectService.php';
require_once __DIR__.'/PurchaseInvoiceLedgerScope.php';
require_once __DIR__.'/PurchaseInvoiceProcurementProof.php';

final class PurchaseInvoiceReviewRuntime
{
    private readonly PurchaseInvoiceAccess $access;

    private readonly PurchaseInvoiceLedgerReader $finance;

    private readonly PurchaseInvoiceOrderReader $procurement;

    private readonly PurchaseInvoiceDocumentReader $documents;

    private readonly PurchaseInvoiceReviewService $review;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        Closure $contextAuthorization,
        private readonly Closure $verifiedSupplierReader
    ) {
        $this->access = new PurchaseInvoiceAccess(
            $db,$actor
        );

        $ledger = new Ledger($db,$actor);

        $this->finance =
            new PurchaseInvoiceLedgerReader($ledger);

        $this->procurement =
            new PurchaseInvoiceOrderReader($db,$ledger);

        $documentAccess =
            new PurchaseInvoiceDocumentAuthorization(
                $db,
                $actor,
                $contextAuthorization
            );


        $nativeDocuments =
            new \Brebo\Office\Documents\OfficeProjectDocumentService(
                $db,
                new \Brebo\Office\Documents\OfficePrivateFileStorage(
                    (string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')
                ),
                new \Brebo\Office\Documents\OfficeDocumentRegistry($db),
                new \Brebo\Office\Project\OfficeNativeProjectAccess($db)
            );

        $this->documents =
            new PurchaseInvoiceDocumentReader(
                $db,
                function(int $project,int $document) use (
                    $documentAccess,$nativeDocuments
                ): bool {
                    if (!$this->access->allows($project,'read') ||
                        !$documentAccess->authorize(
                            $project,$document
                        )) {
                        return false;
                    }

                    $nativeDocuments->authorizedDownload(
                        (int)$this->actor,
                        $project,
                        $document
                    );

                    return true;
                }
            );

        $this->review =
            new PurchaseInvoiceReviewService(
                $db,
                $actor,
                fn(int $project): array =>
                    $this->sources($project),
                fn(int $project,int $document): array =>
                    $this->documents->read(
                        $project,$document
                    )
            );
    }

    public function sources(int $projectId): array
    {
        if (!$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Project evidence access denied.'
            );
        }

        $finance = $this->finance->read($projectId);

        $procurement =
            $this->procurement->read($projectId);

        $supplierMap =
            ($this->verifiedSupplierReader)($projectId);

        return self::assemble(
            $projectId,
            $finance,
            $procurement,
            $supplierMap
        );
    }

    public static function assemble(
        int $projectId,
        array $finance,
        array $procurement,
        array $supplierMap
    ): array {
        if ($projectId < 1 ||
            ($finance['project_id'] ?? null)
                !== $projectId ||
            ($procurement['project_id'] ?? null)
                !== $projectId ||
            !is_array($finance['postings'] ?? null) ||
            !is_array($procurement['rows'] ?? null)) {
            throw new DomainException(
                'Canonical source context mismatch.'
            );
        }

        $seen = [];

        foreach ($supplierMap as $relation => $supplier) {
            if (!is_int($relation) ||
                $relation < 1 ||
                !is_int($supplier) ||
                $supplier < 1 ||
                isset($seen[$supplier])) {
                throw new DomainException(
                    'Invalid verified supplier mapping.'
                );
            }

            $seen[$supplier] = true;
        }

        return [
            'project_id' => $projectId,
            'postings' => $finance['postings'],
            'procurement_rows' => $procurement['rows'],
            'supplier_map' => $supplierMap,
            'finance_complete' => false,
            'procurement_complete' => false,
        ];
    }

    public function prepare(
        int $projectId,
        array $candidate
    ): array {
        return $this->review->prepare(
            $projectId,$candidate
        );
    }

    public function approve(
        int $projectId,
        array $candidate,
        string $reviewHash,
        string $reason
    ): void {
        $this->review->approve(
            $projectId,
            $candidate,
            $reviewHash,
            $reason
        );
    }


    public static function reviewedAllocations(
        array $audited,
        array $structural
    ): array {
        $approved = [];

        foreach ($audited as $row) {
            $id = filter_var(
                $row['invoice_line_id'] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($id === false || $id < 1 ||
                isset($approved[$id])) {
                throw new \DomainException(
                    'Invalid audited allocation.'
                );
            }

            $approved[$id] = $row;
        }

        $result = [];
        $seen = [];

        foreach ($structural as $row) {
            $id = $row['invoice_line_id'] ?? null;

            if (!is_int($id) || $id < 1 ||
                isset($seen[$id])) {
                throw new \DomainException(
                    'Invalid structural allocation.'
                );
            }

            $seen[$id] = true;

            $audit = $approved[$id] ?? [];

            $valid =
                ($row['structural_checks_passed'] ?? false)
                    === true &&
                isset($audit['verified_by']) &&
                isset($audit['verified_at']) &&
                (string)$audit['verified_by'] !== '' &&
                (string)$audit['verified_at'] !== '' &&
                ($row['reviewed_by'] ?? null)
                    === $audit['verified_by'] &&
                ($row['reviewed_at'] ?? null)
                    === $audit['verified_at'];

            foreach ([
                'posting_id',
                'project_id',
                'supplier_id',
                'amount_cents'
            ] as $key) {
                $value = filter_var(
                    $audit[$key] ?? null,
                    FILTER_VALIDATE_INT
                );

                if ($value === false ||
                    ($row[$key] ?? null) !== $value) {
                    $valid = false;
                }
            }

            if (($row['order_ref'] ?? null)
                    !== ($audit['order_ref'] ?? null) ||
                ($row['document_sha256'] ?? null)
                    !== ($audit['source_sha256'] ?? null) ||
                ($row['document_id'] ?? null)
                    !== (int)($audit['source_document_id'] ?? 0)) {
                $valid = false;
            }

            $row['reviewed'] = $valid;

            $result[] = $row;
        }

        return $result;
    }


    public function readDashboard(int $projectId): array
    {
        $sources = $this->sources($projectId);
        $review = $this->readEvidence($projectId);

        $dashboard = self::dashboardProjection(
            $projectId,
            $sources,
            $review
        );

        $dashboard['ledger_proof'] =
            (new PurchaseInvoiceLedgerScope(
                $this->db,$this->actor
            ))->verify(
                $projectId,
                $sources['postings']
            );

        $dashboard['procurement_proof'] =
            (new PurchaseInvoiceProcurementProof(
                $this->db,$this->actor
            ))->verify(
                $projectId,
                $sources['procurement_rows']
            );

        return $dashboard;
    }

    public static function dashboardProjection(
        int $projectId,
        array $sources,
        array $review
    ): array {
        if ($projectId < 1 ||
            ($sources['project_id'] ?? null) !== $projectId) {
            throw new DomainException(
                'Dashboard project context mismatch.'
            );
        }

        $evidence = [];
        $rejected = [];

        foreach ($review['allocations'] ?? [] as $row) {
            $id = $row['invoice_line_id'] ?? null;
            $documentId = $row['document_id'] ?? null;

            $document =
                $review['documents'][$documentId] ?? [];

            $valid =
                ($review['audit_consistent'] ?? false)
                    === true &&
                ($row['reviewed'] ?? false) === true &&
                ($row['structural_checks_passed'] ?? false)
                    === true &&
                ($row['project_id'] ?? null) === $projectId &&
                ($document['integrity_verified'] ?? false)
                    === true &&
                ($document['project_id'] ?? null)
                    === $projectId &&
                ($document['document_id'] ?? null)
                    === $documentId &&
                is_string($row['document_sha256'] ?? null) &&
                is_string($document['sha256'] ?? null) &&
                hash_equals(
                    $document['sha256'],
                    $row['document_sha256']
                );

            if (!$valid) {
                $rejected[] = [
                    'invoice_line_id'=>$id,
                    'reason'=>'dashboard_evidence_unverified',
                ];

                continue;
            }

            $evidence[] = [
                'invoice_line_id'=>$id,
                'project_id'=>$projectId,
                'supplier_id'=>$row['supplier_id'],
                'amount_cents'=>$row['amount_cents'],
                'order_ref'=>$row['order_ref'],
                'verified'=>true,
                'evidence_ref'=>'document:'.
                    $documentId.':'.
                    $row['document_sha256'],
            ];
        }

        $result = PurchaseInvoiceProjectService::project(
            $projectId,
            $sources['postings'],
            $sources['procurement_rows'],
            $evidence,
            $sources['supplier_map']
        );

        $result['review_lines'] = array_merge(
            $result['review_lines'],
            $review['review_lines'] ?? [],
            $rejected
        );

        $result['review_count'] =
            count($result['review_lines']);

        $result['reviewed_allocation_count'] =
            count($evidence);

        $result['matching_complete'] =
            $result['matching_complete'] &&
            $result['review_count'] === 0;

        $result['source_mode'] =
            'audited_dashboard_projection';

        $result['allocation_audit_consistent'] =
            ($review['audit_consistent'] ?? null) === true;

        $result['allocation_review_count'] =
            count($review['review_lines'] ?? []);

        $result['historical_review_verified'] =
            ($review['historical_review_verified'] ?? false)
                === true &&
            $result['allocation_audit_consistent'] &&
            $result['allocation_review_count'] === 0;

        $result['allocation_audit_complete'] =
            $result['historical_review_verified'] &&
            ($result['matching_complete'] ?? false) === true &&
            ($result['document_verification_complete'] ?? false)
                === true;
        $result['forecast_ready'] = false;
        $result['open_commitment_cents'] = null;

        return $result;
    }

    public function readEvidence(
        int $projectId
    ): array {
        $sources = $this->sources($projectId);

        $stored = $this->review->read($projectId);

        $result =
            PurchaseInvoiceStoredEvidence::project(
                $projectId,
                $stored['allocations'],
                $sources['postings'],
                $sources['procurement_rows'],
                $sources['supplier_map'],
                fn(int $project,int $document): array =>
                    $this->documents->read(
                        $project,$document
                    )
            );

        $result['allocations'] =
            self::reviewedAllocations(
                $stored['allocations'],
                $result['allocations']
            );

        $result['audited_allocation_count'] = count(
            array_filter(
                $result['allocations'],
                static fn(array $row): bool =>
                    ($row['reviewed'] ?? false) === true
            )
        );


        $result['review_lines'] = array_merge(
            $stored['review_lines'],
            $result['review_lines']
        );

        $result['audit_consistent'] =
            $stored['audit_consistent'];

        // Historical authorization requires recorded
        // server-side approval and consistent audit evidence.
        $result['historical_review_verified'] =
            ($stored['historical_review_verified'] ?? false)
                === true &&
            ($stored['audit_consistent'] ?? false)
                === true;

        $result['forecast_ready'] = false;

        return $result;
    }
}
