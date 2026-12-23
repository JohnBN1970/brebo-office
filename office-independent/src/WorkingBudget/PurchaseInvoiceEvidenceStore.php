<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use Throwable;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceApprovalEvidence.php';

final class PurchaseInvoiceEvidenceStore
{
    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        private readonly Closure $authorize,
        private readonly Closure $verifyCanonicalEvidence
    ) {
        if (trim($actor) === '') {
            throw new DomainException(
                'Authenticated operator required.'
            );
        }
    }

    public function registerAllocation(
        int $projectId,
        array $candidate,
        string $reason
    ): void {
        if ($projectId < 1 ||
            trim($reason) === '' ||
            strlen($reason) > 500) {
            throw new DomainException(
                'Project and review reason required.'
            );
        }

        $this->checkAccess($projectId,'write');

        if ($this->db->inTransaction()) {
            throw new DomainException(
                'Independent evidence transaction required.'
            );
        }

        $this->db->beginTransaction();

        try {
            $this->checkAccess($projectId,'write');

            // Trusted server-side verification only.
            // Never use an HTTP-supplied verification result.
            $row = ($this->verifyCanonicalEvidence)(
                $projectId,
                $candidate,
                $this->actor
            );

            if (!is_array($row) ||
                ($row['verified'] ?? false) !== true ||
                ($row['project_id'] ?? null) !== $projectId) {
                throw new DomainException(
                    'Canonical evidence not verified.'
                );
            }

            foreach ([
                'invoice_line_id',
                'posting_id',
                'order_id',
                'supplier_id',
                'source_document_id',
                'amount_cents'
            ] as $field) {
                if (!is_int($row[$field] ?? null) ||
                    $row[$field] < 1) {
                    throw new DomainException(
                        'Invalid evidence field: '.$field
                    );
                }
            }

            foreach ([
                'source_sha256',
                'posting_source_hash'
            ] as $field) {
                if (!is_string($row[$field] ?? null) ||
                    !preg_match(
                        '/^[a-f0-9]{64}$/D',
                        $row[$field]
                    )) {
                    throw new DomainException(
                        'Invalid evidence hash.'
                    );
                }
            }

            foreach ([
                'order_ref',
                'source_reference'
            ] as $field) {
                if (!is_string($row[$field] ?? null) ||
                    trim($row[$field]) === '' ||
                    strlen($row[$field]) > 255) {
                    throw new DomainException(
                        'Invalid evidence reference.'
                    );
                }
            }

            $now = gmdate('Y-m-d\TH:i:s\Z');

            $snapshot = [
                'invoice_line_id' => $row['invoice_line_id'],
                'posting_id' => $row['posting_id'],
                'project_id' => $projectId,
                'order_id' => $row['order_id'],
                'order_ref' => $row['order_ref'],
                'supplier_id' => $row['supplier_id'],
                'amount_cents' => $row['amount_cents'],
                'source_document_id' =>
                    $row['source_document_id'],
                'source_sha256' => $row['source_sha256'],
                'source_reference' => $row['source_reference'],
                'posting_source_hash' =>
                    $row['posting_source_hash'],
                'verified_by' => $this->actor,
                'verified_at' => $now,
                'revision' => 1,
            ];

            $q = $this->db->prepare(
                'INSERT INTO '.
                PurchaseInvoiceEvidenceSchema::ALLOCATIONS.
                ' (
                    invoice_line_id,
                    posting_id,
                    project_id,
                    order_id,
                    order_ref,
                    supplier_id,
                    amount_cents,
                    source_document_id,
                    source_sha256,
                    source_reference,
                    posting_source_hash,
                    verified_by,
                    verified_at,
                    revision
                ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
            );

            $q->execute(array_values($snapshot));

            // Recheck authorization before recording approval.
            $this->checkAccess($projectId,'write');

            $auditSnapshot = $snapshot;

            $auditSnapshot['approval_evidence'] = [
                'version' =>
                    PurchaseInvoiceApprovalEvidence::VERSION,
                'allocation_hash' =>
                    PurchaseInvoiceApprovalEvidence::fingerprint(
                        $snapshot
                    ),
                'actor' => $this->actor,
                'project_id' => $projectId,
                'permission' => 'write',
                'decision' => 'allowed',
                'checked_at' => $now,
                'source' => 'server_evidence_transaction',
            ];

            $audit = $this->db->prepare(
                'INSERT INTO '.
                PurchaseInvoiceEvidenceSchema::AUDIT.
                ' (
                    entity_type,
                    entity_id,
                    project_id,
                    event_type,
                    operator_id,
                    reason,
                    previous_json,
                    snapshot_json,
                    created_at
                ) VALUES (?,?,?,?,?,?,?,?,?)'
            );

            $audit->execute([
                'invoice_allocation',
                $row['invoice_line_id'],
                $projectId,
                'verified',
                $this->actor,
                $reason,
                null,
                json_encode(
                    $auditSnapshot,
                    JSON_THROW_ON_ERROR
                ),
                $now,
            ]);

            $this->db->commit();

        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }

    public function readAllocations(
        int $projectId
    ): array {
        $this->checkAccess($projectId,'read');

        $q = $this->db->prepare(
            'SELECT * FROM '.
            PurchaseInvoiceEvidenceSchema::ALLOCATIONS.
            ' WHERE project_id=?
              ORDER BY invoice_line_id'
        );

        $q->execute([$projectId]);

        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    private function checkAccess(
        int $projectId,
        string $permission
    ): void {
        if ($projectId < 1 ||
            ($this->authorize)(
                $this->actor,
                $projectId,
                $permission
            ) !== true) {
            throw new DomainException(
                'Evidence access denied.'
            );
        }
    }
}
