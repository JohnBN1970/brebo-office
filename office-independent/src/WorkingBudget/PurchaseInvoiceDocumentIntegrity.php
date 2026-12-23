<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

final class PurchaseInvoiceDocumentIntegrity
{
    public static function verify(
        int $projectId,
        array $document,
        array $contexts,
        string $actualHash,
        int $actualSize
    ): array {
        if ($projectId < 1) {
            throw new \InvalidArgumentException(
                'Invalid project.'
            );
        }

        $id = filter_var(
            $document['id'] ?? null,
            FILTER_VALIDATE_INT
        );

        $size = filter_var(
            $document['byte_size'] ?? null,
            FILTER_VALIDATE_INT
        );

        $hash = $document['sha256'] ?? '';

        if ($id === false || $id < 1 ||
            ($document['lifecycle_status'] ?? null)
                !== 'active' ||
            ($document['storage_provider'] ?? null)
                !== 'office_private' ||
            $size === false ||
            $size < 1 ||
            $size > 20000000 ||
            !is_string($hash) ||
            !preg_match('/^[a-f0-9]{64}$/D', $hash)) {
            throw new \DomainException(
                'Document unavailable.'
            );
        }

        if ($contexts === []) {
            throw new \DomainException(
                'Document context missing.'
            );
        }

        foreach ($contexts as $context) {
            if (($context['context_type'] ?? null)
                !== 'project' ||
                (string)($context['context_id'] ?? '')
                !== (string)$projectId) {
                throw new \DomainException(
                    'Document project mismatch.'
                );
            }
        }

        if ($actualSize !== $size ||
            !hash_equals($hash, $actualHash)) {
            throw new \DomainException(
                'Document integrity mismatch.'
            );
        }

        return [
            'document_id' => $id,
            'project_id' => $projectId,
            'sha256' => $hash,
            'byte_size' => $size,
            'integrity_verified' => true,

            // Integrity does not prove invoice allocation.
            'invoice_match_verified' => false,
        ];
    }
}
