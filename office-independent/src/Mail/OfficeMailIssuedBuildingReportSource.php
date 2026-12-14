<?php
declare(strict_types=1);

namespace Brebo\Office\Mail;

use PDO;
use RuntimeException;
use InvalidArgumentException;
use Brebo\Office\Documents\OfficeReportCentralAccess;
use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportIssuanceStore;
use Brebo\Office\Documents\OfficeReportIssuanceService;
use Brebo\Office\Documents\OfficeReportBuildingApprovalSchema;
use Brebo\Office\Maintenance\OfficeMaintenanceReportApprovalSource;

require_once __DIR__.'/OfficeMailBuildingReportEvidence.php';
require_once __DIR__.'/OfficeMailOutgoingPolicy.php';
require_once dirname(__DIR__).'/Documents/OfficeReportCentralAccess.php';
require_once dirname(__DIR__).'/Documents/OfficeReportIssuanceService.php';
require_once dirname(__DIR__).'/Maintenance/OfficeMaintenanceReportApprovalSource.php';

/** No uploaded PDF or arbitrary document ID may be used for a report send.
 * Resolves the canonical issued report and the original approved bytes. */
final class OfficeMailIssuedBuildingReportSource
{
    public function __construct(private readonly PDO $db){}

    public static function enabled():bool
    {
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||!OfficeMailOutgoingPolicy::enabled())return false;
        foreach(['OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED','OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_MAIL_ENABLED','OFFICE_TEST_BUILDING_REPORT_MAIL_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        return true;
    }

    public function available():bool
    {
        try{return self::enabled()&&OfficeReportBuildingApprovalSchema::ready($this->db)
            &&OfficeMailBuildingReportEvidence::ready($this->db);}
        catch(\Throwable $error){return false;}
    }

    public function requireAccess(string $actor,int $building):void
    {
        if(!(new OfficeReportCentralAccess($this->db))($actor,'report.issue','building',(string)$building))
            throw new RuntimeException('report_mail_access_denied');
    }

    public function verify(string $actor,int $building,string $report,int $revision,string $snapshotHash,string $pdfHash,bool $lock):array
    {
        if(!$this->available())throw new RuntimeException('report_mail_disabled');
        if($building<1||$revision<1||!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$report)
            ||!preg_match('/^[a-f0-9]{64}$/D',$snapshotHash)||!preg_match('/^[a-f0-9]{64}$/D',$pdfHash))
            throw new InvalidArgumentException('invalid_report_mail_identity');
        if($lock&&!$this->db->inTransaction())throw new RuntimeException('report_mail_transaction_required');
        $this->requireAccess($actor,$building);
        $source=(new OfficeMaintenanceReportApprovalSource($this->db))->read((int)$actor,$building,$report,$revision,$lock,true);
        if($source['current_revision']!==$revision||!hash_equals($source['sha256'],$snapshotHash)
            ||!hash_equals($source['archive']['sha256'],$pdfHash))
            throw new RuntimeException('report_revision_changed');
        $q=$this->db->prepare("SELECT * FROM office_report_approvals WHERE context_type='building' AND context_id=? AND report_id=? AND revision=?".($lock?' FOR UPDATE':''));
        $q->execute([(string)$building,$report,$revision]);$approval=$q->fetch(PDO::FETCH_ASSOC);
        if(!$approval||$approval['status']!=='approved'||!hash_equals((string)$approval['snapshot_hash'],$snapshotHash))
            throw new RuntimeException('report_not_approved');
        OfficeReportApprovalAuthorization::requireIndependentReviewer((string)$approval['reviewed_by'],$source['author'],(string)$approval['submitted_by']);
        $receipt=(new OfficeReportIssuanceStore($this->db))->readBuilding($building,$report,$revision,$lock);
        if($receipt===null)throw new RuntimeException('report_not_issued');
        OfficeReportIssuanceService::requireBuildingReceipt($receipt,$source);
        $bytes=$source['pdf_bytes'];
        if(strlen($bytes)>15000000)throw new RuntimeException('report_mail_pdf_too_large');
        return ['receipt'=>$receipt,'pdf'=>['bytes'=>$bytes,'filename'=>$receipt['report_number'].'.pdf','sha256'=>$pdfHash]];
    }
}
