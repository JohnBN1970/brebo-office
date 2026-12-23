<?php
declare(strict_types=1);

use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Maintenance\OfficeMaintenanceAccess;
use Brebo\Office\Maintenance\OfficeMaintenanceActions;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;
use Brebo\Office\Maintenance\OfficeMaintenancePortfolio;
use Brebo\Office\Maintenance\OfficeMaintenanceReport;
use Brebo\Office\Maintenance\OfficeMaintenanceRepository;
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;
use Brebo\Office\Maintenance\OfficeMaintenanceView;

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
    || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(404); exit('Onderhoudsregistratie niet beschikbaar.');
}
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !is_string($_SERVER['HTTP_HOST'] ?? null)
    || !hash_equals($allowedHost, $_SERVER['HTTP_HOST']) || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit;
}
$jsonRequested = str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
$respondError = static function (int $status, string $message) use ($jsonRequested): never {
    http_response_code($status);
    if ($jsonRequested) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error'=>$message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Onderhoudsregistratie</title><link rel="stylesheet" href="/office-test/assets/office-maintenance.css"></head><body class="mjop-body"><main class="mjop-workbench"><h1>Meerjarenonderhoud</h1><p role="alert">'
            .htmlspecialchars($message, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8').'</p><p><a href="/office-test/gebouwen">Terug naar gebouwen</a></p></main></body></html>';
    }
    exit;
};
try {
    $src = dirname(__DIR__) . '/src/';
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name) require_once $src . 'Intake/' . $name . '.php';
    foreach (['OfficeMaintenanceSchema','OfficeMaintenanceAccess','OfficeMaintenanceRepository','OfficeMaintenanceActions'] as $name) require_once $src . 'Maintenance/' . $name . '.php';
    $db = new PDO((string)getenv('OFFICE_INTAKE_PDO_DSN'), getenv('OFFICE_INTAKE_DB_USER') ?: '', getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    // Synthetic HTTP fixtures may inject their disposable catalogue PDO; Office-test uses the canonical catalogue connection.
    $knowledgeService = static function(PDO $coreDb): \Brebo\Office\Maintenance\OfficeMaintenanceKnowledge {
        $fixtureCatalog = getenv('OFFICE_TEST_MATERIAL_CATALOG_PDO')==='enabled' ? $coreDb : null;
        return new \Brebo\Office\Maintenance\OfficeMaintenanceKnowledge($coreDb,$fixtureCatalog);
    };
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();
    if ($operator === null) { header('Location: ' . OfficeMount::route('inloggen'), true, 302); exit; }
    $actor = (int)$operator->operatorId;
    $access = new OfficeMaintenanceAccess($db);
    if (!isset($_GET['building_id'])) {
        if ($method !== 'GET') $respondError(400, 'Kies eerst een gebouw.');
        if (!OfficeMaintenanceSchema::ready($db)) $respondError(503, 'De onderhoudsregistratie wordt ingericht en is nog niet geactiveerd.');
        require_once $src . 'Maintenance/OfficeMaintenancePortfolio.php';
        $context = OfficeMaintenancePortfolio::context($access->buildings($actor), new OfficeMaintenanceRepository($db), $actor, $_GET);
        if (($_GET['view'] ?? '') === 'report' && ($_GET['format'] ?? '') === 'pdf') {
            require_once $src . 'Maintenance/OfficeMaintenanceReport.php';
            $bytes = OfficeMaintenanceReport::portfolioPdf($context);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="CompanyControl-onderhoud-portefeuille.pdf"');
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
        } elseif ($jsonRequested) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } else {
            header('Content-Type: text/html; charset=utf-8');
            echo OfficeMaintenancePortfolio::html($context, ($_GET['view'] ?? '') === 'report');
        }
        exit;
    }
    $buildingId = filter_var($_GET['building_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!is_int($buildingId)) $respondError(400, 'Ongeldig gebouw.');
    $building = $access->building($actor, $buildingId);
    if ($building === null) $respondError(404, 'Gebouw niet gevonden of niet toegankelijk.');
    if (!OfficeMaintenanceSchema::ready($db)) $respondError(503, 'De onderhoudsregistratie wordt ingericht en is nog niet geactiveerd.');
    // Inspect an existing private building photo, without changing the dossier.
    if (($_GET['view'] ?? '') === 'inspection_photo') {
        if ($method !== 'GET') $respondError(405, 'Open de foto opnieuw.');
        $rawId = $_GET['photo_id'] ?? null;
        if (!is_string($rawId) || !preg_match('/^[1-9][0-9]*$/D', $rawId)
            || !is_int($photoId = filter_var($rawId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]))) {
            $respondError(400, 'Ongeldige gebouwfoto.');
        }
        require_once $src . 'Maintenance/OfficeMaintenancePhotos.php';
        $photo = (new \Brebo\Office\Maintenance\OfficeMaintenancePhotos($db))->inspectionPhoto($actor, $buildingId, $photoId);
        $bytes = \Brebo\Office\Maintenance\OfficeMaintenancePhotos::decode($photo);
        if ($bytes === null) $respondError(404, 'Gebouwfoto niet beschikbaar.');
        header('Content-Type: image/jpeg');
        header('Content-Disposition: inline; filename="inspectiefoto-' . $photoId . '.jpg"');
        header('Content-Length: ' . strlen($bytes));
        echo $bytes;
        exit;
    }
    $repository = new OfficeMaintenanceRepository($db);
    $canManage = $access->building($actor, $buildingId, true) !== null;
    $secret = getenv('OFFICE_CL204_CSRF_SECRET');
    $csrf = is_string($secret) && strlen($secret) >= 32 && strlen($operator->sessionId) === 64
        ? hash_hmac('sha256', 'maintenance:' . $buildingId, $operator->sessionId . $secret) : '';
    $tab = $_GET['tab'] ?? 'overview';
    if (!is_string($tab) || !in_array($tab, ['overview','policy','inspection','defects','measures','planning','scenarios','factors','allocation','capitalisation','dmjop','subsidies','reports'], true)) $respondError(400, 'Onbekend onderdeel.');
    $part = is_string($_GET['part']??null)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D',$_GET['part'])?$_GET['part']:'';
    $scenarioId = $method === 'POST' ? ($_POST['scenario_id'] ?? $_GET['scenario_id'] ?? 'basis') : ($_GET['scenario_id'] ?? 'basis');
    if (!is_string($scenarioId) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $scenarioId)) $respondError(400, 'Ongeldig scenario.');
    $scope = OfficeMaintenanceActions::scope($method === 'POST' ? ($_POST['scope'] ?? $_GET['scope'] ?? null) : ($_GET['scope'] ?? null));
    require_once $src . 'Maintenance/OfficeMaintenanceAi.php';
    require_once $src . 'Maintenance/OfficeMaintenanceReportApproval.php';
    $photoProposal = null;
    $textEditor = null;
    $error = '';
    $notice = ($_GET['saved'] ?? '') === '1' ? 'Wijzigingen opgeslagen.' : '';
    // Approval has its own existing central handler and review permission.
    // Read-only building members with explicit reports.review may review, but
    // must not gain access to any maintenance mutation route.
    $approvalId=$_GET['approval_report']??null;
    $approvalService=null;
    $approvalContext=null;
    if($tab==='reports'&&\Brebo\Office\Maintenance\OfficeMaintenanceReportApproval::configured()){
        $approvalService=new \Brebo\Office\Maintenance\OfficeMaintenanceReportApproval($db);
    }
    if($approvalId!==null){
        if($tab!=='reports'||isset($_GET['report'])||isset($_GET['view'])
            ||!is_string($approvalId)||!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$approvalId))
            $respondError(400,'Kies een geldige vastgelegde rapportversie.');
        if($approvalService===null||!$approvalService->available())$respondError(404,'Rapportgoedkeuring is nog niet vrijgegeven.');
        if($method==='POST'){
            if((int)($_SERVER['CONTENT_LENGTH']??0)>64000)$respondError(413,'Het beoordelingsformulier is te groot.');
            if(isset($_POST['action']))$respondError(400,'Gebruik het afzonderlijke rapportbeoordelingsformulier.');
            [$code,$result]=$approvalService->handle($actor,$buildingId,$approvalId,$_POST,$csrf);
            if($code!==200){
                if(($_POST['approval_action']??null)==='send_report'){
                    $message=match($code){
                        400=>'Controleer ontvangstadres, bevestiging en verzendgegevens.',
                        403=>'Verzending niet toegestaan. Controleer gebouw-, rapport- en mailboxrechten.',
                        404=>'Rapportverzending is nog niet vrijgegeven.',
                        409=>'Verzending geblokkeerd: rapport gewijzigd, niet uitgegeven, te groot of al geregistreerd.',
                        default=>'Verzending niet bevestigd. Controleer de verzendregistratie voordat verdere actie wordt ondernomen.'};
                    $respondError($code,$message);
                }
                $message=match($code){403=>'Beoordeling niet toegestaan. Controleer rechten en onafhankelijkheid.',
                    409=>'Rapportversie, bron of status is gewijzigd. Open een actueel rapport.',
                    404=>'Rapportgoedkeuring is nog niet vrijgegeven.',
                    400=>'Ongeldige beoordelingsgegevens.',default=>'Rapportgoedkeuring is tijdelijk niet beschikbaar.'};
                $respondError($code,$message);
            }
            if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
            header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'reports','approval_report'=>$approvalId,'approval_revision'=>$result['revision']]),true,303);exit;
        }
        $approvalRevision=filter_var($_GET['approval_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!is_int($approvalRevision))$respondError(400,'Kies de vastgelegde rapportrevisie.');
        try{$approvalContext=$approvalService->context($actor,$buildingId,$approvalId,$approvalRevision);}
        catch(RuntimeException $e){
            $code=match($e->getMessage()){'approval_access_denied','report_context_access_denied'=>403,'maintenance_pdf_archive_required','report_revision_changed'=>409,default=>503};
            $respondError($code,$code===409?'Alleen een vastgelegde, ongewijzigde PDF kan worden beoordeeld.':($code===403?'Geen toegang tot rapportgoedkeuring.':'Rapportgoedkeuring is tijdelijk niet beschikbaar.'));
        }
    }
    if ($method === 'POST') {
        if (!$canManage || $csrf === '' || !is_string($_POST['csrf_token'] ?? null) || !hash_equals($csrf, $_POST['csrf_token'])) $respondError(403, 'Opslaan niet toegestaan. Herlaad het formulier en controleer de toegangsrechten.');
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 2100000) $respondError(413, 'Het formulier is te groot.');
        $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
        if (!is_int($revision)) $respondError(422, 'Ongeldige dossierrevisie.');
        $action = $_POST['action'] ?? '';
        if (!is_string($action)) $respondError(422, 'Ongeldige bewerking.');
        if ($action === 'suggest_photo') {
            if ($tab !== 'inspection' || isset($_GET['report']) || isset($_GET['view'])) $respondError(400, 'Open de inspectiewerkplek.');
            if (!\Brebo\Office\Maintenance\OfficeMaintenanceAi::available()) $respondError(404, 'AI-fotoanalyse is nog niet ingeschakeld.');
            $rawId = $_POST['photo_id'] ?? null;
            if (!is_string($rawId) || !preg_match('/^[1-9][0-9]*$/D',$rawId)
                || !is_int($photoId=filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]))) $respondError(422,'Kies een geldige gebouwfoto.');
            try {
                $photoProposal=(new \Brebo\Office\Maintenance\OfficeMaintenanceAi($db))->suggest($actor,$buildingId,$photoId,$revision,($_POST['photo_ai_confirm']??'')==='1');
                if ($jsonRequested) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['proposal'=>$photoProposal,'saved'=>false],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); exit;
                }
            } catch (DomainException $e) {
                $status=str_starts_with($e->getMessage(),'Revisieconflict')?409:422;
                if ($jsonRequested) $respondError($status,$e->getMessage());
                http_response_code($status); $error=$e->getMessage();
            }
        } else try {
            if (str_starts_with($action, 'save_') && ($_POST['form_complete'] ?? '') !== '1') {
                throw new InvalidArgumentException('Het formulier is onvolledig ontvangen. Er is niets opgeslagen. Neem contact op met de beheerder als dit na herladen terugkomt.');
            }
            if ($action==='save_knowledge_rule') {
                if($tab!=='inspection'||isset($_GET['report'])||isset($_GET['view']))throw new InvalidArgumentException('Open de inspectiewerkplek.');
                $current=$repository->load($actor,$buildingId);
                if($current['revision']!==$revision)throw new DomainException('Revisieconflict: open de inspectiewerkplek opnieuw.');
                $project=filter_var($_POST['knowledge_project']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $domain=$_POST['knowledge_domain']??null;$fields=$_POST['knowledge_rule']??null;
                if(!is_int($project)||!is_string($domain)||!is_array($fields))throw new InvalidArgumentException('Ongeldige kennisselectie.');
                require_once $src.'Maintenance/OfficeMaintenanceKnowledge.php';
                $service=$knowledgeService($db);
                if(!$service->canCreate($actor,$buildingId,$project,$domain))$respondError(403,'Kennis aanmaken niet toegestaan.');
                $id=$service->createRule($actor,$buildingId,$project,$domain,$fields);
                if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode(['knowledge_id'=>$id,'status'=>'draft','revision'=>$revision],JSON_THROW_ON_ERROR);exit;}
                header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'inspection','scenario_id'=>$scenarioId,'scope'=>$scope,'knowledge_project'=>$project,'knowledge_domain'=>$domain,'knowledge_created'=>'1']).'#mjop-knowledge',true,303);exit;
            }
            if ($action==='save_material_price_evidence') {
                if($tab!=='inspection'||isset($_GET['report'])||isset($_GET['view']))throw new InvalidArgumentException('Open de inspectiewerkplek.');
                $current=$repository->load($actor,$buildingId);
                if($current['revision']!==$revision)throw new DomainException('Revisieconflict: open de inspectiewerkplek opnieuw.');
                $project=filter_var($_POST['knowledge_project']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $domain=$_POST['knowledge_domain']??null;$token=$_POST['material_source_token']??null;
                if(!is_int($project)||$domain!=='construction'||!is_string($token))throw new InvalidArgumentException('Ongeldige materiaalprijsselectie.');
                require_once $src.'Maintenance/OfficeMaintenanceKnowledge.php';
                $service=$knowledgeService($db);
                if(!$service->canCreate($actor,$buildingId,$project,'construction'))$respondError(403,'Kennis aanmaken niet toegestaan.');
                $id=$service->createMaterialPriceEvidence($actor,$buildingId,$project,'construction',$token);
                if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode(['knowledge_id'=>$id,'status'=>'draft','revision'=>$revision,'price_kind'=>'cost'],JSON_THROW_ON_ERROR);exit;}
                header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'inspection','scenario_id'=>$scenarioId,'scope'=>$scope,
                    'knowledge_project'=>$project,'knowledge_domain'=>'construction','knowledge_price_created'=>'1']).'#mjop-knowledge',true,303);exit;
            }
            if ($action==='save_calc_recipe_evidence') {
                if($tab!=='inspection'||isset($_GET['report'])||isset($_GET['view']))throw new InvalidArgumentException('Open de inspectiewerkplek.');
                $current=$repository->load($actor,$buildingId);
                if($current['revision']!==$revision)throw new DomainException('Revisieconflict: open de inspectiewerkplek opnieuw.');
                $project=filter_var($_POST['knowledge_project']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $domain=$_POST['knowledge_domain']??null;$selector=$_POST['calc_reference']??null;$instance=$_POST['calc_recipe_id']??null;
                $recipeHash=$_POST['calc_recipe_hash']??null;$sourceHash=$_POST['calc_source_hash']??null;
                if(!is_int($project)||$domain!=='construction'||!is_string($selector)||!is_string($instance)
                    ||!is_string($recipeHash)||!is_string($sourceHash))throw new InvalidArgumentException('Ongeldige Calc-receptselectie.');
                require_once $src.'Maintenance/OfficeMaintenanceKnowledge.php';
                $service=$knowledgeService($db);
                if(!$service->canCreate($actor,$buildingId,$project,'construction'))$respondError(403,'Kennis aanmaken niet toegestaan.');
                $id=$service->createCalcRecipeEvidence($actor,$buildingId,$project,'construction',$selector,$instance,$recipeHash,$sourceHash);
                if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode(['knowledge_id'=>$id,'status'=>'draft','revision'=>$revision,'source_type'=>'approved_calc_recipe'],JSON_THROW_ON_ERROR);exit;}
                header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'inspection','scenario_id'=>$scenarioId,'scope'=>$scope,
                    'knowledge_project'=>$project,'knowledge_domain'=>'construction','knowledge_calc_created'=>'1','calc_browse'=>'1',
                    'calc_reference'=>$selector,'calc_recipe'=>$instance]).'#mjop-calc-recipe-evidence',true,303);exit;
            }
            if ($action === 'export_twinq') {
                // A download must never mutate the dossier or issue a report.
                // Keep the existing authenticated building ACL, CSRF and revision check.
                $current = $repository->load($actor, $buildingId);
                if ($current['revision'] !== $revision) {
                    throw new DomainException('Revisieconflict: het MJOP is inmiddels aangepast. Herlaad voordat je de Twinq-export maakt.');
                }
                require_once $src . 'Maintenance/OfficeMaintenanceTwinqExport.php';
                $bytes = \Brebo\Office\Maintenance\OfficeMaintenanceTwinqExport::render(
                    $current['dossier'], $_POST
                );
                header('Content-Type: application/xml; charset=utf-8');
                header('Content-Disposition: attachment; filename="CompanyControl-Twinq-gebouw-'
                    . $buildingId . '-rev-' . $revision . '.xml"');
                header('Content-Length: ' . strlen($bytes));
                echo $bytes;
                exit;
            }
            // The common report form posts only for managers. Preview/export
            // redirects are read-only and use the exact submitted selection.
            if (in_array($action, ['preview_html','preview_pdf','preview_csv'], true)) {
                header('Location: /office-test/onderhoud?' . http_build_query([
                    'building_id'=>$buildingId, 'tab'=>'reports', 'view'=>'report',
                    'format'=>substr($action, 8), 'scenario_id'=>$scenarioId, 'scope'=>$scope,
                ]), true, 303); exit;
            }
            if ($action === 'edit_report_text') {
                if($tab!=='reports')throw new InvalidArgumentException('Open de rapportwerkplek.');
                header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'reports','edit'=>'report-text','scenario_id'=>$scenarioId,'scope'=>$scope]),true,303);exit;
            }
            if(in_array($action,['preview_edited_html','preview_edited_pdf','issue_edited_report'],true)||str_starts_with($action,'suggest_report_text:')){
                if($tab!=='reports'||($_POST['form_complete']??null)!=='1'||isset($_GET['report'])||isset($_GET['view']))throw new InvalidArgumentException('Open de volledige rapporttekstredacteur.');
                $snapshot=$repository->preview($actor,$buildingId,$scenarioId,$scope);
                if($snapshot['revision']!==$revision)throw new DomainException('Revisieconflict: open de rapporttekstredacteur opnieuw.');
                $edit=['context'=>$_POST['report_text_context']??null,'chapters'=>OfficeMaintenanceReport::textChapters($_POST['report_text']??null),'reviewed'=>($_POST['report_text_reviewed']??null)==='1'];
                if(!is_string($edit['context'])||!hash_equals(OfficeMaintenanceReport::textContext($snapshot),$edit['context']))throw new DomainException('Revisieconflict: open de rapporttekstredacteur opnieuw.');
                $textEditor=['narrative'=>$snapshot['narrative'],'context'=>$edit['context'],'chapters'=>$edit['chapters'],'proposal'=>null];
                if(str_starts_with($action,'suggest_report_text:')){
                    $chapter=substr($action,strlen('suggest_report_text:'));
                    require_once $src.'Maintenance/OfficeMaintenanceReportTextAi.php';
                    $textEditor['proposal']=\Brebo\Office\Maintenance\OfficeMaintenanceReportTextAi::suggest($actor,$snapshot,$chapter,$edit['chapters'][$chapter]??'',($_POST['report_text_ai_confirm']??null)==='1');
                    $current=$repository->preview($actor,$buildingId,$scenarioId,$scope);
                    if(!$access->building($actor,$buildingId,true)||!hash_equals($edit['context'],OfficeMaintenanceReport::textContext($current)))$respondError(409,'De rapportbron is gewijzigd. Open de tekstredacteur opnieuw.');
                    if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode(['editor'=>$textEditor,'saved'=>false],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
                }else{
                $snapshot=OfficeMaintenanceReport::withText($snapshot,$edit);
                if($action==='issue_edited_report'){
                    $report=$repository->issue($actor,$buildingId,$revision,$scenarioId,$scope,$edit);
                    if($jsonRequested){header('Content-Type: application/json; charset=utf-8');echo json_encode(['report_id'=>$report,'revision'=>$revision],JSON_THROW_ON_ERROR);exit;}
                    header('Location: /office-test/onderhoud?'.http_build_query(['building_id'=>$buildingId,'tab'=>'reports','report'=>$report,'format'=>'html']),true,303);exit;
                }
                if($action==='preview_edited_pdf'){$bytes=OfficeMaintenanceReport::pdf($snapshot);header('Content-Type: application/pdf');header('Content-Disposition: attachment; filename="MJOP-concept-gebouw-'.$buildingId.'.pdf"');echo $bytes;}
                else{header('Content-Type: text/html; charset=utf-8');echo OfficeMaintenanceReport::html($snapshot);}
                exit;
                }
            }
            if ($action === 'issue_report') {
                $report = $repository->issue($actor, $buildingId, $revision, $scenarioId, $scope);
                if ($jsonRequested) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['report_id'=>$report,'revision'=>$revision], JSON_THROW_ON_ERROR); exit;
                }
                header('Location: /office-test/onderhoud?' . http_build_query(['building_id'=>$buildingId,'tab'=>'reports','report'=>$report,'format'=>'html']), true, 303); exit;
            }
            if ($textEditor!==null) { /* render unsaved text proposal */ }
            elseif ($action === 'restore_revision') {
                $restore = filter_var($_POST['source_revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
                if (!is_int($restore)) throw new InvalidArgumentException('Kies een historische revisie.');
                $revision = $repository->restore($actor, $buildingId, $restore, $revision);
            } else {
                $state = $repository->load($actor, $buildingId);
                if ($state['revision'] !== $revision) throw new DomainException('Revisieconflict: het dossier is inmiddels gewijzigd. Herlaad voordat wijzigingen worden opgeslagen.');
                if ($action === 'save_scenario') {
                    $expected = filter_var($_POST['expected_override_count'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0]]);
                    if ($expected !== count($state['dossier']['measures']) || !is_array($_POST['entity']['measure_overrides'] ?? [])
                        || count($_POST['entity']['measure_overrides'] ?? []) !== $expected) {
                        throw new InvalidArgumentException('De scenarioregels zijn onvolledig ontvangen. Herlaad het formulier.');
                    }
                }
                $dossier = OfficeMaintenanceActions::apply($state['dossier'], $_POST);
                $revision = $repository->save($actor, $buildingId, $dossier, $revision, $action);
                if($action==='save_optimization'){$newScenario=end($dossier['scenarios']);$scenarioId=$newScenario['id'];$tab='planning';}
                if($action==='save_year_advice')$tab='planning';
                $partCollections=['save_element'=>'elements','save_defect'=>'defects','save_measure'=>'measures'];
                if(isset($partCollections[$action])){
                    $items=$dossier[$partCollections[$action]];
                    $savedId=$_POST['entity']['id']??'';
                    $saved=$savedId===''?end($items):null;
                    if($savedId!=='')foreach($items as $item)if($item['id']===$savedId){$saved=$item;break;}
                    if(is_array($saved)){
                        $part=$action==='save_element'?$saved['id']:$saved['element_id'];
                        if(!$jsonRequested&&in_array($tab,['inspection','defects','measures'],true)){
                            $tab=match($action){'save_element'=>'inspection','save_defect'=>'defects','save_measure'=>'measures'};
                            if($action==='save_element'&&($_POST['next_step']??null)==='defects'){
                                $tab='inspection';$inspectionNext=['edit'=>'new-defect:'.$part];
                            }elseif($action==='save_defect'&&($_POST['next_step']??null)==='measures'){
                                $tab='inspection';$inspectionNext=['edit'=>'new-measure-for-defect:'.$saved['id']];
                            }
                        }
                    }
                }
                if(!in_array($part,array_column($dossier['elements'],'id'),true))$part='';
            }
            if($textEditor===null){
                if ($jsonRequested) {
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['saved'=>true,'revision'=>$revision], JSON_THROW_ON_ERROR); exit;
                }
                $next=is_array($inspectionNext??null)&&$part!==''?$inspectionNext:[];
                $anchor=$next!==[]?'#mjop-inspection-workspace':'';
                header('Location: /office-test/onderhoud?' . http_build_query(['building_id'=>$buildingId,'tab'=>$tab,'scenario_id'=>$scenarioId,'scope'=>$scope,'saved'=>'1','part'=>$part]+$next).$anchor, true, 303); exit;
            }
        } catch (InvalidArgumentException|DomainException $e) {
            $status = str_starts_with($e->getMessage(), 'Revisieconflict') ? 409 : 422;
            if ($jsonRequested) $respondError($status, $e->getMessage());
            http_response_code($status);
            $error = $e->getMessage();
        }
    }
    $state = $repository->load($actor, $buildingId);
    if ($photoProposal !== null && ($state['revision'] !== $photoProposal['source']['revision'] || $access->building($actor,$buildingId,true)===null)) {
        $respondError(409,'De dossiercontext is gewijzigd. Vraag de fotoanalyse opnieuw aan.');
    }
    if (isset($_GET['report']) || ($_GET['view'] ?? '') === 'report') {
        if ($method !== 'GET') $respondError(405, 'Open het rapport opnieuw.');
        require_once $src . 'Maintenance/OfficeMaintenanceReport.php';
        if (isset($_GET['report']) && !is_string($_GET['report'])) $respondError(400, 'Ongeldig rapport.');
        $format = $_GET['format'] ?? 'html';
        if($format==='pdf'&&isset($_GET['report'])){
            $bytes=$repository->reportPdf($actor,$buildingId,$_GET['report']);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="'.$_GET['report'].'.pdf"');
            header('Content-Length: '.strlen($bytes));
            echo $bytes;
            exit;
        }
        $snapshot = isset($_GET['report']) ? $repository->report($actor, $buildingId, $_GET['report']) : $repository->preview($actor, $buildingId, $scenarioId, $scope);
        if ($format === 'pdf') {
            $bytes = OfficeMaintenanceReport::pdf($snapshot);
            header('Content-Type: application/pdf');
            header('Content-Disposition: attachment; filename="' . ($snapshot['report_id'] ?: 'MJOP-concept-gebouw-' . $buildingId) . '.pdf"');
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
        } elseif ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="MJOP-planning-' . $buildingId . '.csv"');
            $stream = fopen('php://output', 'wb');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['Jaar','Maatregel','Bouwdeel','Raming prijspeil EUR','Geïndexeerde raming EUR','Scenario','Revisie','Afronding EUR','Basis vóór factoren EUR','Gecombineerde factor','Toegepaste factoren','Ramingsbron','Prijspeiljaar','Btw inbegrepen','Na factoren excl. btw EUR'], ';', '"', '');
            $rounding=(int)($snapshot['dossier']['settings']['estimate_rounding_euros']??100);
            $estimate=static fn(int $amount):string=>number_format(round($amount/(100*$rounding),0,PHP_ROUND_HALF_UP)*$rounding,0,',','');
            $measures=array_column($snapshot['dossier']['measures'],null,'id');
            foreach ($snapshot['plan']['occurrences'] as $row) {
                $safe = static fn(mixed $v): string => preg_match('/^[\s]*[=+@\-]/u', (string)$v) ? "'" . (string)$v : (string)$v;
                fputcsv($stream, array_map($safe, [$row['year'],$row['description'],$row['element_id'],$estimate($row['base_cents']),$estimate($row['total_cents']),$snapshot['plan']['scenario']['name'],$snapshot['revision'],$rounding,isset($row['base_before_factors_cents'])?$estimate($row['base_before_factors_cents']):'Niet vastgelegd',number_format((float)($row['combined_cost_factor']??($row['cost_factor_bps']??10000)/10000),4,',',''),implode(' · ',array_column($row['applied_cost_factors']??[],'name')),$measures[$row['measure_id']]['source']??'',$snapshot['dossier']['settings']['price_year'],($snapshot['dossier']['settings']['include_vat']?'Ja':'Nee'),$estimate($row['base_ex_vat_cents'])]), ';', '"', '');
            }
            fclose($stream);
        } elseif ($format === 'html') {
            header('Content-Type: text/html; charset=utf-8');
            echo OfficeMaintenanceReport::html($snapshot);
        } else $respondError(400, 'Onbekend rapportformaat.');
        exit;
    }
    $context = [
        'building'=>$building,'dossier'=>$state['dossier'],'revision'=>$state['revision'],
        'can_manage'=>$canManage && $csrf !== '', 'csrf'=>$csrf, 'tab'=>$tab, 'scenario_id'=>$scenarioId, 'scope'=>$scope,
        'plan'=>OfficeMaintenancePlan::build($state['dossier'], $scenarioId, $scope),
        'comparison'=>OfficeMaintenancePlan::compare($state['dossier'], $scope),
        'photo_ai_enabled'=>\Brebo\Office\Maintenance\OfficeMaintenanceAi::available() && $canManage && $csrf !== '',
        'photo_proposal'=>$photoProposal,
        'source_elements'=>[], 'zones'=>[], 'photos'=>[], 'reports'=>$repository->reports($actor,$buildingId),
        'history'=>$repository->history($actor,$buildingId), 'error'=>$error, 'notice'=>$notice,
        'pdf_archive_enabled'=>\Brebo\Office\Maintenance\OfficeMaintenanceReportArchive::enabled(),
        'approval_enabled'=>$approvalService!==null&&$approvalService->canRead($actor,$buildingId),
        'approval_context'=>$approvalContext,
        'cluster_candidate'=>is_string($_GET['cluster_candidate']??null)&&preg_match('/^[a-f0-9]{24}$/D',$_GET['cluster_candidate'])?$_GET['cluster_candidate']:'',
        'part'=>in_array($part,array_column($state['dossier']['elements'],'id'),true)?$part:'',
        'edit'=>is_string($_GET['edit'] ?? null) ? $_GET['edit'] : '',
        'submitted'=>$method === 'POST' && $error !== '' ? $_POST : [],
    ];
    if(($method==='GET'||$error!=='')&&$context['can_manage']&&!$jsonRequested
        &&!isset($_GET['view'])&&!isset($_GET['report'])&&in_array($tab,['inspection','defects','measures'],true)){
        $context['reference_library']=['available'=>false,'message'=>'Bronbibliotheken nog niet privé geactiveerd. Handmatige registratie blijft beschikbaar.'];
        if(getenv('OFFICE_TEST_MJOP_REFERENCE_ENABLED')==='enabled'){
            require_once $src.'Maintenance/OfficeMaintenanceReferenceLibrary.php';
            try{
                $library=\Brebo\Office\Maintenance\OfficeMaintenanceReferenceLibrary::load((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
                // Minimal navigation metadata, after building and manage authorization.
                $context['reference_parts']=array_values(array_map(static fn(array $row):array=>['code'=>$row['code'],'description'=>$row['description']],$library['parts']));
                $context['reference_library']=null;
                if($method==='GET'){
                    $query=$_GET;$referenceTab=$tab;$edit=$context['edit'];
                    $newContext=false;
                    if($tab==='inspection'&&preg_match('/^(new-defect|new-measure|new-measure-for-defect):(.+)$/D',$edit,$m)){
                        $referenceTab=$m[1]==='new-defect'?'defects':'measures';
                        $newContext=true;$query=[];
                        if($m[1]==='new-measure-for-defect'){
                            foreach($state['dossier']['defects'] as $row)if($row['id']===$m[2]){
                                $query=['reference_element'=>$row['element_id'],'reference_defect'=>$row['id']];break;
                            }
                        }else $query=['reference_element'=>$m[2]];
                    }
                    if($edit===''||$newContext){
                        if($referenceTab!=='inspection'&&!array_key_exists('reference_element',$query))
                            $query['reference_element']=$context['part']!==''?$context['part']:($state['dossier']['elements'][0]['id']??'');
                        $context['reference_library']=\Brebo\Office\Maintenance\OfficeMaintenanceReferenceLibrary::workspace($library,$state['dossier'],$referenceTab,$query);
                        $context['reference_defaults']=$context['reference_library']['draft'];
                    }
                }
            }catch(Throwable $e){
                error_log('MJOP reference library: '.get_class($e));
                $context['reference_library']=['available'=>false,'message'=>'Bronbibliotheek of selectie niet beschikbaar. Controleer de private import en kies opnieuw.'];
            }
        }
    }
    if($tab==='reports'&&$canManage&&$csrf!==''&&($textEditor!==null||($method==='GET'&&($context['edit']??'')==='report-text'))){
        require_once $src.'Maintenance/OfficeMaintenanceReportTextAi.php';
        $snapshot=$repository->preview($actor,$buildingId,$scenarioId,$scope);
        $freshContext=OfficeMaintenanceReport::textContext($snapshot);
        if($textEditor!==null&&!hash_equals($textEditor['context'],$freshContext))$respondError(409,'De rapportbron is gewijzigd. Open de tekstredacteur opnieuw.');
        $context['report_text_editor']=$textEditor??['narrative'=>$snapshot['narrative'],'context'=>$freshContext,'chapters'=>array_fill_keys(array_keys(OfficeMaintenanceReport::TEXT_CHAPTERS),'')];
        $context['report_text_ai_enabled']=\Brebo\Office\Maintenance\OfficeMaintenanceReportTextAi::available();
    }
    // Rebuild only the authorized authoring context after a recoverable validation error.
    // Never rebase a stale submission or select an advice source from an authoring POST.
    $retryKnowledge=$method==='POST' && in_array(($action??null),['save_knowledge_rule','save_material_price_evidence','save_calc_recipe_evidence'],true)
        && ($status??null)===422 && $error!=='' && $state['revision']===$revision
        && !isset($_GET['report']) && !isset($_GET['view']);
    if ($tab==='inspection' && ($method==='GET'||$retryKnowledge)) {
        require_once $src . 'Maintenance/OfficeMaintenanceKnowledge.php';
        try {
            $knowledgeQuery=$retryKnowledge
                ? ['knowledge_project'=>$_POST['knowledge_project']??'', 'knowledge_domain'=>$_POST['knowledge_domain']??'inspection',
                    'material_browse'=>'1','material_source'=>$_POST['material_source_token']??'',
                    'calc_browse'=>'1','calc_reference'=>$_POST['calc_reference']??'','calc_recipe'=>$_POST['calc_recipe_id']??'']
                : $_GET;
            $target=null;
            if ($method==='GET' && $canManage && $csrf!=='' && preg_match('/^new-measure(?:-for-defect)?:/D',$context['edit'])) {
                require_once $src . 'Maintenance/OfficeMaintenanceAdvice.php';
                try { $target=\Brebo\Office\Maintenance\OfficeMaintenanceAdvice::target($state['dossier'],$context['edit']); }
                catch (DomainException $e) { /* No suggestions for missing inspection targets. */ }
            }
            $context['knowledge_workspace']=($knowledgeService($db))->workspace($actor,$buildingId,$knowledgeQuery,$target);
            $context['knowledge_workspace']['suggesting']=$target!==null;
            if ($target!==null && isset($library) && ($context['reference_library']['available']??false)
                && ($context['knowledge_workspace']['can_create']??false)) {
                $context['knowledge_workspace']['activities']=\Brebo\Office\Maintenance\OfficeMaintenanceReferenceLibrary::knowledgeActivities(
                    $library,$target[0],$_GET['knowledge_activity']??'');
            }
            $context['knowledge_workspace']['created']=$method==='GET' && ($_GET['knowledge_created']??null)==='1';
            $context['knowledge_workspace']['retry']=$retryKnowledge && ($context['knowledge_workspace']['can_create']??false);
            $selected=$context['knowledge_workspace']['selected']??null;
            if ($method==='GET' && $canManage && $csrf!=='' && is_array($selected) && preg_match('/^new-measure(?:-for-defect)?:/D',$context['edit'])) {
                require_once $src . 'Maintenance/OfficeMaintenanceAdvice.php';
                try {
                    $context['maintenance_advice']=\Brebo\Office\Maintenance\OfficeMaintenanceAdvice::preview($state['dossier'],$selected,$context['edit'],$_GET,(int)date('Y'));
                    if ($method==='GET' && ($_GET['advice_takeover']??null)==='1') {
                        if (($_GET['advice_revision']??null)!==(string)$state['revision']) throw new DomainException('Dossier gewijzigd. Bereken het conceptadvies opnieuw.');
                        $context['advice_draft_fields']=\Brebo\Office\Maintenance\OfficeMaintenanceAdvice::draftFields(
                            $context['maintenance_advice'],(int)$state['dossier']['settings']['start_year'],(int)date('Y'));
                    }
                } catch (DomainException $e) {
                    $context['maintenance_advice']=['available'=>false,'message'=>$e->getMessage()];
                }
            }
        } catch (DomainException $e) {
            $respondError(404,'Kennisselectie niet toegankelijk.');
        } catch (Throwable $e) {
            // Optional knowledge must not disable the existing inspection workflow.
            error_log('Maintenance knowledge: '.get_class($e).' '.$e->getCode());
            $context['knowledge_workspace']=['enabled'=>true,'projects'=>[],'error'=>'Kennisbibliotheek tijdelijk niet beschikbaar.'];
        }
    }
    foreach (['source_elements'=>['office_building_elements','id,element_code,description,classification_code,quantity,unit'], 'zones'=>['office_building_zones','id,zone_name']] as $key=>[$table,$columns]) {
        try {
            $q = $db->prepare('SELECT ' . $columns . ' FROM ' . $table . ' WHERE building_id=? ORDER BY id');
            $q->execute([$buildingId]);
            $context[$key] = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if (!in_array((string)$e->getCode(), ['42S02','HY000'], true)) throw $e;
        }
    }
    try {
        $q = $db->prepare("SELECT DISTINCT d.id,d.title,d.original_filename AS filename FROM office_documents d
            JOIN office_document_contexts c ON c.document_id=d.id
            WHERE c.context_type='building' AND c.context_id=? AND d.lifecycle_status='active'
            AND d.mime_type IN ('image/jpeg','image/png')
            AND NOT EXISTS (SELECT 1 FROM office_document_contexts other WHERE other.document_id=d.id
                AND NOT (other.context_type='building' AND other.context_id=?)) ORDER BY d.id DESC LIMIT 500");
        $q->execute([(string)$buildingId,(string)$buildingId]);
        $context['photos'] = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        if (!in_array((string)$e->getCode(), ['42S02','42S22','HY000'], true)) throw $e;
    }
    if ($jsonRequested || ($_GET['view'] ?? '') === 'data') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    } else {
        require_once $src . 'Maintenance/OfficeMaintenanceView.php';
        header('Content-Type: text/html; charset=utf-8');
        echo OfficeMaintenanceView::render($context);
    }
} catch (InvalidArgumentException $e) {
    $respondError(422, $e->getMessage());
} catch (DomainException $e) {
    $respondError(404, $e->getMessage());
} catch (Throwable $e) {
    error_log('Office maintenance: ' . get_class($e) . ' ' . $e->getCode());
    $respondError(503, 'Onderhoudsregistratie is tijdelijk niet beschikbaar. Gegevens zijn niet overschreven.');
}
