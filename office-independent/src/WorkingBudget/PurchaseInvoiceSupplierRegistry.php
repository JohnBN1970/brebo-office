<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use DomainException;

require_once __DIR__.'/PurchaseInvoiceAccess.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceSchema.php';
require_once __DIR__.'/PurchaseInvoiceEvidenceRegistration.php';

final class PurchaseInvoiceSupplierRegistry
{
    private readonly PurchaseInvoiceAccess $access;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor,
        private readonly Closure $readSources,
        private readonly Closure $readDocument
    ) {
        $this->access = new PurchaseInvoiceAccess(
            $db,$actor
        );
    }

    private function requireAccess(
        int $projectId,
        string $permission
    ): void {
        if (!$this->access->allows(
            $projectId,$permission
        )) {
            throw new DomainException(
                'Supplier registry access denied.'
            );
        }

        if (!PurchaseInvoiceEvidenceRegistration::registered(
            $this->db
        )) {
            throw new DomainException(
                'Supplier registry unavailable.'
            );
        }
    }

    public function prepare(
        int $projectId,
        int $relationId,
        int $supplierId,
        int $documentId,
        string $reference
    ): array {
        $this->requireAccess($projectId,'write');

        if (min(
            $relationId,$supplierId,$documentId
        ) < 1 ||
            trim($reference) === '' ||
            strlen($reference) > 255) {
            throw new DomainException(
                'Invalid supplier evidence.'
            );
        }

        $sources = ($this->readSources)(
            $projectId
        );

        if (($sources['project_id'] ?? null)
            !== $projectId) {
            throw new DomainException(
                'Supplier source project mismatch.'
            );
        }

        $relations = array_column(
            $sources['relations'],'id'
        );

        $suppliers = array_column(
            $sources['suppliers'],'id'
        );

        if (!in_array($relationId,$relations,true) ||
            !in_array($supplierId,$suppliers,true)) {
            throw new DomainException(
                'Canonical supplier identity missing.'
            );
        }

        $document = ($this->readDocument)(
            $projectId,$documentId
        );

        $hash = $document['sha256'] ?? '';

        if (($document['integrity_verified'] ?? false)
                !== true ||
            ($document['project_id'] ?? null)
                !== $projectId ||
            ($document['document_id'] ?? null)
                !== $documentId ||
            !is_string($hash) ||
            !preg_match('/^[a-f0-9]{64}$/D',$hash)) {
            throw new DomainException(
                'Supplier document not verified.'
            );
        }

        $snapshot = [
            'project_id' => $projectId,
            'relation_id' => $relationId,
            'supplier_id' => $supplierId,
            'source_document_id' => $documentId,
            'source_sha256' => $hash,
            'source_reference' => $reference,
        ];

        return [
            'snapshot' => $snapshot,
            'review_hash' => hash(
                'sha256',
                json_encode(
                    $snapshot,
                    JSON_THROW_ON_ERROR
                )
            ),
            'verified' => false,
        ];
    }

    public function approve(
        int $projectId,
        int $relationId,
        int $supplierId,
        int $documentId,
        string $reference,
        string $expectedHash,
        string $reason
    ): void {
        $this->requireAccess($projectId,'write');

        if (trim($reason) === '' ||
            strlen($reason) > 500 ||
            $this->db->inTransaction()) {
            throw new DomainException(
                'Invalid supplier approval.'
            );
        }

        $this->db->beginTransaction();

        try {
            $prepared = $this->prepare(
                $projectId,
                $relationId,
                $supplierId,
                $documentId,
                $reference
            );

            if (!hash_equals(
                $prepared['review_hash'],
                $expectedHash
            )) {
                throw new DomainException(
                    'Supplier review snapshot changed.'
                );
            }

            $row = $prepared['snapshot'];

            $row['verified_by'] = $this->actor;
            $row['verified_at'] = gmdate(
                'Y-m-d\TH:i:s\Z'
            );
            $row['revision'] = 1;

            $q = $this->db->prepare(
                'INSERT INTO '.
                PurchaseInvoiceEvidenceSchema::SUPPLIERS.
                ' (project_id,relation_id,supplier_id,
                   source_document_id,source_sha256,
                   source_reference,verified_by,
                   verified_at,revision)
                  VALUES (?,?,?,?,?,?,?,?,?)'
            );

            $q->execute(array_values($row));

            if (!$this->access->allows($projectId,'write')) {
                throw new DomainException(
                    'Supplier approval access denied.'
                );
            }

            $auditSnapshot = $row;

            $auditSnapshot['approval_evidence'] = [
                'version' => 1,
                'actor' => $this->actor,
                'project_id' => $projectId,
                'permission' => 'write',
                'decision' => 'allowed',
                'checked_at' => $row['verified_at'],
                'source' => 'server_evidence_transaction',
            ];

            $q = $this->db->prepare(
                'INSERT INTO '.
                PurchaseInvoiceEvidenceSchema::AUDIT.
                ' (entity_type,entity_id,project_id,
                   event_type,operator_id,reason,
                   previous_json,snapshot_json,created_at)
                  VALUES (?,?,?,?,?,?,?,?,?)'
            );

            $q->execute([
                'supplier_link',
                $relationId,
                $projectId,
                'verified',
                $this->actor,
                $reason,
                null,
                json_encode(
                    $auditSnapshot,JSON_THROW_ON_ERROR
                ),
                $row['verified_at'],
            ]);

            $this->db->commit();

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }

    public function read(int $projectId): array
    {
        $this->requireAccess($projectId,'read');

        $sources = ($this->readSources)(
            $projectId
        );

        if (($sources['project_id'] ?? null)
            !== $projectId) {
            throw new DomainException(
                'Supplier source project mismatch.'
            );
        }

        $map = [];
        $review = $sources['review_lines'] ?? [];

        if (!is_array($review)) {
            throw new DomainException(
                'Invalid supplier source review.'
            );
        }

        $suppliers = array_column(
            $sources['suppliers'],'id'
        );

        // No financial suppliers means there is no
        // invoice identity to reconcile yet.
        if ($suppliers === [] && $review === []) {
            return [
                'supplier_map'=>[],
                'review_lines'=>[],
                'mapping_complete'=>true,
                'historical_authorization_proven'=>false,
            ];
        }

        foreach ($sources['relations'] as $relation) {
            $relationId = (int)$relation['id'];

            $q = $this->db->prepare(
                'SELECT * FROM '.
                PurchaseInvoiceEvidenceSchema::SUPPLIERS.
                ' WHERE project_id=? AND relation_id=?'
            );

            $q->execute([$projectId,$relationId]);

            $row = $q->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_mapping_missing',
                ];
                continue;
            }

            $supplierId = (int)$row['supplier_id'];

            if (!in_array(
                $supplierId,$suppliers,true
            )) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_identity_unavailable',
                ];
                continue;
            }

            $q = $this->db->prepare(
                'SELECT * FROM '.
                PurchaseInvoiceEvidenceSchema::AUDIT.
                " WHERE entity_type='supplier_link'
                    AND project_id=?
                    AND entity_id=?
                  ORDER BY id"
            );

            $q->execute([$projectId,$relationId]);

            $events = $q->fetchAll(PDO::FETCH_ASSOC);

            if (!self::auditMatches($row,$events)) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_audit_invalid',
                ];
                continue;
            }

            if (!self::approvalRecorded($row,$events)) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_authorization_not_verified',
                ];
                continue;
            }

            // Do not expose or reuse another project's
            // private evidence without authorization.
            if ((int)$events[0]['project_id']
                !== $projectId) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_evidence_context_review',
                ];
                continue;
            }

            try {
                $document = ($this->readDocument)(
                    $projectId,
                    (int)$row['source_document_id']
                );

                if (($document['integrity_verified'] ?? false)
                        !== true ||
                    ($document['project_id'] ?? null)
                        !== $projectId ||
                    ($document['document_id'] ?? null)
                        !== (int)$row['source_document_id'] ||
                    !hash_equals(
                        $row['source_sha256'],
                        (string)($document['sha256'] ?? '')
                    )) {
                    throw new DomainException(
                        'Supplier document changed.'
                    );
                }

            } catch (\RuntimeException|\DomainException $error) {
                $review[] = [
                    'relation_id'=>$relationId,
                    'reason'=>'supplier_document_invalid',
                ];
                continue;
            }

            $map[$relationId] = $supplierId;
        }

        return [
            'supplier_map'=>$map,
            'review_lines'=>$review,
            'mapping_complete'=>$review === [],
            'historical_authorization_proven'=>
                $review === [] && $map !== [],
        ];
    }

    public static function approvalRecorded(
        array $row,
        array $events
    ): bool {
        if (!self::auditMatches($row,$events)) {
            return false;
        }

        try {
            $snapshot = json_decode(
                $events[0]['snapshot_json'],
                true,512,JSON_THROW_ON_ERROR
            );

            $proof = $snapshot['approval_evidence'] ?? null;

            return is_array($proof) &&
                ($proof['version'] ?? null) === 1 &&
                ($proof['actor'] ?? null)
                    === $row['verified_by'] &&
                ($proof['project_id'] ?? null)
                    === (int)$row['project_id'] &&
                ($proof['permission'] ?? null)
                    === 'write' &&
                ($proof['decision'] ?? null)
                    === 'allowed' &&
                ($proof['checked_at'] ?? null)
                    === $row['verified_at'] &&
                ($proof['source'] ?? null)
                    === 'server_evidence_transaction';

        } catch (\Throwable) {
            return false;
        }
    }

    public static function auditMatches(
        array $row,
        array $events
    ): bool {
        if (count($events) !== 1 ||
            (int)($row['revision'] ?? 0) !== 1) {
            return false;
        }

        $event = $events[0];

        $projectId = filter_var(
            $row['project_id'] ?? null,
            FILTER_VALIDATE_INT
        );

        if ($projectId === false ||
            $projectId < 1 ||
            (int)($event['project_id'] ?? 0)
                !== $projectId) {
            return false;
        }

        if (($event['entity_type'] ?? '')
                !== 'supplier_link' ||
            ($event['event_type'] ?? '')
                !== 'verified' ||
            (int)($event['entity_id'] ?? 0)
                !== (int)$row['relation_id'] ||
            ($event['operator_id'] ?? '')
                !== $row['verified_by'] ||
            ($event['created_at'] ?? '')
                !== $row['verified_at'] ||
            ($event['previous_json'] ?? null)
                !== null ||
            trim((string)($event['reason'] ?? ''))
                === '') {
            return false;
        }

        try {
            $snapshot = json_decode(
                $event['snapshot_json'],
                true,512,JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $error) {
            return false;
        }

        if (!is_array($snapshot)) {
            return false;
        }

        foreach ([
            'project_id',
            'relation_id',
            'supplier_id',
            'source_document_id',
            'revision'
        ] as $field) {
            $actual = filter_var(
                $row[$field] ?? null,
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
            'source_sha256',
            'source_reference',
            'verified_by',
            'verified_at'
        ] as $field) {
            if (!is_string($row[$field] ?? null) ||
                !is_string($snapshot[$field] ?? null) ||
                trim($row[$field]) === '' ||
                !hash_equals(
                    $row[$field],
                    $snapshot[$field]
                )) {
                return false;
            }
        }

        return true;
    }
}
