<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

use PDO;
use DomainException;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentAccessGate;

final class OfficeCl204KozijnPhotoRead
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficePrivateFileStorage $storage,
        private readonly OfficeDocumentAccessGate $access
    ) {}

    public function resolve(
        string $actor,
        int $buildingId,
        int $opnameId,
        int $documentId
    ): array {
        require_once __DIR__
            . '/OfficeProcessFormRepository.php';

        $opname = (new OfficeProcessFormRepository(
            $this->db
        ))->loadBuildingOpname($buildingId, $opnameId);

        if ($opname === null) {
            throw new DomainException('Photo unavailable');
        }

        $evidence = null;

        foreach (
            $opname['data']['kozijn_fotobewijs'] ?? []
            as $photo
        ) {
            if ((int)($photo['document_id'] ?? 0)
                    === $documentId
                && (int)($photo['building_id'] ?? 0)
                    === $buildingId
                && (int)($photo['opname_id'] ?? 0)
                    === $opnameId) {
                $evidence = $photo;
                break;
            }
        }

        if ($evidence === null) {
            throw new DomainException('Photo unavailable');
        }

        $q = $this->db->prepare(
            "SELECT d.mime_type,
                    o.storage_key,
                    o.storage_provider,
                    o.byte_size
               FROM office_documents d
               JOIN office_document_originals o
                 ON o.id=d.original_id
              WHERE d.id=?
                AND d.lifecycle_status='active'"
        );

        $q->execute([$documentId]);

        $document = $q->fetch(PDO::FETCH_ASSOC);

        if (!$document
            || $document['storage_provider'] !== 'office_private'
            || !in_array(
                $document['mime_type'],
                ['image/jpeg','image/png'],
                true
            )
            || (int)$document['byte_size'] < 1
            || (int)$document['byte_size'] > 25*1024*1024) {
            throw new DomainException('Photo unavailable');
        }

        $q = $this->db->prepare(
            "SELECT context_type,context_id
               FROM office_document_contexts
              WHERE document_id=?"
        );

        $q->execute([$documentId]);

        $contexts = $q->fetchAll(PDO::FETCH_ASSOC);

        if ($contexts === []) {
            throw new DomainException('Photo unavailable');
        }

        $hasBuilding = false;
        $hasProject = false;

        foreach ($contexts as $context) {
            if ($context['context_type'] === 'building'
                && (string)$context['context_id']
                    === (string)$buildingId) {
                $hasBuilding = true;
            }

            if ($context['context_type'] === 'project'
                && (string)$context['context_id']
                    === (string)($evidence['project_id'] ?? '')) {
                $hasProject = true;
            }
        }

        if (!$hasBuilding || !$hasProject) {
            throw new DomainException('Photo unavailable');
        }

        $this->access->requireAccess(
            $actor,
            $contexts,
            'read'
        );

        $path = $this->storage->authorizedPath(
            $document['storage_key']
        );

        if (filesize($path) !== (int)$document['byte_size']) {
            throw new DomainException('Photo unavailable');
        }

        return [
            'path'=>$path,
            'mime_type'=>$document['mime_type'],
            'size'=>(int)$document['byte_size']
        ];
    }
}
