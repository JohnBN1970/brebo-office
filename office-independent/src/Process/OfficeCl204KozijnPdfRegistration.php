<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__
    . '/OfficeProcessFormRepository.php';

require_once __DIR__
    . '/OfficeCl204KozijnPdfService.php';

use PDO;
use DomainException;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficeDocumentAccessGate;

final class OfficeCl204KozijnPdfRegistration
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficeCl204KozijnPdfService $pdf,
        private readonly OfficePrivateFileStorage $storage,
        private readonly OfficeDocumentRegistry $registry,
        private readonly OfficeDocumentAccessGate $access
    ) {}

    public static function sourceId(
        int $opnameId,
        int $revision
    ): string {
        if ($opnameId<1 || $revision<1) {
            throw new \InvalidArgumentException(
                'Invalid opname identity'
            );
        }

        return sprintf(
            'cl204-kozijn-pdf:%d:r%d',
            $opnameId,$revision
        );
    }

    private function resolveProject(
        string $actor,
        int $buildingId
    ): int {
        $q = $this->db->prepare(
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

        $q->execute([$buildingId,$actor]);

        $projects = $q->fetchAll(PDO::FETCH_COLUMN);

        if (count($projects)!==1) {
            throw new DomainException(
                'Project context not unambiguous'
            );
        }

        return (int)$projects[0];
    }


    private function findExistingRegistration(
        string $actor,
        string $sourceId,
        int $buildingId,
        int $projectId
    ): ?int {
        $q = $this->db->prepare(
            "SELECT DISTINCT s.document_id
               FROM office_document_sources s
              WHERE s.source_system=?
                AND s.source_external_id=?"
        );

        $q->execute([
            'office_cl204_kozijn_pdf',
            $sourceId
        ]);

        $ids = $q->fetchAll(PDO::FETCH_COLUMN);

        if ($ids===[]) {
            return null;
        }

        if (count($ids)!==1) {
            throw new DomainException(
                'Duplicate PDF registrations require review'
            );
        }

        $documentId = (int)$ids[0];

        $q = $this->db->prepare(
            "SELECT context_type,context_id
               FROM office_document_contexts
              WHERE document_id=?"
        );

        $q->execute([$documentId]);

        $contexts = $q->fetchAll(PDO::FETCH_ASSOC);

        $buildingFound = false;
        $projectFound = false;

        foreach ($contexts as $context) {
            if ($context['context_type']==='building'
                && (string)$context['context_id']
                    ===(string)$buildingId) {
                $buildingFound = true;
            }

            if ($context['context_type']==='project'
                && (string)$context['context_id']
                    ===(string)$projectId) {
                $projectFound = true;
            }
        }

        if (!$buildingFound || !$projectFound) {
            throw new DomainException(
                'Existing PDF context mismatch'
            );
        }

        $this->access->requireAccess(
            $actor,$contexts,'read'
        );

        return $documentId;
    }

    public function register(
        string $actor,
        int $buildingId,
        int $opnameId,
        int $expectedRevision
    ): array {
        $sourceId = self::sourceId(
            $opnameId,$expectedRevision
        );

        if ($buildingId<1
            || $this->db->inTransaction()) {
            throw new DomainException(
                'Invalid registration context'
            );
        }

        $projectId = $this->resolveProject(
            $actor,$buildingId
        );

        $contexts = [
            [
                'context_type'=>'building',
                'context_id'=>(string)$buildingId
            ],
            [
                'context_type'=>'project',
                'context_id'=>(string)$projectId
            ]
        ];

        foreach (['read','upload','link'] as $action) {
            $this->access->requireAccess(
                $actor,$contexts,$action
            );
        }

        $export = $this->pdf->generate(
            $actor,
            $buildingId,
            $opnameId,
            $expectedRevision
        );

        $tmp = tempnam(
            sys_get_temp_dir(),
            'brebo-pdf-'
        );

        if ($tmp===false) {
            throw new \RuntimeException(
                'Temporary PDF unavailable'
            );
        }

        try {
            chmod($tmp,0600);

            if (file_put_contents(
                $tmp,$export['bytes'],LOCK_EX
            )!==strlen($export['bytes'])) {
                throw new \RuntimeException(
                    'PDF write failed'
                );
            }

            $this->db->beginTransaction();

            $repo = new OfficeProcessFormRepository(
                $this->db
            );

            $opname = $repo->lockBuildingOpname(
                $buildingId,$opnameId
            );

            if ($opname===null
                || (int)$opname['revision']
                    !==$expectedRevision) {
                throw new DomainException(
                    'Opname revision changed'
                );
            }

            if ($this->resolveProject(
                $actor,$buildingId
            )!==$projectId) {
                throw new DomainException(
                    'Project context changed'
                );
            }

            foreach (['read','upload','link'] as $action) {
                $this->access->requireAccess(
                    $actor,$contexts,$action
                );
            }

            foreach (
                $opname['data']['kozijn_fotobewijs'] ?? []
                as $photo
            ) {
                if ((int)($photo['project_id'] ?? 0)
                    !==$projectId) {
                    throw new DomainException(
                        'Photo project context mismatch'
                    );
                }
            }


            $existing = $this->findExistingRegistration(
                $actor,
                $sourceId,
                $buildingId,
                $projectId
            );

            if ($existing !== null) {
                $this->db->commit();

                return [
                    'document_id'=>$existing,
                    'project_id'=>$projectId,
                    'building_id'=>$buildingId,
                    'opname_id'=>$opnameId,
                    'revision'=>$expectedRevision,
                    'filename'=>$export['filename'],
                    'reused'=>true
                ];
            }

            $stored = $this->storage->put($tmp);

            $title = sprintf(
                'BREBO Kozijnopname %d - revisie %d',
                $opnameId,$expectedRevision
            );

            $documentId = $this->registry->register(
                $stored,
                $title,
                $export['filename'],
                'application/pdf',
                'office_cl204_kozijn_pdf',
                $sourceId
            );

            if ($documentId<1) {
                throw new \RuntimeException(
                    'PDF registration failed'
                );
            }

            $this->registry->attachContext(
                $documentId,
                'building',
                (string)$buildingId,
                'supporting'
            );

            $this->registry->attachContext(
                $documentId,
                'project',
                (string)$projectId,
                'supporting'
            );

            $this->db->commit();

            return [
                'document_id'=>$documentId,
                'project_id'=>$projectId,
                'building_id'=>$buildingId,
                'opname_id'=>$opnameId,
                'revision'=>$expectedRevision,
                'filename'=>$export['filename'],
                'sha256'=>$export['sha256']
            ];

        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;

        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }
}
