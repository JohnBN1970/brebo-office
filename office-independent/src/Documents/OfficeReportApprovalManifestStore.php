<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeReportPhotoManifest.php';

final class OfficeReportApprovalManifestStore
{
    public function __construct(
        private readonly PDO $db
    ) {}

    private function requireTransaction(): void
    {
        if (!$this->db->inTransaction()) {
            throw new RuntimeException(
                'manifest_transaction_required'
            );
        }
    }

    public function save(
        string $type,
        string $id,
        string $report,
        int $revision,
        array $manifest
    ): void {
        $this->requireTransaction();

        $query=$this->db->prepare(
            'INSERT INTO office_report_approval_manifests
             (context_type,context_id,report_id,revision,
              manifest_json,manifest_hash)
             VALUES (?,?,?,?,?,?)'
        );

        $query->execute([
            $type,$id,$report,$revision,
            json_encode($manifest,JSON_THROW_ON_ERROR),
            OfficeReportPhotoManifest::hash($manifest)
        ]);
    }

    public function read(
        string $type,
        string $id,
        string $report,
        int $revision
    ): array {
        $this->requireTransaction();

        $query=$this->db->prepare(
            'SELECT manifest_json,manifest_hash
             FROM office_report_approval_manifests
             WHERE context_type=? AND context_id=?
               AND report_id=? AND revision=?
             FOR UPDATE'
        );

        $query->execute([$type,$id,$report,$revision]);

        $row=$query->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            throw new RuntimeException(
                'approval_manifest_missing'
            );
        }

        $manifest=json_decode(
            $row['manifest_json'],
            true,512,JSON_THROW_ON_ERROR
        );

        if (!is_array($manifest)
            || !hash_equals(
                $row['manifest_hash'],
                OfficeReportPhotoManifest::hash($manifest)
            )) {
            throw new RuntimeException(
                'approval_manifest_integrity_failed'
            );
        }

        return $manifest;
    }
}
