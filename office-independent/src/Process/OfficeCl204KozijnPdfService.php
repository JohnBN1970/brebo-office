<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__
    . '/OfficeProcessFormRepository.php';

require_once __DIR__
    . '/OfficeCl204KozijnPdf.php';

require_once __DIR__
    . '/OfficeCl204KozijnPdfImage.php';

require_once __DIR__
    . '/OfficeCl204KozijnPhotoRead.php';

use PDO;
use DomainException;
use Brebo\Office\Documents\OfficeDocumentAccessGate;

final class OfficeCl204KozijnPdfService
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficeCl204KozijnPhotoRead $photos,
        private readonly OfficeDocumentAccessGate $access
    ) {}

    public function generate(
        string $actor,
        int $buildingId,
        int $opnameId,
        int $expectedRevision
    ): array {
        if ($buildingId<1
            || $opnameId<1
            || $expectedRevision<1) {
            throw new \InvalidArgumentException(
                'Invalid opname identity'
            );
        }

        $this->access->requireAccess(
            $actor,
            [[
                'context_type'=>'building',
                'context_id'=>(string)$buildingId
            ]],
            'read'
        );

        $repo = new OfficeProcessFormRepository(
            $this->db
        );

        $opname = $repo->loadBuildingOpname(
            $buildingId,$opnameId
        );

        if ($opname===null
            || (int)$opname['revision']
                !==$expectedRevision
            || !isset(
                $opname['data']['kozijnopname']
            )) {
            throw new DomainException(
                'Opname unavailable or revision changed'
            );
        }

        $data = $opname['data'];

        $evidence = $data['kozijn_fotobewijs'] ?? [];

        if (count($evidence)>100) {
            throw new DomainException(
                'PDF photo limit exceeded'
            );
        }

        $contexts = [];

        foreach ($evidence as $photo) {
            $projectId = (int)(
                $photo['project_id'] ?? 0
            );

            if ($projectId<1) {
                throw new DomainException(
                    'Invalid project context'
                );
            }

            $contexts[$projectId] = [
                'context_type'=>'project',
                'context_id'=>(string)$projectId
            ];
        }

        if ($contexts!==[]) {
            $this->access->requireAccess(
                $actor,
                array_values($contexts),
                'read'
            );
        }

        $resolver = function(
            int $documentId
        ) use (
            $actor,$buildingId,$opnameId
        ): string {

            $photo = $this->photos->resolve(
                $actor,
                $buildingId,
                $opnameId,
                $documentId
            );

            $bytes = file_get_contents(
                $photo['path']
            );

            if (!is_string($bytes)
                || strlen($bytes)!==$photo['size']) {
                throw new DomainException(
                    'Photo unavailable'
                );
            }

            return OfficeCl204KozijnPdfImage::prepare(
                $bytes
            );
        };

        $pdf = (new OfficeCl204KozijnPdf())->render(
            $opnameId,
            $expectedRevision,
            $data,
            $resolver
        );

        // Do not return an export if the source
        // revision changed during generation.
        $current = $repo->loadBuildingOpname(
            $buildingId,$opnameId
        );

        if ($current===null
            || (int)$current['revision']
                !==$expectedRevision) {
            throw new DomainException(
                'Opname revision changed'
            );
        }

        return [
            'bytes'=>$pdf,
            'filename'=>sprintf(
                'BREBO-Kozijnopname-%d-R%d.pdf',
                $opnameId,
                $expectedRevision
            ),
            'mime_type'=>'application/pdf',
            'building_id'=>$buildingId,
            'opname_id'=>$opnameId,
            'revision'=>$expectedRevision,
            'sha256'=>hash('sha256',$pdf)
        ];
    }
}
