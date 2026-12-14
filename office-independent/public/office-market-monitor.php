<?php
declare(strict_types=1);

use Brebo\Office\Documents\{OfficeMarketMonitor,OfficeMarketIndex,OfficeMarketIndexView,OfficeMarketReview,OfficeMarketReviewView,OfficeMarketWeekReport,OfficeMarketImpact,OfficeMarketImpactView,OfficeMarketImpactFinance,OfficeMarketImpactFinanceView,OfficeMarketCalcTransfer,OfficeMarketReportTransfer,OfficeMarketDmjopTransfer};
use Brebo\Office\Intake\{OfficeMount,WebsiteOfficeCrmCookieSessionProvider,WebsiteOfficeCrmSessionRepository};

header('Cache-Control: no-store, private');
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$src=dirname(__DIR__).'/src/';
require_once $src.'Documents/OfficeMarketMonitor.php';
require_once $src.'Documents/OfficeMarketIndex.php';
require_once $src.'Documents/OfficeMarketIndexView.php';
require_once $src.'Documents/OfficeMarketReview.php';
require_once $src.'Documents/OfficeMarketReviewView.php';
require_once $src.'Documents/OfficeMarketImpact.php';
require_once $src.'Documents/OfficeMarketImpactView.php';
require_once $src.'Documents/OfficeMarketImpactFinance.php';
require_once $src.'Documents/OfficeMarketImpactFinanceView.php';
require_once $src.'Documents/OfficeMarketCalcTransfer.php';
require_once $src.'Documents/OfficeMarketReportTransfer.php';
require_once $src.'Documents/OfficeMarketDmjopTransfer.php';
$path=OfficeMarketMonitor::ROUTE;
if (!OfficeMarketMonitor::enabled() || parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)!==$path) {
    http_response_code(404); exit('Marktmonitor niet beschikbaar.');
}
$host=getenv('OFFICE_PUBLIC_HOST'); $method=$_SERVER['REQUEST_METHOD']??'';
if (!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))
    || empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') {http_response_code(403);exit;}
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
if ($method==='POST') {
    $expected='https://'.$host;$origin=$_SERVER['HTTP_ORIGIN']??null;$site=$_SERVER['HTTP_SEC_FETCH_SITE']??null;$referer=$_SERVER['HTTP_REFERER']??null;
    if (is_string($origin)&&$origin!==''&&$origin!=='null') {
        if(!hash_equals($expected,$origin)){http_response_code(403);exit;}
    } elseif (in_array($site,['cross-site','same-site'],true)) {http_response_code(403);exit;}
    elseif ($site!=='same-origin'&&!(is_string($referer)&&str_starts_with($referer,$expected.'/'))&&!is_string($_POST['csrf']??null)) {http_response_code(403);exit;}
    if((int)($_SERVER['CONTENT_LENGTH']??0)>16384){http_response_code(413);exit;}
}
try {
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name) require_once $src.'Intake/'.$name.'.php';
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {
        if ($method==='POST') {http_response_code(401);exit;}
        header('Location: '.OfficeMount::route('inloggen'),true,302);exit;
    }
    $actor=(string)$operator->operatorId; $monitor=new OfficeMarketMonitor($db);
    if (!$monitor->allows($actor)) {http_response_code(403);exit('Geen toegang tot Markt- & Kennismonitor.');}
    if (!$monitor->ready()) {http_response_code(503);exit('Het gecontroleerde bronnenschema is niet beschikbaar.');}
    $now=new DateTimeImmutable('now'); $date=$_GET['week']??'';
    if (!is_string($date)) throw new InvalidArgumentException('Ongeldige week.');
    $week=OfficeMarketMonitor::selectedWeek($date,$now);
    $secret=getenv('OFFICE_CL204_CSRF_SECRET');
    $csrf=is_string($secret) && strlen($secret)>=32 ? OfficeMarketMonitor::csrf($operator->sessionId,$secret) : null;
    $index=new OfficeMarketIndex($db);$review=new OfficeMarketReview($db);$scenario=null;
    $impact=new OfficeMarketImpact($db);$finance=new OfficeMarketImpactFinance($db);$reportTransfer=new OfficeMarketReportTransfer($db);$impactHtml='';$reportHtml='';
    $return=$path.'?week='.$week->format('Y-m-d');
    $format=$_GET['format']??'';
    if($format!==''){
        if($method!=='GET'||$format!=='pdf'||!is_string($_GET['snapshot']??null)||!preg_match('/^[1-9][0-9]{0,15}$/D',$_GET['snapshot']))throw new InvalidArgumentException();
        $id=(int)$_GET['snapshot'];$snapshot=$review->snapshot($actor,$week,$id);
        require_once $src.'Documents/OfficeMarketWeekReport.php';
        require_once $src.'Documents/OfficePdfWriter.php';
        require_once $src.'Documents/OfficeReportPdfRenderer.php';
        $pdf=\Brebo\Office\Documents\OfficeReportPdfRenderer::render(OfficeMarketWeekReport::build($snapshot),$id);
        header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="marktmonitor-'.$week->format('Y-m-d').'-concept-'.$id.'.pdf"');
        echo $pdf;exit;
    }
    if ($method==='GET'&&isset($_GET['impact'])) {
        $id=filter_var($_GET['impact'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($id))throw new InvalidArgumentException();
        $row=$impact->read($actor,$id);
        $impactHtml=OfficeMarketImpactView::proposal($row,$csrf!==null&&$impact->can($actor,'impact_review'),$csrf??'',$return,$actor);
        if($finance->ready()){
            if(isset($_GET['finance'])){
                $fid=filter_var($_GET['finance'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!is_int($fid))throw new InvalidArgumentException();
                $impactHtml.=OfficeMarketImpactFinanceView::stored($finance->read($actor,$fid,$id),$csrf!==null&&$finance->can($actor,'impact_finance_review'),$actor,$csrf??'',$return,$csrf!==null&&$finance->can($actor,'impact_finance_apply'));
            }else $impactHtml.=OfficeMarketImpactFinanceView::forms($row,$finance->history($actor,$id),$csrf!==null&&$finance->can($actor,'impact_finance_create'),$csrf??'',$return);
        }
    }
    if ($method==='POST') {
        $token=$_POST['csrf']??null;$action=$_POST['action']??'import';
        if ($csrf===null||!is_string($token)||!hash_equals($csrf,$token)) {http_response_code(403);exit('Actie niet toegestaan.');}
        if ($action==='import') {
            if (!$monitor->allows($actor,'import')) {http_response_code(403);exit('Import niet toegestaan.');}
            $source=$_POST['source']??null;
            if (!is_string($source)||!isset(OfficeMarketMonitor::SOURCES[$source])||OfficeMarketMonitor::SOURCES[$source][2]===null) {http_response_code(400);exit('Bron niet geconfigureerd.');}
            $monitor->importForOperator($actor,$source,$now);
            header('Location: '.$return,true,303);exit;
        } elseif ($action==='manual_source_create') {
            if(!$monitor->allows($actor,'manual_source_create')){http_response_code(403);exit('Bronregistratie niet toegestaan.');}
            $source=$_POST['source']??null;if(!is_string($source))throw new InvalidArgumentException();
            $monitor->registerManual($actor,$source,$_POST,$now);
            header('Location: '.$return,true,303);exit;
        } elseif ($action==='index_create') {
            if(!$monitor->allows($actor,'index_create')){http_response_code(403);exit('Indexinvoer niet toegestaan.');}
            $index->create($actor,$_POST,$now);
            header('Location: '.$return.'#indices',true,303);exit;
        } elseif ($action==='index_review') {
            if(!$monitor->allows($actor,'index_review')){http_response_code(403);exit('Indexbeoordeling niet toegestaan.');}
            $id=$_POST['id']??null;$hash=$_POST['hash']??null;$decision=$_POST['decision']??null;$reason=$_POST['reason']??null;
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,15}$/D',$id)||!is_string($hash)||!is_string($decision)||!is_string($reason))throw new InvalidArgumentException();
            $index->review($actor,(int)$id,$hash,$decision,$reason);
            header('Location: '.$return.'#indices',true,303);exit;
        } elseif ($action==='assessment_create'||$action==='assessment_review') {
            if(!$monitor->allows($actor,$action)){http_response_code(403);exit('Bronbeoordeling niet toegestaan.');}
            $id=$_POST['id']??null;$hash=$_POST['hash']??null;
            if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,15}$/D',$id)||!is_string($hash))throw new InvalidArgumentException();
            if($action==='assessment_create')$review->create($actor,(int)$id,$hash,$_POST);
            else{
                $decision=$_POST['decision']??null;$reason=$_POST['reason']??null;
                if(!is_string($decision)||!is_string($reason))throw new InvalidArgumentException();
                $review->review($actor,(int)$id,$hash,$decision,$reason);
            }
            header('Location: '.$return,true,303);exit;
        } elseif (in_array($action,['report_transfer_preview','report_transfer_save'],true)) {
            if(!$reportTransfer->canStart($actor)){http_response_code(403);exit('Overdracht naar Rapportagestudio niet toegestaan.');}
            $sid=filter_var($_POST['snapshot_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $project=filter_var($_POST['project_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $hash=$_POST['source_hash']??null;
            if(!is_int($sid)||!is_int($project)||!is_string($hash))throw new InvalidArgumentException();
            if($action==='report_transfer_save'){
                $previewHash=$_POST['preview_hash']??null;
                if(!is_string($previewHash))throw new InvalidArgumentException();
                $saved=$reportTransfer->transfer($actor,$week,$sid,$project,$hash,$previewHash,($_POST['confirm']??null)==='yes');
                header('Location: /office-test/rapportagestudio?context=project&id='.$saved['project_id'].'&report='.rawurlencode($saved['report_id']),true,303);exit;
            }
            $reportHtml=OfficeMarketReviewView::transferPreview($reportTransfer->preview($actor,$week,$sid,$project,$hash),$csrf,$return);
        } elseif ($action==='report_capture') {
            if(!$monitor->allows($actor,'report_create')){http_response_code(403);exit('Rapportvastlegging niet toegestaan.');}
            $review->capture($actor,$week,$now);header('Location: '.$return.'#weekrapport',true,303);exit;
        } elseif (in_array($action,['impact_preview','impact_request','impact_history'],true)) {
            $kind=$_POST['context_kind']??null;
            $pub=filter_var($_POST['publication']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $scope=filter_var($_POST['scope_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $offset=filter_var($_POST['offset']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9990]]);
            if(!is_string($kind)||!is_int($pub)||!is_int($scope)||!is_int($offset))throw new InvalidArgumentException();
            if($action==='impact_request'){
                if(!$impact->canRequest($actor)){http_response_code(403);exit('Impactaanvraag niet toegestaan.');}
                $ticket=$_POST['ticket']??null;if(!is_string($ticket))throw new InvalidArgumentException();
                $id=$impact->request($actor,$pub,$kind,$scope,$offset,$operator->sessionId,$secret,$ticket,($_POST['consent']??null)==='yes');
                header('Location: '.$return.'&impact='.$id.'#impact',true,303);exit;
            }
            $history=$impact->history($actor,$pub,$kind,$scope,$offset);
            if($action==='impact_preview'){
                if(!$impact->canRequest($actor)){http_response_code(403);exit('Impactaanvraag niet toegestaan.');}
                $preview=$impact->preview($actor,$pub,$kind,$scope,$offset,$operator->sessionId,$secret);
                $impactHtml=OfficeMarketImpactView::preview($preview,$history,$csrf,$return);
            }else $impactHtml='<section class="office-dash-panel" id="impact">'.OfficeMarketImpactView::history($history,$return).'</section>';
        } elseif (in_array($action,['impact_finance_preview','impact_finance_capture'],true)) {
            if(!$finance->can($actor,'impact_finance_create')){http_response_code(403);exit('Financiële impactinvoer niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($id)||!is_array($_POST['cost']??null))throw new InvalidArgumentException();
            foreach(['hash','candidate_ref','scenario_scope','from','to','basis_note'] as $field)if(!is_string($_POST[$field]??null))throw new InvalidArgumentException();
            $args=[$actor,$id,$_POST['hash'],$_POST['candidate_ref'],$_POST['scenario_scope'],$_POST['from'],$_POST['to'],$_POST['cost'],$_POST['basis_note']];
            if($action==='impact_finance_capture'){
                if(!is_string($_POST['preview_hash']??null))throw new InvalidArgumentException();
                $fid=$finance->capture(...[...$args,$_POST['preview_hash']]);
                header('Location: '.$return.'&impact='.$id.'&finance='.$fid.'#impact-finance',true,303);exit;
            }
            $data=$finance->preview(...$args);
            $impactHtml=OfficeMarketImpactFinanceView::preview($data,$csrf,$return);
        } elseif (in_array($action,['impact_dmjop_preview','impact_dmjop_apply'],true)) {
            if(!$finance->can($actor,'impact_finance_apply')){http_response_code(403);exit('Overdracht naar DMJOP niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $pid=filter_var($_POST['proposal_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $hash=$_POST['hash']??null;if(!is_int($id)||!is_int($pid)||!is_string($hash))throw new InvalidArgumentException();
            $transfer=new OfficeMarketDmjopTransfer($db);
            if($action==='impact_dmjop_apply'){
                if(($_POST['confirm']??null)!=='yes'||!is_string($_POST['preview_hash']??null))throw new InvalidArgumentException();
                $saved=$transfer->apply($actor,$id,$pid,$hash,$_POST['preview_hash']);
                header('Location: /office-test/onderhoud?building_id='.$saved['building_id'].'&scenario_id='.rawurlencode($saved['scenario_id']),true,303);exit;
            }
            $data=$transfer->preview($actor,$id,$pid,$hash);
            $impactHtml=OfficeMarketImpactFinanceView::dmjopPreview($data,$csrf,$return);
        } elseif (in_array($action,['impact_calc_preview','impact_calc_apply'],true)) {
            if(!$finance->can($actor,'impact_finance_apply')){http_response_code(403);exit('Overdracht naar Calc niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $pid=filter_var($_POST['proposal_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $hash=$_POST['hash']??null;if(!is_int($id)||!is_int($pid)||!is_string($hash))throw new InvalidArgumentException();
            $transfer=new OfficeMarketCalcTransfer($db);
            if($action==='impact_calc_apply'){
                if(($_POST['confirm']??null)!=='yes'||!is_string($_POST['preview_hash']??null))throw new InvalidArgumentException();
                $draft=$transfer->apply($actor,$id,$pid,$hash,$_POST['preview_hash']);
                header('Location: /office-test/calculatie/samenwerken?draft_id='.$draft,true,303);exit;
            }
            $data=$transfer->preview($actor,$id,$pid,$hash);
            $impactHtml=OfficeMarketImpactFinanceView::calcPreview($data,$csrf,$return);
        } elseif (in_array($action,['impact_maintenance_preview','impact_maintenance_apply'],true)) {
            if(!$finance->can($actor,'impact_finance_apply')){http_response_code(403);exit('Overdracht naar MJOP niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $pid=filter_var($_POST['proposal_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $hash=$_POST['hash']??null;if(!is_int($id)||!is_int($pid)||!is_string($hash))throw new InvalidArgumentException();
            if($action==='impact_maintenance_apply'){
                if(($_POST['confirm']??null)!=='yes'||!is_string($_POST['preview_hash']??null))throw new InvalidArgumentException();
                $saved=$finance->applyMaintenance($actor,$id,$pid,$hash,$_POST['preview_hash']);
                header('Location: /office-test/onderhoud?building_id='.$saved['building_id'].'&scenario_id='.rawurlencode($saved['scenario_id']),true,303);exit;
            }
            $data=$finance->previewMaintenance($actor,$id,$pid,$hash);
            $impactHtml=OfficeMarketImpactFinanceView::maintenancePreview($data,$csrf,$return);
        } elseif ($action==='impact_finance_review') {
            if(!$finance->can($actor,'impact_finance_review')){http_response_code(403);exit('Financiële impactbeoordeling niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $pid=filter_var($_POST['proposal_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!is_int($id)||!is_int($pid))throw new InvalidArgumentException();
            foreach(['hash','decision','reason'] as $field)if(!is_string($_POST[$field]??null))throw new InvalidArgumentException();
            $finance->review($actor,$id,$pid,$_POST['hash'],$_POST['decision'],$_POST['reason']);
            header('Location: '.$return.'&impact='.$pid.'&finance='.$id.'#impact-finance',true,303);exit;
        } elseif ($action==='impact_review') {
            if(!$impact->can($actor,'impact_review')){http_response_code(403);exit('Impactbeoordeling niet toegestaan.');}
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $hash=$_POST['hash']??null;$decision=$_POST['decision']??null;$reason=$_POST['reason']??null;
            if(!is_int($id)||!is_string($hash)||!is_string($decision)||!is_string($reason))throw new InvalidArgumentException();
            $impact->review($actor,$id,$hash,$decision,$reason);header('Location: '.$return.'&impact='.$id.'#impact',true,303);exit;
        } elseif ($action==='index_scenario') {
            foreach(['scenario_scope','from','to']as$field)if(!is_string($_POST[$field]??null))throw new InvalidArgumentException();
            if(!is_array($_POST['cost']??null))throw new InvalidArgumentException();
            $scenario=$index->scenario($actor,$_POST['scenario_scope'],$_POST['from'],$_POST['to'],$_POST['cost']);
        } else {http_response_code(400);exit('Onbekende actie.');}
    }
    $sources=$monitor->sourceStatus($actor); $rows=$monitor->week($actor,$week);
    $e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $status=['ok'=>'Opgehaald','partial'=>'Onvolledig','failed'=>'Bronuitval','not_configured'=>'Adapter nog niet geconfigureerd','not_imported'=>'Nog niet opgehaald'];
    $local=static fn(string $utc):string=>(new DateTimeImmutable($utc,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
    echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Markt- &amp; Kennismonitor · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-dashboard.css"></head><body><main class="office-dashboard-page">';
    echo '<h1>Markt- &amp; Kennismonitor</h1><p>Openbare bronpublicaties voor gebouwonderhoud en renovatie. Dit is een bronselectie, geen goedgekeurd advies of indexering.</p>';
    echo $impactHtml;
    echo '<section class="office-dash-panel"><h2>Weekoverzicht</h2><p>'.$e($week->modify('-7 days')->format('d-m-Y H:i')).' tot '.$e($week->format('d-m-Y H:i')).' (Amsterdam). Historische publicatiedatumselectie op de laatst bekende revisie; geen uitgegeven rapport.</p><nav class="office-dash-tabs" aria-label="Weekhistorie">';
    if ($week>=OfficeMarketMonitor::weekEnd($now)->modify('-5 years +7 days')) echo '<a href="?week='.$week->modify('-7 days')->format('Y-m-d').'">Vorige week</a>';
    if ($week<OfficeMarketMonitor::weekEnd($now)) echo '<a href="?week='.$week->modify('+7 days')->format('Y-m-d').'">Volgende week</a><a href="'.$path.'">Actueel</a>';
    echo '</nav>';
    if (!$rows) echo '<p>Geen relevante bronpublicaties beschikbaar voor deze week. Controleer bronstatus; dit betekent niet dat er geen ontwikkelingen waren.</p>';
    foreach ($rows as $row) {
        $manual=($row['import_status']??null)==='manual';
        echo '<article class="office-dash-panel"><h3>'.$e($row['title']).'</h3><p>'.$e($row['category']).' · '.$e($row['publisher']).' · '.($manual?'publicatiedatum '.$e(substr($row['published_at'],0,10)).' (tijd onbekend; handmatig geregistreerd)':(($row['source_code']==='rvo'?'bron-datering (created) ':'publicatie ').$e($local($row['published_at'])).($row['source_changed_at']!==null?' · gewijzigd bij bron '.$e($local($row['source_changed_at'])):''))).'</p>';
        echo OfficeMarketReviewView::article($review,$monitor,$actor,$row,$csrf,$return);
        if($csrf!==null&&$impact->ready()){
            $latest=$review->history($actor,(int)$row['id'])[0]??null;
            echo OfficeMarketImpactView::selector((int)$row['id'],$csrf,$return,$impact->canRequest($actor)&&($latest['status']??null)==='approved');
        }
        echo '<p><a rel="noopener noreferrer" href="'.$e($row['url']).'">Open oorspronkelijke bron</a> · '.($manual?'geregistreerd door '.$e($row['import_actor']).' op ':'opgehaald ').$e($local($row['retrieved_at'])).'</p><details><summary>Bronbewijs</summary><p>Revisie-ID '.$e($row['id']).' · inhoud SHA-256 '.$e($row['content_sha256']).' · '.($manual?'geen automatisch importbewijs':'import SHA-256 '.$e($row['response_sha256'])).'</p></details></article>';
    }
    echo '</section><section class="office-dash-panel"><h2>Bronnenregister · actuele importstatus</h2><p>Bij bronuitval blijven eerder opgeslagen revisies bestaan. Niet-geconfigureerde bronnen tellen niet mee als gecontroleerd.</p><div class="office-dash-grid" data-columns="2">';
    foreach ($sources as $code=>$source) {
        $run=$source['run'];
        echo '<article class="office-dash-card"><h3>'.$e($source['publisher'].' · '.$source['label']).'</h3><strong>'.$e($status[$source['status']]??'Onbekend').'</strong><p><a rel="noopener noreferrer" href="'.$e($source['documentation']).'">Bron en documentatie</a></p>';
        if ($run!==null) echo '<p>'.($run['status']==='manual'?'Laatst handmatig geregistreerd: ':'Laatst opgehaald: ').$e($local($run['retrieved_at'])).' · '.$e($run['item_count']).' geldige records · '.$e($run['invalid_count']).' ongeldig</p>';
        if ($run!==null&&$run['error_message']!==null) echo '<p role="status">'.$e($run['error_message']).'</p>';
        $job=$source['scheduled'];
        if($source['feed']!==null){
            $latest=OfficeMarketMonitor::weekEnd($now)->format('Y-m-d');
            if($job===null)echo '<p>Geen geplande import aangetoond.</p>';
            else echo '<p>Geplande week '.$e($job['week_end']).' · '.$e($status[$job['status']]??$job['status']).' · '.$e($local($job['retrieved_at'])).'</p>';
            if($job===null||$job['week_end']!==$latest)echo '<p role="status">Voor de actuele week is nog geen geplande import geregistreerd.</p>';
        }
        if($csrf!==null&&$monitor->allows($actor,'manual_source_create')&&isset(OfficeMarketMonitor::MANUAL_HOSTS[$code])){
            echo '<details><summary>Openbare bron handmatig registreren</summary><p>Geen scraping of automatische brondekking. Registreer uitsluitend de oorspronkelijke titel, concrete bronlink en publicatiedatum. De inhoud wordt apart beoordeeld. Maandagpublicaties zonder tijd komen in de volgende week.</p><form method="post" action="'.$e($return).'"><input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="action" value="manual_source_create"><input type="hidden" name="source" value="'.$e($code).'"><label>Titel <input name="title" maxlength="1000" required></label><label>Publicatielink <input name="url" type="url" maxlength="2048" required></label><label>Publicatiedatum <input name="date" type="date" required></label><button>Bronbewijs registreren</button></form></details>';
        }
        if ($csrf!==null&&$monitor->allows($actor,'import')&&$source['feed']!==null) echo '<form method="post" action="'.$path.'?week='.$week->format('Y-m-d').'"><input type="hidden" name="csrf" value="'.$e($csrf).'"><input type="hidden" name="source" value="'.$e($code).'"><button type="submit">Bron opnieuw ophalen</button></form>';
        echo '</article>';
    }
    echo '</div></section>';
    echo OfficeMarketIndexView::render($index,$monitor,$actor,$csrf,$scenario,$return);
    echo $reportHtml;
    echo OfficeMarketReviewView::reports($review,$monitor,$actor,$week,$csrf,$return,$reportTransfer->canStart($actor));
    echo '</main></body></html>';
} catch (InvalidArgumentException $e) {http_response_code(400);echo 'Ongeldige invoer. Controleer de periode en bronvelden.';}
catch (DomainException $e) {http_response_code(409);echo 'Actie niet beschikbaar of bron/revisie gewijzigd. Open de monitor opnieuw.';}
catch (Throwable $e) {error_log('Office market monitor unavailable: '.$e::class);http_response_code(503);echo 'Marktmonitor tijdelijk niet beschikbaar.';}
