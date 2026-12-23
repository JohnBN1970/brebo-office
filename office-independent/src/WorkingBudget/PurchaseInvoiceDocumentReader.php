<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use Brebo\Office\Documents\OfficePrivateFileStorage;

require_once __DIR__.'/PurchaseInvoiceDocumentIntegrity.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';

final class PurchaseInvoiceDocumentReader
{
    public function __construct(
        private readonly PDO $db,
        private readonly Closure $authorizeDocument
    ) {}

    public function read(
        int $projectId,
        int $documentId
    ): array {
        if ($projectId < 1 || $documentId < 1) {
            throw new \InvalidArgumentException(
                'Invalid document context.'
            );
        }

        if (($this->authorizeDocument)(
            $projectId,
            $documentId
        ) !== true) {
            throw new \DomainException(
                'Document access denied.'
            );
        }

        $q = $this->db->prepare(
            "SELECT d.id,d.lifecycle_status,
                    o.storage_provider,o.storage_key,
                    o.sha256,o.byte_size
             FROM office_documents d
             JOIN office_document_originals o
               ON o.id=d.original_id
             WHERE d.id=?
               AND d.lifecycle_status='active'
               AND o.storage_provider='office_private'"
        );

        $q->execute([$documentId]);
        $document = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();

        if (!$document) {
            throw new \DomainException(
                'Document unavailable.'
            );
        }

        $q = $this->db->prepare(
            'SELECT context_type,context_id
             FROM office_document_contexts
             WHERE document_id=?'
        );

        $q->execute([$documentId]);
        $contexts = $q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();

        // Validate metadata and project scope before
        // accessing the original file.
        PurchaseInvoiceDocumentIntegrity::verify(
            $projectId,
            $document,
            $contexts,
            (string)$document['sha256'],
            (int)$document['byte_size']
        );

        $storage = new OfficePrivateFileStorage(
            (string)(
                getenv('OFFICE_DOCUMENT_STORAGE_ROOT')
                ?: ''
            )
        );

        $path = $storage->authorizedPath(
            (string)$document['storage_key']
        );

        clearstatcache(true, $path);

        $size = filesize($path);

        if ($size === false ||
            $size < 1 ||
            $size > 20000000) {
            throw new \DomainException(
                'Invalid original document size.'
            );
        }

        $hash = hash_file('sha256', $path);

        if ($hash === false) {
            throw new \DomainException(
                'Original document cannot be verified.'
            );
        }

        return PurchaseInvoiceDocumentIntegrity::verify(
            $projectId,
            $document,
            $contexts,
            $hash,
            $size
        );
    }
}
