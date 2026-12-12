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
use Brebo\Office\Documents\OfficeReportBuildingIssuanceSchema;
use Brebo\Office\Documents\OfficeReportIssuanceService;
use Brebo\Office\Documents\OfficeReportIssuanceStore;
use Brebo\Office\Documents\OfficeReportIssuanceHandler;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMaintenanceReportApprovalSource.php';
require_once __DIR__.'/OfficeMaintenanceReportMail.php';
foreach(['OfficeReportContextGate','OfficeReportCentralAccess','OfficeReportApprovalAuthorization','OfficeReportApproval',
    'OfficeReportApprovalStore','OfficeReportApprovalService','OfficeReportApprovalHandler','OfficeReportApprovalStatus',
    'OfficeReportApprovalView','OfficeReportBuildingApprovalSchema','OfficeReportBuildingIssuanceSchema','OfficeReportIssuanceService','OfficeReportIssuanceHandler'] as $name)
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

    private function issuanceSchemaReady():bool
    {
        try{return OfficeReportBuildingIssuanceSchema::ready($this->db);}
        catch(\Throwable $e){return false;}
    }

    private function issuanceAvailable():bool
    {
        foreach(['OFFICE_TEST_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED',
            'OFFICE_TEST_BUILDING_REPORT_ISSUANCE_ENABLED','OFFICE_TEST_BUILDING_REPORT_ISSUANCE_SCHEMA_VERIFIED'] as $flag)
            if(getenv($flag)!=='enabled')return false;
        $administration=getenv('OFFICE_TEST_REPORT_ADMINISTRATION_CODE');
        return is_string($administration)&&preg_match('/^[A-Z0-9_-]{1,40}$/D',$administration)===1&&$this->issuanceSchemaReady();
    }

    public function context(int $actor,int $building,string $report,int $revision):array
    {
        if(!$this->available())throw new RuntimeException('report_approval_disabled');
        if(!$this->canRead($actor,$building))throw new RuntimeException('approval_access_denied');
        $source=(new OfficeMaintenanceReportApprovalSource($this->db))->read($actor,$building,$report,$revision);
        $approval=(new OfficeReportApprovalStatus($this->db,$this->gate))->read((string)$actor,'building',(string)$building,$report,$revision);
        if(($approval['status']??'draft')!=='draft'&&!hash_equals((string)($approval['snapshot_hash']??''),$source['sha256']))
            throw new RuntimeException('report_revision_changed');
        $receipt=null;
        if($this->issuanceSchemaReady()){
            $receipt=(new OfficeReportIssuanceStore($this->db))->readBuilding($building,$report,$revision,false);
            if($receipt!==null){
                if($approval['status']!=='approved')throw new RuntimeException('report_not_approved');
                OfficeReportIssuanceService::requireBuildingReceipt($receipt,$source);
                $approval=array_replace($approval,$receipt,['status'=>'issued']);
            }
        }
        $approval['expected_snapshot_hash']=$source['sha256'];
        $current=$source['current_revision']===$revision;
        $can=fn(string $permission):bool=>($this->central)((string)$actor,$permission,'building',(string)$building);
        $permissions=['submit'=>$current&&$can('report.submit'),
            'review'=>$current&&$source['author']!==(string)$actor
                &&(string)($approval['submitted_by']??'')!==(string)$actor&&$can('report.review'),
            'issue'=>$current&&$can('report.issue'),'issuance_enabled'=>$this->issuanceAvailable()];
        return ['report'=>$report,'revision'=>$revision,'current'=>$current,'author'=>$source['author'],
            'pdf_hash'=>$source['archive']['sha256'],'snapshot_hash'=>$source['sha256'],
            'approval'=>$approval,'permissions'=>$permissions,
            'mail'=>$receipt===null?[]:(new OfficeMaintenanceReportMail($this->db))->context((string)$actor,$receipt,$current)];
    }

    public function handle(int $actor,int $building,string $report,array $post,string $csrf):array
    {
        if(!$this->available())return [404,['error'=>'report_approval_disabled']];
        if(($post['approval_action']??null)==='send_report')return (new OfficeMaintenanceReportMail($this->db))->handle($actor,$building,$report,$post,$csrf);
        if(($post['approval_action']??null)==='issue'){
            if(!$this->issuanceAvailable())return [404,['error'=>'report_issuance_disabled']];
            $service=new OfficeReportIssuanceService($this->db,$this->auth,
                new OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:'')),
                static fn(string $id):string=>(string)getenv('OFFICE_TEST_REPORT_ADMINISTRATION_CODE'),
                static fn()=>throw new RuntimeException('unexpected_report_regeneration'));
            return (new OfficeReportIssuanceHandler($service))->handle((string)$actor,'building',(string)$building,$report,$post,$csrf);
        }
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
        if(($a['status']??'')==='issued')$html.='<p class="mjop-note">Uitgegeven op '.$e($a['issued_at']).' door operator '.$e($a['issued_by']).'. Het centrale R-nummer is gekoppeld aan exact dezelfde PDF en niet achteraf in de inhoud gestempeld.</p>';
        return $html.OfficeReportApprovalView::render($a,$data['permissions'],$url,$csrf)
            .'<p class="mjop-note">Goedkeuring en uitgifte gelden voor deze exacte versie. Uitgifte verzendt geen e-mail.</p>'
            .OfficeMaintenanceReportMail::render($data,$url,$csrf).'</div>';
    }
}
