<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

require_once __DIR__.'/OfficeReportApprovalManifestStore.php';

final class OfficeReportApprovalStore
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly ?\Closure $resolvePhotoBytes=null
    ) {}

    private function requireTransaction():void
    {
        if (!$this->pdo->inTransaction()) {
            throw new \RuntimeException('transaction_required');
        }
    }

    private function snapshot(
        string $type,
        string $id,
        string $report,
        int $revision,
        string $actor
    ):string {
        $this->requireTransaction();
        if($type==='building'){
            require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceReportApprovalSource.php';
            return (new \Brebo\Office\Maintenance\OfficeMaintenanceReportApprovalSource($this->pdo))
                ->read((int)$actor,(int)$id,$report,$revision,true)['snapshot'];
        }

        $query=$this->pdo->prepare(
            'SELECT revision,draft_json
             FROM office_report_draft_revisions
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
             ORDER BY revision DESC
             LIMIT 1 FOR UPDATE'
        );

        $query->execute([$type,$id,$report]);

        $row=$query->fetch(\PDO::FETCH_ASSOC);

        if (!$row || (int)$row['revision']!==$revision) {
            throw new \RuntimeException('report_revision_changed');
        }

        return $row['draft_json'];
    }

    private function assertExpectedSnapshot(string $type,string $snapshot,?string $expected):void
    {
        if($type==='building'&&($expected===null||!hash_equals(hash('sha256',$snapshot),$expected)))
            throw new \RuntimeException('report_revision_changed');
    }

    private function manifestWithoutPhotos(
        string $snapshot
    ): void {
        $draft=json_decode(
            $snapshot,true,512,JSON_THROW_ON_ERROR
        );

        OfficeReportPhotoManifest::capture(
            $draft,
            static function(string $documentId): string {
                throw new \RuntimeException(
                    'approval_photo_manifest_disabled'
                );
            }
        );
    }

    private function manifest(
        string $snapshot,
        string $actor,
        string $type,
        string $id
    ): array {
        $draft=json_decode(
            $snapshot,true,512,JSON_THROW_ON_ERROR
        );

        return OfficeReportPhotoManifest::capture(
            $draft,
            function(string $documentId)
                use ($actor,$type,$id): string {
                if ($this->resolvePhotoBytes===null) {
                    throw new \RuntimeException(
                        'approval_photo_resolver_required'
                    );
                }

                return ($this->resolvePhotoBytes)(
                    $actor,$type,$id,$documentId
                );
            }
        );
    }

    public function submit(
        string $type,
        string $id,
        string $report,
        int $revision,
        string $actor,
        ?string $expectedSnapshotHash=null
    ):array {
        $snapshot=$this->snapshot(
            $type,$id,$report,$revision,$actor
        );

        $this->assertExpectedSnapshot($type,$snapshot,$expectedSnapshotHash);
        $approval=OfficeReportApproval::submit(
            $actor,$revision,$snapshot
        );

        $query=$this->pdo->prepare(
            'INSERT INTO office_report_approvals
             (
                context_type,context_id,report_id,
                revision,status,snapshot_hash,
                submitted_by,submitted_at
             )
             VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(6))'
        );

        try{
            $query->execute([
                $type,$id,$report,$revision,$approval['status'],$approval['snapshot_hash'],$actor
            ]);
        }catch(\PDOException $e){
            if($type==='building'&&(string)$e->getCode()==='23000')throw new \RuntimeException('approval_conflict',0,$e);
            throw $e;
        }

        // Building snapshots already contain verified, immutable PDF bytes by
        // digest and captured photo bytes. The snapshot hash binds both.
        if($type==='building')return $approval;

        if (getenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED')==='enabled') {
            $manifest=$this->manifest(
                $snapshot,$actor,$type,$id
            );

            (new OfficeReportApprovalManifestStore(
                $this->pdo
            ))->save(
                $type,$id,$report,$revision,$manifest
            );
        } else {
            // Photo reports must not bypass integrity protection.
            $this->manifestWithoutPhotos($snapshot);
        }

        return $approval;
    }

    public function review(
        string $type,
        string $id,
        string $report,
        int $revision,
        string $reviewer,
        bool $approved,
        string $comment='',
        ?string $expectedSnapshotHash=null
    ):array {
        $snapshot=$this->snapshot(
            $type,$id,$report,$revision,$reviewer
        );
        $this->assertExpectedSnapshot($type,$snapshot,$expectedSnapshotHash);

        $query=$this->pdo->prepare(
            'SELECT *
             FROM office_report_approvals
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?
             FOR UPDATE'
        );

        $query->execute([$type,$id,$report,$revision]);

        $row=$query->fetch(\PDO::FETCH_ASSOC);

        if (!$row) {
            throw new \RuntimeException('approval_not_found');
        }

        $row['revision']=(int)$row['revision'];

        require_once __DIR__.'/OfficeReportApprovalAuthorization.php';

        if($type==='building'){
            // snapshot() has already verified the recorded author against the
            // immutable report row, current dossier and archived PDF.
            $data=json_decode($snapshot,true,64,JSON_THROW_ON_ERROR);
            OfficeReportApprovalAuthorization::requireIndependentReviewer($reviewer,$data['generated_by'],(string)$row['submitted_by']);
        }else{
        $authors=$this->pdo->prepare(
            'SELECT DISTINCT actor_id
             FROM office_report_draft_revisions
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision<=?'
        );

        $authors->execute([$type,$id,$report,$revision]);

        foreach ($authors->fetchAll(\PDO::FETCH_COLUMN) as $author) {
            OfficeReportApprovalAuthorization::requireIndependentReviewer(
                $reviewer,
                (string)$author,
                (string)$row['submitted_by']
            );
        }

        }

        if ($approved && $type!=='building') {
            if (getenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED')==='enabled') {
                $saved=(new OfficeReportApprovalManifestStore(
                    $this->pdo
                ))->read(
                    $type,$id,$report,$revision
                );

                $current=$this->manifest(
                    $snapshot,$reviewer,$type,$id
                );

                if (!hash_equals(
                    OfficeReportPhotoManifest::hash($saved),
                    OfficeReportPhotoManifest::hash($current)
                )) {
                    throw new \RuntimeException(
                        'approved_photo_manifest_changed'
                    );
                }
            } else {
                $this->manifestWithoutPhotos($snapshot);
            }
        }

        $result=OfficeReportApproval::review(
            $row,$reviewer,$revision,$snapshot,
            $approved,$comment
        );

        $update=$this->pdo->prepare(
            'UPDATE office_report_approvals
             SET status=?,
                 reviewed_by=?,
                 reviewed_at=UTC_TIMESTAMP(6),
                 review_comment=?
             WHERE context_type=?
               AND context_id=?
               AND report_id=?
               AND revision=?
               AND status=\'submitted\''
        );

        $update->execute([
            $result['status'],
            $reviewer,$comment,
            $type,$id,$report,$revision
        ]);

        if ($update->rowCount()!==1) {
            throw new \RuntimeException('approval_conflict');
        }

        return $result;
    }
}
