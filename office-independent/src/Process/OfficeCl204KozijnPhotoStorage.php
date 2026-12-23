<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

use PDO;
use InvalidArgumentException;
use RuntimeException;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficeDocumentAccessGate;

final class OfficeCl204KozijnPhotoStorage
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficePrivateFileStorage $storage,
        private readonly OfficeDocumentRegistry $registry,
        private readonly OfficeDocumentAccessGate $access
    ) {}

    public static function sourceId(
        int $opnameId,
        string $position,
        string $category
    ): string {
        OfficeCl204KozijnPhotoEvidence::title(
            $opnameId,
            $position,
            $category
        );

        return sprintf(
            'cl204:%d:%s:%s',
            $opnameId,
            hash('sha256', trim($position)),
            $category
        );
    }

    /**
     * Internal application service.
     * The caller must resolve the opname and position
     * from the authorized current server-side revision.
     */
    public function store(
        string $actor,
        int $buildingId,
        int $opnameId,
        string $position,
        string $category,
        array $upload
    ): int {
        if ($buildingId < 1 || $opnameId < 1) {
            throw new InvalidArgumentException(
                'invalid_opname_context'
            );
        }

        $contexts = [[
            'context_type' => 'building',
            'context_id' => (string)$buildingId
        ]];

        $this->access->requireAccess(
            $actor,
            $contexts,
            'upload'
        );

        $this->access->requireAccess(
            $actor,
            $contexts,
            'link'
        );

        $title = OfficeCl204KozijnPhotoEvidence::title(
            $opnameId,
            $position,
            $category
        );

        $tmp = $upload['tmp_name'] ?? '';

        if (
            ($upload['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($tmp)
            || !is_uploaded_file($tmp)
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_upload'
            );
        }

        $size = filesize($tmp);

        if (
            $size === false
            || $size < 1
            || $size > 25 * 1024 * 1024
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_size'
            );
        }

        $mime = (new \finfo(
            FILEINFO_MIME_TYPE
        ))->file($tmp);

        if (!in_array(
            $mime,
            ['image/jpeg', 'image/png'],
            true
        )) {
            throw new InvalidArgumentException(
                'unsupported_photo_type'
            );
        }

        $image = @getimagesize($tmp);

        if (
            $image === false
            || ($image['mime'] ?? '') !== $mime
            || $image[0] < 1
            || $image[1] < 1
            || $image[0] > 20000
            || $image[1] > 20000
            || $image[0] * $image[1] > 100000000
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_dimensions'
            );
        }

        $extension = $mime === 'image/png'
            ? 'png' : 'jpg';

        $filename = sprintf(
            'kozijnopname-%d-%s.%s',
            $opnameId,
            bin2hex(random_bytes(12)),
            $extension
        );

        $sourceId = self::sourceId(
            $opnameId,
            $position,
            $category
        );

        if ($this->db->inTransaction()) {
            throw new RuntimeException(
                'unexpected_active_transaction'
            );
        }

        $stored = $this->storage->put($tmp);

        $this->db->beginTransaction();

        try {
            $documentId = $this->registry->register(
                $stored,
                $title,
                $filename,
                $mime,
                'office_cl204_kozijn_photo',
                $sourceId
            );

            $this->registry->attachContext(
                $documentId,
                'building',
                (string)$buildingId,
                'supporting'
            );

            $this->db->commit();

            return $documentId;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }

    private function storeWithinTransaction(
        string $actor,
        int $buildingId,
        int $opnameId,
        string $position,
        string $category,
        array $upload
    ): int {
        if ($buildingId < 1 || $opnameId < 1) {
            throw new InvalidArgumentException(
                'invalid_opname_context'
            );
        }

        $contexts = [[
            'context_type' => 'building',
            'context_id' => (string)$buildingId
        ]];

        $this->access->requireAccess(
            $actor,
            $contexts,
            'upload'
        );

        $this->access->requireAccess(
            $actor,
            $contexts,
            'link'
        );

        $title = OfficeCl204KozijnPhotoEvidence::title(
            $opnameId,
            $position,
            $category
        );

        $tmp = $upload['tmp_name'] ?? '';

        if (
            ($upload['error'] ?? null) !== UPLOAD_ERR_OK
            || !is_string($tmp)
            || !is_uploaded_file($tmp)
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_upload'
            );
        }

        $size = filesize($tmp);

        if (
            $size === false
            || $size < 1
            || $size > 25 * 1024 * 1024
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_size'
            );
        }

        $mime = (new \finfo(
            FILEINFO_MIME_TYPE
        ))->file($tmp);

        if (!in_array(
            $mime,
            ['image/jpeg', 'image/png'],
            true
        )) {
            throw new InvalidArgumentException(
                'unsupported_photo_type'
            );
        }

        $image = @getimagesize($tmp);

        if (
            $image === false
            || ($image['mime'] ?? '') !== $mime
            || $image[0] < 1
            || $image[1] < 1
            || $image[0] > 20000
            || $image[1] > 20000
            || $image[0] * $image[1] > 100000000
        ) {
            throw new InvalidArgumentException(
                'invalid_photo_dimensions'
            );
        }

        $extension = $mime === 'image/png'
            ? 'png' : 'jpg';

        $filename = sprintf(
            'kozijnopname-%d-%s.%s',
            $opnameId,
            bin2hex(random_bytes(12)),
            $extension
        );

        $sourceId = self::sourceId(
            $opnameId,
            $position,
            $category
        );

        if (!$this->db->inTransaction()) {
            throw new RuntimeException(
                'active_transaction_required'
            );
        }

        $stored = $this->storage->put($tmp);



        try {
            $documentId = $this->registry->register(
                $stored,
                $title,
                $filename,
                $mime,
                'office_cl204_kozijn_photo',
                $sourceId
            );

            $this->registry->attachContext(
                $documentId,
                'building',
                (string)$buildingId,
                'supporting'
            );



            return $documentId;
        } catch (\Throwable $error) {


            throw $error;
        }
    }

    /**
     * Store photo evidence against an exact saved concept revision.
     */

    private function resolvePhotoProject(
        string $actor,
        int $buildingId
    ): int {
        $stmt = $this->db->prepare(
            "SELECT DISTINCT pb.project_id
               FROM office_project_buildings pb
               JOIN office_project_memberships m
                 ON m.project_id=pb.project_id
               JOIN office_operator_accounts a
                 ON a.id=m.operator_id AND a.active=1
               JOIN office_buildings b
                 ON b.id=pb.building_id AND b.active=1
              WHERE pb.building_id=?
                AND m.operator_id=?
                AND m.permission='manage'"
        );

        $stmt->execute([$buildingId, $actor]);

        $projects = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($projects) !== 1) {
            throw new RuntimeException(
                'Eenduidige projectselectie vereist'
            );
        }

        return (int)$projects[0];
    }

    public function storeForRevision(
        string $actor,
        int $buildingId,
        int $opnameId,
        int $expectedRevision,
        string $position,
        string $category,
        array $upload
    ): int {
        if ($this->db->inTransaction()) {
            throw new RuntimeException(
                'unexpected_active_transaction'
            );
        }

        if ($buildingId < 1 || $opnameId < 1
            || $expectedRevision < 1) {
            throw new InvalidArgumentException(
                'invalid_opname_context'
            );
        }

        $contexts = [[
            'context_type' => 'building',
            'context_id' => (string)$buildingId
        ]];

        $this->access->requireAccess(
            $actor, $contexts, 'upload'
        );

        $this->access->requireAccess(
            $actor, $contexts, 'link'
        );

        require_once __DIR__
            . '/OfficeProcessFormRepository.php';

        require_once __DIR__
            . '/OfficeCl204KozijnPhotoTarget.php';

        $this->db->beginTransaction();

        try {
            $repository = new OfficeProcessFormRepository(
                $this->db
            );

            $opname = $repository->lockBuildingOpname(
                $buildingId,
                $opnameId
            );

            $target = OfficeCl204KozijnPhotoTarget::resolve(
                $opname,
                $expectedRevision,
                $position,
                $category
            );


            $projectId = $this->resolvePhotoProject(
                $actor,
                $buildingId
            );

            $projectContexts = [[
                'context_type' => 'project',
                'context_id' => (string)$projectId
            ]];

            $this->access->requireAccess(
                $actor, $projectContexts, 'upload'
            );

            $this->access->requireAccess(
                $actor, $projectContexts, 'link'
            );

            $documentId = $this->storeWithinTransaction(
                $actor,
                $buildingId,
                $target['opname_id'],
                $target['positie'],
                $target['category'],
                $upload
            );

            if ($documentId < 1) {
                throw new RuntimeException(
                    'invalid_document_registration'
                );
            }

            $this->registry->attachContext(
                $documentId,
                'project',
                (string)$projectId,
                'supporting'
            );

            $data = $opname['data'];

            $photos = $data['kozijn_fotobewijs'] ?? [];

            if (!is_array($photos)) {
                throw new RuntimeException(
                    'Invalid existing photo evidence'
                );
            }

            $photos[] = [
                'document_id' => $documentId,
                'project_id' => $projectId,
                'building_id' => $buildingId,
                'opname_id' => $opnameId,
                'positie' => $target['positie'],
                'category' => $target['category'],
                'source_revision' => $expectedRevision,
                'registered_revision' => $expectedRevision + 1,
                'actor_operator_id' => $actor,
                'registered_at' => gmdate('c')
            ];

            $data['kozijn_fotobewijs'] = $photos;
            unset($data['kozijn_ondertekenbewijs']);

            // Existing signature must not silently cover
            // newly registered evidence.
            if (isset($data['kozijnopname']['ondertekening'])) {
                $data['kozijnopname']['ondertekening'] = [
                    'naam_ondertekenaar' => '',
                    'datum_ondertekening' => '',
                    'akkoord_opname' => 'Nee',
                    'handtekening' => '[]'
                ];
            }

            $repository->reviseBuildingOpnameWithinTransaction(
                $buildingId,
                $opnameId,
                $expectedRevision,
                $actor,
                $data,
                'Fotobewijs toegevoegd: document '
                    . $documentId
            );


            $this->db->commit();

            return $documentId;

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }

}
