<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;
use Closure;
use RuntimeException;
use Throwable;
use InvalidArgumentException;

foreach ([
    'OfficeReportApprovalAuthorization',
    'OfficeReportApprovalManifestStore',
    'OfficeReportPhotoManifest',
    'OfficeReportNumberRegistry',
    'OfficeReportIssuanceStore',
    'OfficePrivateFileStorage',
    'OfficeDocumentRegistry',
    'OfficePdfWriter',
    'OfficeReportPdfRenderer'
] as $class) {
    require_once __DIR__.'/'.$class.'.php';
}

final class OfficeReportIssuanceService
{
    public function __construct(
        private readonly PDO $db,
        private readonly OfficeReportApprovalAuthorization $authorization,
        private readonly OfficePrivateFileStorage $storage,
        private readonly Closure $resolveAdministration,
        private readonly Closure $resolvePhoto
    ) {}

    /** Building issuance reuses the central sequence and receipt. The approved
     * PDF is never rendered again, renumbered internally or re-registered. */
    public function issueBuilding(string $actor,int $building,string $report,int $revision,string $expectedSnapshotHash):array
    {
        require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceReportApprovalSource.php';
        require_once __DIR__.'/OfficeReportBuildingIssuanceSchema.php';
        foreach(['OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
            'OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED','OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')throw new RuntimeException('report_issuance_disabled');
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||!OfficeReportBuildingApprovalSchema::ready($this->db)
            ||!OfficeReportBuildingIssuanceSchema::ready($this->db))throw new RuntimeException('report_issuance_disabled');
        if(!preg_match('/^[1-9][0-9]*$/D',$actor)||(string)(int)$actor!==$actor||$building<1||$revision<1
            ||!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$report)||!preg_match('/^[a-f0-9]{64}$/D',$expectedSnapshotHash))
            throw new InvalidArgumentException('invalid_issuance_context');
        if($this->db->inTransaction())throw new RuntimeException('issuance_requires_own_transaction');
        $this->db->beginTransaction();
        try{
            $this->authorization->requireAccess($actor,'building',(string)$building,'issue');
            $source=(new \Brebo\Office\Maintenance\OfficeMaintenanceReportApprovalSource($this->db))
                ->read((int)$actor,$building,$report,$revision,true);
            if(!hash_equals($source['sha256'],$expectedSnapshotHash))throw new RuntimeException('approved_snapshot_changed');
            $q=$this->db->prepare("SELECT * FROM office_report_approvals WHERE context_type='building' AND context_id=? AND report_id=? AND revision=? FOR UPDATE");
            $q->execute([(string)$building,$report,$revision]);$approval=$q->fetch(PDO::FETCH_ASSOC);
            if(!$approval||$approval['status']!=='approved')throw new RuntimeException('report_not_approved');
            if(!hash_equals((string)$approval['snapshot_hash'],$source['sha256']))throw new RuntimeException('approved_snapshot_changed');
            OfficeReportApprovalAuthorization::requireIndependentReviewer((string)$approval['reviewed_by'],$source['author'],(string)$approval['submitted_by']);
            $archive=$source['archive'];
            $manifestHash=self::buildingManifestHash($source);
            $store=new OfficeReportIssuanceStore($this->db);
            $existing=$store->readBuilding($building,$report,$revision);
            if($existing!==null){
                self::requireBuildingReceipt($existing,$source);
                $this->authorization->requireAccess($actor,'building',(string)$building,'issue');
                $this->db->commit();return $existing;
            }
            // Same server-side administration as Report Studio; never from POST.
            $administration=($this->resolveAdministration)((string)$building);
            if(!is_string($administration)||!preg_match('/^[A-Z0-9_-]{1,40}$/D',$administration))
                throw new RuntimeException('report_administration_unavailable');
            $year=(int)(new \DateTimeImmutable('now',new \DateTimeZone('Europe/Amsterdam')))->format('Y');
            $number=(new OfficeReportNumberRegistry($this->db))->reserveBuilding($administration,$building,$report,$revision,$actor,$year);
            $store->insertBuilding($building,$report,$revision,$administration,$number,$archive['document_id'],$source['sha256'],$manifestHash,$archive['sha256'],$actor);
            $receipt=$store->readBuilding($building,$report,$revision);
            if($receipt===null)throw new RuntimeException('issuance_receipt_missing');
            self::requireBuildingReceipt($receipt,$source);
            $this->authorization->requireAccess($actor,'building',(string)$building,'issue');
            $this->db->commit();return $receipt;
        }catch(Throwable $error){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $error;
        }
    }

    /** Archive identity is the building-specific manifest; captured photos and
     * exact PDF digest are already covered by the immutable snapshot digest. */
    public static function buildingManifestHash(array $source):string
    {
        $a=$source['archive'];
        return hash('sha256',json_encode(['maintenance-pdf-archive-v1',$source['sha256'],$a['document_id'],$a['sha256'],$a['byte_size']],JSON_THROW_ON_ERROR));
    }

    public static function requireBuildingReceipt(array $receipt,array $source):void
    {
        if(($receipt['project_id']??null)!==''||(int)($receipt['building_id']??0)!==$source['building_id']
            ||($receipt['report_id']??null)!==$source['report_id']||(int)($receipt['revision']??0)!==$source['revision']
            ||(int)($receipt['document_id']??0)!==$source['archive']['document_id']
            ||!hash_equals((string)($receipt['pdf_hash']??''),$source['archive']['sha256'])
            ||!hash_equals((string)($receipt['snapshot_hash']??''),$source['sha256'])
            ||!hash_equals((string)($receipt['manifest_hash']??''),self::buildingManifestHash($source))
            ||!preg_match('/^R[0-9]{4}-[0-9]{6,}$/D',(string)($receipt['report_number']??'')))
            throw new RuntimeException('approved_snapshot_changed');
    }

    public function issue(
        string $actor,
        string $project,
        string $report,
        int $revision
    ): array {
        if (getenv('OFFICE_TEST_REPORT_ISSUANCE_ENABLED')!=='enabled'
            || getenv('OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED')!=='enabled'
            || getenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED')!=='enabled'
            || getenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED')!=='enabled'
            || getenv('OFFICE_TEST_REPORT_MANIFEST_ENABLED')!=='enabled') {
            throw new RuntimeException('report_issuance_disabled');
        }

        if (!preg_match('/^[1-9][0-9]{0,30}$/D',$actor)
            || !preg_match('/^[1-9][0-9]{0,30}$/D',$project)
            || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D',$report)
            || $revision<1) {
            throw new InvalidArgumentException(
                'invalid_issuance_context'
            );
        }

        if ($this->db->inTransaction()) {
            throw new RuntimeException(
                'issuance_requires_own_transaction'
            );
        }

        $this->db->beginTransaction();

        try {
            $this->authorization->requireAccess(
                $actor,'project',$project,'issue'
            );

            $q=$this->db->prepare(
                "SELECT revision,draft_json
                 FROM office_report_draft_revisions
                 WHERE context_type='project'
                 AND context_id=? AND report_id=?
                 ORDER BY revision DESC LIMIT 1
                 FOR UPDATE"
            );

            $q->execute([$project,$report]);

            $snapshot=$q->fetch(PDO::FETCH_ASSOC);

            if (!$snapshot
                || (int)$snapshot['revision']!==$revision) {
                throw new RuntimeException(
                    'report_revision_changed'
                );
            }

            $store=new OfficeReportIssuanceStore(
                $this->db
            );

            $existing=$store->read(
                $project,$report,$revision
            );

            if ($existing!==null) {
                $key='originals/'
                    .substr($existing['pdf_hash'],0,2)
                    .'/'.$existing['pdf_hash'];

                $this->storage->authorizedPath($key);

                $this->db->commit();

                return $existing;
            }

            $q=$this->db->prepare(
                "SELECT * FROM office_report_approvals
                 WHERE context_type='project'
                 AND context_id=? AND report_id=?
                 AND revision=? FOR UPDATE"
            );

            $q->execute([$project,$report,$revision]);

            $approval=$q->fetch(PDO::FETCH_ASSOC);

            if (!$approval
                || $approval['status']!=='approved') {
                throw new RuntimeException(
                    'report_not_approved'
                );
            }

            $snapshotHash=hash(
                'sha256',$snapshot['draft_json']
            );

            if (!hash_equals(
                $approval['snapshot_hash'],$snapshotHash
            )) {
                throw new RuntimeException(
                    'approved_snapshot_changed'
                );
            }

            $draft=json_decode(
                $snapshot['draft_json'],
                true,512,JSON_THROW_ON_ERROR
            );

            $manifest=(new OfficeReportApprovalManifestStore(
                $this->db
            ))->read(
                'project',$project,$report,$revision
            );

            $photos=[];

            $resolve=function(string $documentId) use (
                &$photos,$actor,$project
            ): array {
                if (!isset($photos[$documentId])) {
                    $photo=($this->resolvePhoto)(
                        $actor,'project',$project,$documentId
                    );

                    if (!is_array($photo)
                        || !is_string($photo['bytes']??null)) {
                        throw new RuntimeException(
                            'invalid_photo_resolution'
                        );
                    }

                    $photos[$documentId]=$photo;
                }

                return $photos[$documentId];
            };

            OfficeReportPhotoManifest::verify(
                $manifest,
                $draft,
                static fn(string $id):string =>
                    $resolve($id)['bytes']
            );

            $manifestHash=OfficeReportPhotoManifest::hash(
                $manifest
            );

            $administration=($this->resolveAdministration)(
                $project
            );

            if (!is_string($administration)
                || !preg_match(
                    '/^[A-Z0-9_-]{1,40}$/D',
                    $administration
                )) {
                throw new RuntimeException(
                    'report_administration_unavailable'
                );
            }

            $year=(int)(new \DateTimeImmutable(
                'now',new \DateTimeZone('Europe/Amsterdam')
            ))->format('Y');

            $number=(new OfficeReportNumberRegistry(
                $this->db
            ))->reserve(
                $administration,$project,$report,
                $revision,$actor,$year
            );

            $pdf=OfficeReportPdfRenderer::render(
                $draft,$revision,$resolve,$number
            );

            if (!str_starts_with($pdf,'%PDF-')) {
                throw new RuntimeException(
                    'invalid_final_pdf'
                );
            }

            $pdfHash=hash('sha256',$pdf);

            $tmp=tempnam(
                sys_get_temp_dir(),'office-report-'
            );

            if ($tmp===false) {
                throw new RuntimeException(
                    'report_tempfile_failed'
                );
            }

            try {
                chmod($tmp,0600);

                if (file_put_contents($tmp,$pdf)!==strlen($pdf)) {
                    throw new RuntimeException(
                        'report_write_failed'
                    );
                }

                $stored=$this->storage->put($tmp);

            } finally {
                @unlink($tmp);
            }

            if (!hash_equals($pdfHash,$stored['sha256'])) {
                throw new RuntimeException(
                    'final_pdf_integrity_failed'
                );
            }

            $registry=new OfficeDocumentRegistry(
                $this->db
            );

            $document=$registry->register(
                $stored,
                'Rapportage '.$number,
                $number.'.pdf',
                'application/pdf',
                'office_report_studio',
                $project.':'.$report.':'.$revision
            );

            $registry->attachContext(
                $document,'project',$project,'origin'
            );

            $store->insert(
                $project,$report,$revision,
                $administration,$number,$document,
                $snapshotHash,$manifestHash,$pdfHash,$actor
            );

            $result=$store->read(
                $project,$report,$revision
            );

            if ($result===null) {
                throw new RuntimeException(
                    'issuance_receipt_missing'
                );
            }

            $this->db->commit();

            return $result;

        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
