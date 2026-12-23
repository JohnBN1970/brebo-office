<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceReviewRuntime.php';
require_once __DIR__.'/PurchaseInvoiceSupplierRegistry.php';
require_once __DIR__.'/PurchaseInvoiceSupplierSource.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';

require_once dirname(__DIR__).'/Documents/OfficeProjectDocumentService.php';
require_once dirname(__DIR__).'/Documents/OfficeDocumentRegistry.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Project/OfficeNativeProjectAccess.php';

require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';
require_once __DIR__.'/PurchaseInvoiceReceiptReader.php';
require_once __DIR__.'/PurchaseInvoiceReadSnapshot.php';
require_once __DIR__.'/PurchaseInvoiceForecastRelease.php';
require_once __DIR__.'/PurchaseInvoiceSnapshotProof.php';
require_once __DIR__.'/PurchaseInvoiceProcurementProof.php';
require_once __DIR__.'/PurchaseInvoiceReceiptReconciliation.php';

final class PurchaseInvoiceDashboardReader
{
    private readonly PurchaseInvoiceAccess $access;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        private readonly Closure $contextAuthorization
    ) {
        $this->access = new PurchaseInvoiceAccess(
            $db,$actor
        );
    }


public function read(int $projectId): array
    {
        if (!$this->access->allows(
            $projectId,'read'
        )) {
            throw new \DomainException(
                'Dashboard project access denied.'
            );
        }

        $snapshot =
            PurchaseInvoiceReadSnapshot::read(
                $this->db,
                fn(): array =>
                    $this->readWithinSnapshot(
                        $projectId
                    )
            );

        if (($snapshot['snapshot_read_completed']
                ?? false) !== true ||
            !is_array($snapshot['data'] ?? null)) {
            throw new \DomainException(
                'Dashboard snapshot incomplete.'
            );
        }

        $result = $snapshot['data'];

        if (($result['project_id'] ?? null)
                !== $projectId) {
            throw new \DomainException(
                'Dashboard project mismatch.'
            );
        }


        $result['snapshot_read_completed'] = true;

        $ledgerProof =
            PurchaseInvoiceSnapshotProof::ledger(
                $result['ledger_proof'] ?? [],
                true
            );

        $result['ledger_snapshot_verified'] =
            $ledgerProof['ledger_snapshot_verified'];


        $procurementProof =
            PurchaseInvoiceProcurementProof::release(
                $result['procurement_proof'] ?? [],
                true
            );

        $result['procurement_snapshot_verified'] =
            $procurementProof['procurement_snapshot_verified'];

        $creditCount = $result['credit_posting_count'] ?? null;
        $validatedCount = $result['validated_credit_posting_count'] ?? null;

        $result['credit_history_complete'] =
            ($result['snapshot_read_completed'] ?? false) === true &&
            ($ledgerProof['ledger_snapshot_verified'] ?? false) === true &&
            ($ledgerProof['ledger_scope_complete'] ?? false) === true &&
            ($ledgerProof['ledger_totals_verified'] ?? false) === true &&
            ($result['credit_history_projection_valid'] ?? false) === true &&
            ($result['credit_projection_valid'] ?? false) === true &&
            is_int($creditCount) &&
            $creditCount >= 0 &&
            is_int($validatedCount) &&
            $validatedCount === $creditCount;

        // Only independently verified source evidence
        // may release automatic financial forecasting.

        $evidence = [
            'ledger_scope_complete' =>
                $ledgerProof['ledger_scope_complete'],
            'ledger_totals_verified' =>
                $ledgerProof['ledger_totals_verified'],
            'procurement_scope_complete' =>
                $procurementProof['procurement_scope_complete'],
            'procurement_totals_verified' =>
                $procurementProof['procurement_totals_verified'],
            'supplier_mapping_complete' =>
                ($result['supplier_mapping_complete']
                    ?? false) === true,
            'document_verification_complete' =>
                ($result['document_verification_complete']
                    ?? null) === true &&
                ($result['allocation_audit_consistent']
                    ?? null) === true &&
                ($result['allocation_review_count']
                    ?? null) === 0,
            'allocation_audit_complete' =>
                ($result['allocation_audit_complete']
                    ?? null) === true &&
                ($result['allocation_audit_consistent']
                    ?? null) === true &&
                ($result['allocation_review_count']
                    ?? null) === 0 &&
                ($result['historical_review_verified']
                    ?? null) === true,
            'credit_history_complete' =>
                ($result['credit_history_complete']
                    ?? false) === true,
            'credit_booking_supported' =>
                ($result['credit_booking_supported']
                    ?? false) === true,
            'consistent_snapshot' =>
                ($result['snapshot_read_completed']
                    ?? false) === true &&
                ($ledgerProof['ledger_snapshot_verified']
                    ?? false) === true &&
                ($procurementProof['procurement_snapshot_verified']
                    ?? false) === true,
        ];

        return PurchaseInvoiceForecastRelease::apply(
            $result,
            $evidence
        );
    }

    private function readWithinSnapshot(
        int $projectId
    ): array
    {
        if (!$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Dashboard evidence access denied.'
            );
        }

        if (!PurchaseInvoiceEvidenceRegistration::registered(
            $this->db
        )) {
            throw new DomainException(
                'Dashboard evidence unavailable.'
            );
        }

        $supplierSource =
            new PurchaseInvoiceSupplierSource(
                $this->db,$this->actor
            );

        $documentAccess =
            new PurchaseInvoiceDocumentAuthorization(
                $this->db,
                $this->actor,
                $this->contextAuthorization
            );


        $nativeDocuments =
            new \Brebo\Office\Documents\OfficeProjectDocumentService(
                $this->db,
                new \Brebo\Office\Documents\OfficePrivateFileStorage(
                    (string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')
                ),
                new \Brebo\Office\Documents\OfficeDocumentRegistry(
                    $this->db
                ),
                new \Brebo\Office\Project\OfficeNativeProjectAccess(
                    $this->db
                )
            );

        $documentReader =
            new PurchaseInvoiceDocumentReader(
                $this->db,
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

        $registry =
            new PurchaseInvoiceSupplierRegistry(
                $this->db,
                $this->actor,
                fn(int $project): array =>
                    $supplierSource->read($project),
                fn(int $project,int $document): array =>
                    $documentReader->read(
                        $project,$document
                    )
            );

        $supplierEvidence = $registry->read($projectId);

        $runtime =
            new PurchaseInvoiceReviewRuntime(
                $this->db,
                $this->actor,
                $this->contextAuthorization,
                static function(int $project) use (
                    $projectId,$supplierEvidence
                ): array {
                    if ($project !== $projectId) {
                        throw new DomainException(
                            'Supplier project mismatch.'
                        );
                    }

                    return $supplierEvidence['supplier_map'];
                }
            );

        $dashboard = self::combine(
            $runtime->readDashboard($projectId),
            $supplierEvidence
        );

        $receipts = (new PurchaseInvoiceReceiptReader(
            $this->db,$this->actor
        ))->read($projectId);

        return PurchaseInvoiceReceiptReconciliation::combine(
            $projectId,$dashboard,$receipts
        );
    }

    public static function combine(
        array $dashboard,
        array $supplierEvidence
    ): array {
        $dashboard['review_lines'] = array_merge(
            $dashboard['review_lines'] ?? [],
            $supplierEvidence['review_lines'] ?? []
        );

        $dashboard['review_count'] =
            count($dashboard['review_lines']);

        $dashboard['supplier_mapping_complete'] =
            ($supplierEvidence['mapping_complete'] ?? false)
                === true;

        $dashboard['matching_complete'] =
            ($dashboard['matching_complete'] ?? false)
                === true &&
            $dashboard['supplier_mapping_complete'] &&
            $dashboard['review_count'] === 0;

        $dashboard['historical_review_verified'] =
            ($dashboard['historical_review_verified'] ?? false)
                === true &&
            ($supplierEvidence['historical_authorization_proven']
                ?? false) === true &&
            $dashboard['supplier_mapping_complete'] &&
            $dashboard['review_count'] === 0;
        require_once __DIR__.'/PurchaseInvoiceCompleteness.php';

        $completeness = PurchaseInvoiceCompleteness::evaluate([
            'ledger_scope_complete' => false,
            'ledger_totals_verified' => false,
            'procurement_scope_complete' => false,
            'procurement_totals_verified' => false,
            'supplier_mapping_complete' =>
                ($dashboard['supplier_mapping_complete'] ?? false) === true,
            'document_verification_complete' =>
                ($dashboard['document_verification_complete'] ?? false) === true,
            'allocation_audit_complete' => false,
            'credit_history_complete' =>
                ($dashboard['credit_history_complete'] ?? false) === true,
            'credit_booking_supported' =>
                ($dashboard['credit_booking_supported'] ?? false) === true,
            'consistent_snapshot' => false,
            'review_count' => $dashboard['review_count'] ?? null,
            'unmatched_cents' =>
                $dashboard['unmatched_purchase_cents'] ?? null,
        ]);

        $dashboard['completeness'] = $completeness;
        $dashboard['finance_complete'] =
            $completeness['finance_complete'];
        $dashboard['procurement_complete'] =
            $completeness['procurement_complete'];
        $dashboard['forecast_ready'] =
            $completeness['forecast_ready'];
        $dashboard['completeness_blocking_reasons'] =
            $completeness['blocking_reasons'];
        $dashboard['open_commitment_cents'] = null;

        $dashboard['source_mode'] =
            'authorized_reviewed_dashboard';

        return $dashboard;
    }
}
