<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceApprovalEvidence.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';
require_once __DIR__.'/PurchaseInvoiceAccess.php';

final class PurchaseInvoiceAuditVerifier
{
    public function __construct(
        private readonly PDO $db,
        private readonly PurchaseInvoiceAccess $access
    ) {}

    public function verify(
        int $projectId,
        array $allocation
    ): bool {
        if (!$this->access->allows($projectId,'read')) {
            throw new DomainException(
                'Evidence access denied.'
            );
        }

        if (!PurchaseInvoiceEvidenceRegistration::registered(
            $this->db
        )) {
            return false;
        }

        if ((int)($allocation['project_id'] ?? 0)
                !== $projectId ||
            (int)($allocation['invoice_line_id'] ?? 0)
                < 1) {
            return false;
        }

        $q = $this->db->prepare(
            'SELECT * FROM '.
            PurchaseInvoiceEvidenceSchema::AUDIT.
            " WHERE entity_type='invoice_allocation'
                AND entity_id=?
                AND project_id=?
              ORDER BY id"
        );

        $q->execute([
            (int)$allocation['invoice_line_id'],
            $projectId,
        ]);

        return self::matches(
            $allocation,
            $q->fetchAll(PDO::FETCH_ASSOC)
        );
    }

    public static function matches(
        array $allocation,
        array $events
    ): bool {
        // Only the original registration is supported.
        // Corrections and revocations require a new
        // explicitly reviewed lifecycle implementation.
        if (count($events) !== 1 ||
            (int)($allocation['revision'] ?? 0) !== 1) {
            return false;
        }

        $event = $events[0];

        if (($event['entity_type'] ?? '')
                !== 'invoice_allocation' ||
            ($event['event_type'] ?? '')
                !== 'verified' ||
            (int)($event['entity_id'] ?? 0)
                !== (int)($allocation['invoice_line_id'] ?? 0) ||
            (int)($event['project_id'] ?? 0)
                !== (int)($allocation['project_id'] ?? 0) ||
            ($event['previous_json'] ?? null) !== null) {
            return false;
        }

        $actor = $allocation['verified_by'] ?? '';
        $date = $allocation['verified_at'] ?? '';

        if (!is_string($actor) ||
            trim($actor) === '' ||
            !is_string($date) ||
            trim($date) === '' ||
            ($event['operator_id'] ?? null) !== $actor ||
            ($event['created_at'] ?? null) !== $date ||
            trim((string)($event['reason'] ?? '')) === '') {
            return false;
        }

        try {
            $snapshot = json_decode(
                (string)($event['snapshot_json'] ?? ''),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $error) {
            return false;
        }

        if (!is_array($snapshot)) {
            return false;
        }

        foreach ([
            'invoice_line_id',
            'posting_id',
            'project_id',
            'order_id',
            'supplier_id',
            'amount_cents',
            'source_document_id',
            'revision'
        ] as $field) {
            $actual = filter_var(
                $allocation[$field] ?? null,
                FILTER_VALIDATE_INT
            );

            $expected = filter_var(
                $snapshot[$field] ?? null,
                FILTER_VALIDATE_INT
            );

            if ($actual === false ||
                $expected === false ||
                $actual < 1 ||
                $actual !== $expected) {
                return false;
            }
        }

        foreach ([
            'order_ref',
            'source_sha256',
            'source_reference',
            'posting_source_hash',
            'verified_by',
            'verified_at'
        ] as $field) {
            $actual = $allocation[$field] ?? null;
            $expected = $snapshot[$field] ?? null;

            if (!is_string($actual) ||
                !is_string($expected) ||
                trim($actual) === '' ||
                !hash_equals($expected,$actual)) {
                return false;
            }
        }

        return true;
    }
    public static function approvalRecorded(
        array $allocation,
        array $events
    ): bool {
        if (!self::matches($allocation,$events)) {
            return false;
        }

        try {
            $snapshot = json_decode(
                (string)$events[0]['snapshot_json'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            $evidence = $snapshot['approval_evidence'] ?? null;

            if (!is_array($evidence)) {
                return false;
            }

            return
                PurchaseInvoiceApprovalEvidence::matches(
                    $allocation,$evidence
                ) &&
                ($evidence['actor'] ?? null)
                    === $allocation['verified_by'] &&
                ($evidence['project_id'] ?? null)
                    === (int)$allocation['project_id'] &&
                ($evidence['permission'] ?? null)
                    === 'write' &&
                ($evidence['decision'] ?? null)
                    === 'allowed' &&
                ($evidence['checked_at'] ?? null)
                    === $allocation['verified_at'] &&
                ($evidence['source'] ?? null)
                    === 'server_evidence_transaction';

        } catch (\Throwable) {
            return false;
        }
    }

}
