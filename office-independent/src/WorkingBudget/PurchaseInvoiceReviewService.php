<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceStore.php';
require_once __DIR__.'/PurchaseInvoiceCanonicalVerifier.php';
require_once __DIR__.'/PurchaseInvoiceAuditVerifier.php';

final class PurchaseInvoiceReviewService
{
    private readonly PurchaseInvoiceAccess $access;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        private readonly Closure $readCanonicalSources,
        private readonly Closure $readDocument
    ) {
        $this->access = new PurchaseInvoiceAccess(
            $db,$actor
        );
    }

    private function requireRegistered(): void
    {
        if (!PurchaseInvoiceEvidenceRegistration::registered(
            $this->db
        )) {
            throw new DomainException(
                'Evidence migration not registered.'
            );
        }
    }

    public function prepare(
        int $projectId,
        array $candidate
    ): array {
        if (!$this->access->allows($projectId,'write')) {
            throw new DomainException(
                'Review access denied.'
            );
        }

        $this->requireRegistered();

        $sources = ($this->readCanonicalSources)(
            $projectId
        );

        $document = ($this->readDocument)(
            $projectId,
            (int)($candidate['document_id'] ?? 0)
        );

        $verified =
            PurchaseInvoiceCanonicalVerifier::verify(
                $projectId,
                $candidate,
                $sources['postings'],
                $sources['procurement_rows'],
                $sources['supplier_map'],
                $document
            );

        $verified['review_hash'] =
            self::reviewHash($verified);

        return $verified;
    }

    public function approve(
        int $projectId,
        array $candidate,
        string $expectedHash,
        string $reason
    ): void {
        if (!$this->access->allows($projectId,'write')) {
            throw new DomainException(
                'Review access denied.'
            );
        }

        $this->requireRegistered();

        if (!preg_match(
            '/^[a-f0-9]{64}$/D',$expectedHash
        )) {
            throw new DomainException(
                'Review snapshot required.'
            );
        }

        $store = new PurchaseInvoiceEvidenceStore(
            $this->db,
            $this->actor,
            $this->access->evidenceAuthorization(),
            function (
                int $project,
                array $input,
                string $actor
            ) use ($expectedHash): array {
                if ($actor !== $this->actor) {
                    throw new DomainException(
                        'Reviewer identity mismatch.'
                    );
                }

                $verified = $this->prepare(
                    $project,$input
                );

                if (!hash_equals(
                    $expectedHash,
                    $verified['review_hash']
                )) {
                    throw new DomainException(
                        'Review snapshot changed.'
                    );
                }

                // Explicit approval by the authenticated
                // reviewer, after server-side validation.
                $verified['verified'] = true;

                return $verified;
            }
        );

        $store->registerAllocation(
            $projectId,$candidate,$reason
        );
    }

    public function read(
        int $projectId
    ): array {
        if (!$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Evidence access denied.'
            );
        }

        $this->requireRegistered();

        $store = new PurchaseInvoiceEvidenceStore(
            $this->db,
            $this->actor,
            $this->access->evidenceAuthorization(),
            static function (): array {
                throw new DomainException(
                    'Read-only evidence service.'
                );
            }
        );

        $audit = new PurchaseInvoiceAuditVerifier(
            $this->db,$this->access
        );

        $verified = [];
        $review = [];

        foreach (
            $store->readAllocations($projectId)
            as $row
        ) {
            if (!$audit->verify($projectId,$row)) {
                $review[] = [
                    'invoice_line_id' =>
                        (int)$row['invoice_line_id'],
                    'reason' => 'audit_verification_failed',
                ];

                continue;
            }

            $statement = $this->db->prepare(
                "SELECT *
                 FROM office_purchase_invoice_evidence_audit
                 WHERE entity_type = 'invoice_allocation'
                   AND entity_id = :entity
                   AND project_id = :project"
            );

            $statement->execute([
                'entity' => (int)$row['invoice_line_id'],
                'project' => $projectId,
            ]);

            $events = $statement->fetchAll(PDO::FETCH_ASSOC);

            if (!PurchaseInvoiceAuditVerifier::approvalRecorded(
                $row,
                $events
            )) {
                $review[] = [
                    'invoice_line_id' =>
                        (int)$row['invoice_line_id'],
                    'reason' =>
                        'historical_authorization_not_verified',
                ];

                continue;
            }

            $verified[] = $row;
        }

        return [
            'allocations' => $verified,
            'review_lines' => $review,
            'audit_consistent' => $review === [],
            'historical_review_verified' => $review === [],
            'forecast_ready' => false,
        ];
    }

    private static function reviewHash(
        array $snapshot
    ): string {
        unset($snapshot['review_hash']);

        ksort($snapshot);

        return hash(
            'sha256',
            json_encode(
                $snapshot,
                JSON_THROW_ON_ERROR
            )
        );
    }
}
