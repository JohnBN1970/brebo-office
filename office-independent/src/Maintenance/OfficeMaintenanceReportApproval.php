<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportApprovalHandler;
use Brebo\Office\Documents\OfficeReportApprovalService;
use Brebo\Office\Documents\OfficeReportApprovalStatus;
use Brebo\Office\Documents\OfficeReportApprovalView;
use Brebo\Office\Documents\OfficeReportBuildingApprovalSchema;
use Brebo\Office\Documents\OfficeReportCentralAccess;
use Brebo\Office\Documents\OfficeReportContextGate;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMaintenanceReportApprovalSource.php';
foreach(['OfficeReportContextGate','OfficeReportCentralAccess','OfficeReportApprovalAuthorization','OfficeReportApproval',
    'OfficeReportApprovalStore','OfficeReportApprovalService','OfficeReportApprovalHandler','OfficeReportApprovalStatus',
    'OfficeReportApprovalView','OfficeReportBuildingApprovalSchema'] as $name)
    require_once dirname(__DIR__).'/Documents/'.$name.'.php';

/** Building-specific presentation and source adapter only. All decisions are
 * made and persisted by the existing central report approval service. */
final class OfficeMaintenanceReportApproval
{
    private readonly OfficeReportContextGate $gate;
    private readonly OfficeReportCentralAccess $central;
    private readonly OfficeReportApprovalAuthorization $auth;

    public function __construct(private readonly PDO $db)
    {
        $access=new OfficeMaintenanceAccess($db);
        $this->gate=new OfficeReportContextGate(static fn(string $actor,string $type,string $id,string $action):bool=>
            $type==='building'&&(string)(int)$actor===$actor&&(string)(int)$id===$id
            &&$access->building((int)$actor,(int)$id,$action!=='read')!==null);
        $this->central=new OfficeReportCentralAccess($db);
        $this->auth=new OfficeReportApprovalAuthorization($this->gate,\Closure::fromCallable($this->central));
    }

    public static function configured():bool
    {
        foreach(['OFFICE_TEST_REPORT_APPROVAL_ENABLED','OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_APPROVAL_ENABLED','OFFICE_TEST_BUILDING_REPORT_APPROVAL_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        return getenv('OFFICE_BASE_PATH')==='/office-test';
    }

    public function available():bool
    {
        if(!self::configured())return false;
        try{return OfficeReportBuildingApprovalSchema::ready($this->db);}
        catch(\Throwable $e){error_log('Building report approval schema unavailable: '.get_class($e));return false;}
    }

    public function canRead(int $actor,int $building):bool
    {
        if(!$this->available())return false;
        try{
            $this->gate->requireAccess((string)$actor,'building',(string)$building,'read');
            $q=$this->db->prepare("SELECT 1 FROM office_module_permissions WHERE operator_id=? AND module='reports' AND permission='read'");
            $q->execute([$actor]);return $q->fetchColumn()!==false;
        }catch(\Throwable $e){return false;}
    }

    public function context(int $actor,int $building,string $report,int $revision):array
    {
        if(!$this->available())throw new RuntimeException('report_approval_disabled');
        if(!$this->canRead($actor,$building))throw new RuntimeException('approval_access_denied');
        $source=(new OfficeMaintenanceReportApprovalSource($this->db))->read($actor,$building,$report,$revision);
        $approval=(new OfficeReportApprovalStatus($this->db,$this->gate))->read((string)$actor,'building',(string)$building,$report,$revision);
        if(($approval['status']??'draft')!=='draft'&&!hash_equals((string)($approval['snapshot_hash']??''),$source['sha256']))
            throw new RuntimeException('report_revision_changed');
        $approval['expected_snapshot_hash']=$source['sha256'];
        $current=$source['current_revision']===$revision;
        $can=fn(string $permission):bool=>($this->central)((string)$actor,$permission,'building',(string)$building);
        $permissions=['submit'=>$current&&$can('report.submit'),
            'review'=>$current&&$source['author']!==(string)$actor
                &&(string)($approval['submitted_by']??'')!==(string)$actor&&$can('report.review')];
        return ['report'=>$report,'revision'=>$revision,'current'=>$current,'author'=>$source['author'],
            'pdf_hash'=>$source['archive']['sha256'],'snapshot_hash'=>$source['sha256'],
            'approval'=>$approval,'permissions'=>$permissions];
    }

    public function handle(int $actor,int $building,string $report,array $post,string $csrf):array
    {
        if(!$this->available())return [404,['error'=>'report_approval_disabled']];
        return (new OfficeReportApprovalHandler(new OfficeReportApprovalService($this->db,$this->auth)))
            ->handle((string)$actor,'building',(string)$building,$report,$post,$csrf);
    }

    public static function render(array $data,string $url,string $pdfUrl,string $csrf):string
    {
        $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        $a=$data['approval'];
        $html='<div class="mjop-approval-detail"><p>Controleer de exact bewaarde PDF voordat een beslissing wordt vastgelegd. De inhoud wordt niet opnieuw opgebouwd.</p>'
            .'<p><a class="mjop-button" href="'.$e($pdfUrl).'">Exacte PDF openen</a></p>'
            .'<dl class="mjop-data-grid"><div><dt>Rapport</dt><dd>'.$e($data['report']).'</dd></div>'
            .'<div><dt>Bronrevisie</dt><dd>'.$e($data['revision']).'</dd></div><div><dt>Opsteller (operator)</dt><dd>'.$e($data['author']).'</dd></div>'
            .'<div><dt>Ingediend door / op</dt><dd>'.$e(($a['submitted_by']??'—').' / '.($a['submitted_at']??'—')).'</dd></div>'
            .'<div><dt>Beoordeeld door / op</dt><dd>'.$e(($a['reviewed_by']??'—').' / '.($a['reviewed_at']??'—')).'</dd></div></dl>'
            .'<p>PDF SHA-256: <span class="mjop-report-hash">'.$e($data['pdf_hash']).'</span></p>'
            .'<p>Bron SHA-256: <span class="mjop-report-hash">'.$e($data['snapshot_hash']).'</span></p>';
        if(!$data['current'])$html.='<p role="status" class="mjop-note">Historische bronrevisie; geen nieuwe beoordeling of uitgifte. Maak een rapport van de actuele dossierrevisie.</p>';
        return $html.OfficeReportApprovalView::render($a,$data['permissions'],$url,$csrf)
            .'<p class="mjop-note">Goedkeuring is intern en betreft deze versie. Externe uitgifte en verzending zijn nog niet aangesloten.</p></div>';
    }
}
