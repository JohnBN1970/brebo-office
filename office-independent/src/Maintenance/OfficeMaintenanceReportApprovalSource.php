<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use PDO;
use RuntimeException;
require_once __DIR__.'/OfficeMaintenanceAccess.php';
require_once __DIR__.'/OfficeMaintenanceReportArchive.php';

/** Exact immutable MJOP report and its existing document, not a copied
 * report-studio draft, form-supplied digest or invented project context. */
final class OfficeMaintenanceReportApprovalSource
{
    public function __construct(private readonly PDO $db){}

    public function read(int $actor,int $building,string $report,int $revision,bool $lock=false,bool $includeBytes=false):array
    {
        if(!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$report)||$revision<1)
            throw new \InvalidArgumentException('invalid_approval_request');
        if($lock&&!$this->db->inTransaction())throw new RuntimeException('transaction_required');
        $access=new OfficeMaintenanceAccess($this->db);
        if($access->building($actor,$building)===null)throw new RuntimeException('approval_access_denied');
        if($lock){
            // Same order as dossier writes and snapshot creation: building first.
            $q=$this->db->prepare('SELECT id FROM office_buildings WHERE id=? FOR UPDATE');
            $q->execute([$building]);
            if($q->fetchColumn()===false||$access->building($actor,$building)===null)
                throw new RuntimeException('approval_access_denied');
        }
        $q=$this->db->prepare('SELECT r.snapshot,r.sha256,r.dossier_revision,r.created_by_operator_id,d.revision AS current_revision
            FROM office_maintenance_reports r JOIN office_maintenance_dossiers d ON d.building_id=r.building_id
            WHERE r.building_id=? AND r.report_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$building,$report]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(int)$row['dossier_revision']!==$revision)throw new RuntimeException('report_revision_changed');
        if(!is_string($row['snapshot'])||!hash_equals((string)$row['sha256'],hash('sha256',$row['snapshot'])))
            throw new RuntimeException('report_revision_changed');
        $snapshot=json_decode($row['snapshot'],true,64,JSON_THROW_ON_ERROR);
        if(($snapshot['report_id']??null)!==$report||($snapshot['revision']??null)!==$revision
            ||(int)($snapshot['building']['id']??0)!==$building
            ||($snapshot['status']??null)!=='vastgesteld'
            ||($snapshot['generated_by']??null)!==(string)$row['created_by_operator_id'])
            throw new RuntimeException('report_revision_changed');
        if($lock&&(int)$row['current_revision']!==$revision)throw new RuntimeException('report_revision_changed');
        if(!isset($snapshot['pdf_archive']))throw new RuntimeException('maintenance_pdf_archive_required');
        $bytes=(new OfficeMaintenanceReportArchive($this->db))->read($actor,$building,$snapshot);
        $source=['snapshot'=>$row['snapshot'],'sha256'=>$row['sha256'],'author'=>(string)$row['created_by_operator_id'],
            'building_id'=>$building,'report_id'=>$report,'revision'=>$revision,'current_revision'=>(int)$row['current_revision'],'archive'=>$snapshot['pdf_archive']];
        if($includeBytes)$source['pdf_bytes']=$bytes;
        return $source;
    }
}
