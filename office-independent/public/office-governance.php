<?php
declare(strict_types=1);

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$paths=['/office-test/kwaliteit'=>'quality','/office-test/risicos'=>'risk','/office-test/inkoop'=>'procurement'];
$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
$module=is_string($path) ? ($paths[$path]??null) : null;
if ($module===null || getenv('OFFICE_BASE_PATH')!=='/office-test'
    || getenv('OFFICE_TEST_GOVERNANCE_ENABLED')!=='enabled'
    || getenv('OFFICE_TEST_GOVERNANCE_SCHEMA_VERIFIED')!=='enabled') {
    http_response_code(404);exit('Onderdeel niet beschikbaar.');
}
if (getenv('OFFICE_CRM_SESSION_MODE')!=='enabled') {http_response_code(503);exit('Sessievoorziening niet beschikbaar.');}
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {header('Allow: GET, POST');http_response_code(405);exit;}
$host=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($host)||$host===''||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))
    ||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') {http_response_code(403);exit;}
$photosEnabled=$module==='quality' && getenv('OFFICE_TEST_RESTPOINT_PHOTOS_SCHEMA_VERIFIED')==='enabled';
$markersEnabled=$photosEnabled && getenv('OFFICE_TEST_RESTPOINT_MARKERS_SCHEMA_VERIFIED')==='enabled';
$drawingsEnabled=$markersEnabled && getenv('OFFICE_TEST_RESTPOINT_PDF_ENABLED')==='enabled';
$photoUpload=$photosEnabled && $method==='POST' && ($_GET['action']??null)==='upload_restpoint_photo';
if ($method==='POST' && (!hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??''))
    || (int)($_SERVER['CONTENT_LENGTH']??0)>($photoUpload?26*1024*1024:65536))) {http_response_code(403);exit;}
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $f) require_once dirname(__DIR__).'/src/Intake/'.$f;
    require_once dirname(__DIR__).'/src/Governance/bootstrap.php';
    require_once dirname(__DIR__).'/src/Governance/OfficeGovernanceCsrf.php';
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if ($operator===null) {
        if ($method==='POST') {http_response_code(401);exit('Sessie verlopen.');}
        header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302);exit;
    }
    $store=new \Brebo\Office\Governance\Infrastructure\PdoOfficeGovernanceStore($db);
    $locationReady=getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED')==='enabled';
    $roomsReady=$locationReady && getenv('OFFICE_TEST_BUILDING_DWELLING_ROOMS_SCHEMA_VERIFIED')==='enabled';
    $locationValidator=static function(int $project,int $building,int $dwelling,int $room)use($db,$locationReady,$roomsReady):bool {
        if (!$locationReady || ($room>0&&!$roomsReady)) return false;
        $q=$db->prepare('SELECT d.id FROM office_building_dwellings d JOIN office_project_buildings pb ON pb.building_id=d.building_id WHERE pb.project_id=? AND d.building_id=? AND d.id=? AND d.active=1');
        $q->execute([$project,$building,$dwelling]);
        if (!$q->fetchColumn()) return false;
        if ($room===0) return true;
        $q=$db->prepare('SELECT id FROM office_building_dwelling_rooms WHERE id=? AND dwelling_id=? AND active=1');
        $q->execute([$room,$dwelling]);
        return (bool)$q->fetchColumn();
    };
    $service=new \Brebo\Office\Governance\OfficeGovernanceService($store,$locationValidator);
    $contexts=$store->contexts($operator->operatorId,$module);
// A project link may carry only project_id; resolve the building only when unambiguous.
$requestedProject=filter_var(($_GET['project_id']??null),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$requestedBuilding=filter_var(($_GET['building_id']??null),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if($method==='GET' && is_int($requestedProject) && !isset($_GET['building_id'])) {
    $matching=array_values(array_filter($contexts,static fn(array $c):bool=>(int)$c['project_id']===$requestedProject));
    if(count($matching)===1) $_GET['building_id']=(string)$matching[0]['building_id'];
}

    if ($contexts===[]) {http_response_code(403);exit('Geen toegang tot dit onderdeel.');}
    $input=$method==='POST'?$_POST:$_GET;
    $project=filter_var($input['project_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $building=filter_var($input['building_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ((isset($input['project_id'])&&!is_int($project)) || (isset($input['building_id'])&&!is_int($building))) throw new InvalidArgumentException('Selecteer een project en gebouw.');
    if (is_int($project)) {
        $contexts=array_values(array_filter($contexts,static fn(array $c):bool=>(int)$c['project_id']===$project));
        if ($contexts===[]) throw new OutOfBoundsException('Project niet gevonden.');
    }
    if (is_int($building)&&!is_int($project)) throw new InvalidArgumentException('Project ontbreekt.');
    $photoService=null;
    if ($photosEnabled) {
        foreach (['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeProjectDocumentService'] as $f) require_once dirname(__DIR__).'/src/Documents/'.$f.'.php';
        require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
        require_once dirname(__DIR__).'/src/Governance/Infrastructure/OfficeRestpointPhotoService.php';
        $documents=new \Brebo\Office\Documents\OfficeProjectDocumentService($db,new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT')),new \Brebo\Office\Documents\OfficeDocumentRegistry($db),new \Brebo\Office\Project\OfficeNativeProjectAccess($db));
        $photoService=new \Brebo\Office\Governance\Infrastructure\OfficeRestpointPhotoService($db,$store,$documents);
    }
    $markerRepo=null;
    if ($markersEnabled) {
        require_once dirname(__DIR__).'/src/Governance/Infrastructure/OfficeRestpointDocumentResolver.php';
        require_once dirname(__DIR__).'/src/Governance/Infrastructure/OfficeRestpointMarkerRepository.php';
        $pdf=null;
        if ($drawingsEnabled) {
            require_once dirname(__DIR__).'/src/Governance/Infrastructure/OfficeRestpointPdfRenderer.php';
            $pdf=new \Brebo\Office\Governance\Infrastructure\OfficeRestpointPdfRenderer();
        }
        $resolver=new \Brebo\Office\Governance\Infrastructure\OfficeRestpointDocumentResolver($db,$documents,$pdf);
        $markerRepo=new \Brebo\Office\Governance\Infrastructure\OfficeRestpointMarkerRepository($db,$store,\Closure::fromCallable($resolver));
    }
    $records=[];$record=null;$csrf='';$canWrite=false;$choices=[];
    $stockReady=false;$stockList=null;$stockReview=null;$stockNotice='';$stockPage=0;
    $stockAction=in_array($_POST['action']??null,['approve_stock_order','issue_stock_order','confirm_stock_delivery'],true);
    if($module==='procurement'&&getenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED')==='enabled'){
        require_once dirname(__DIR__).'/src/WorkingBudget/StockPurchaseControl.php';
        require_once dirname(__DIR__).'/src/WorkingBudget/PurchaseOrderIssueService.php';
        require_once dirname(__DIR__).'/src/Resources/OfficeStockWorkspace.php';
        if(\Brebo\Office\WorkingBudget\StockPurchaseControl::enabled()){
            try{\Brebo\Office\Resources\OfficeStockWorkspace::verifySchema($db);$stockReady=true;}
            catch(Throwable $error){$stockNotice='Materiaalbestelbonnen: voorraadschema niet geverifieerd.';}
        }
    }
    if($stockAction&&!$stockReady){http_response_code(403);exit('Materiaalbestelbonnen niet vrijgegeven.');}
    if (is_int($project)&&is_int($building)) {
        $records=$service->read($operator->operatorId,$module,$project,$building);
        $choices=$store->choices($operator->operatorId,$module,$project,$building);
        if ($module==='quality' && $locationReady) {
            $q=$db->prepare('SELECT id,dwelling_code,house_number FROM office_building_dwellings WHERE building_id=? AND active=1 ORDER BY dwelling_code,id');
            $q->execute([$building]);
            $choices['dwelling_id']=[];
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $d) $choices['dwelling_id'][]=['id'=>$d['id'],'label'=>$d['dwelling_code'].' · '.$d['house_number']];
            if ($roomsReady) {
                $q=$db->prepare('SELECT r.id,r.room_name,r.room_code,d.dwelling_code FROM office_building_dwelling_rooms r JOIN office_building_dwellings d ON d.id=r.dwelling_id WHERE d.building_id=? AND d.active=1 AND r.active=1 ORDER BY d.dwelling_code,r.room_code');
                $q->execute([$building]);
                $choices['room_id']=[];
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $room) $choices['room_id'][]=['id'=>$room['id'],'label'=>$room['dwelling_code'].' · '.$room['room_code'].' · '.$room['room_name']];
            }
        }
        $canWrite=$store->allowed($operator->operatorId,$module,'write',$project,$building);
        $secret=getenv('OFFICE_TEST_GOVERNANCE_CSRF_SECRET');
        if ($canWrite) {
            if (!is_string($secret)||strlen($secret)<32) throw new RuntimeException('Security configuration missing');
            $csrf=\Brebo\Office\Governance\OfficeGovernanceCsrf::token($operator->sessionId,$module,$project,$building,$secret,time());
        }
        if ($method==='POST') {
            if (!$canWrite || !\Brebo\Office\Governance\OfficeGovernanceCsrf::verify($_POST['csrf']??null,$operator->sessionId,$module,$project,$building,$secret,time())) {http_response_code(403);exit('Ongeldige formulierbeveiliging.');}
            if($stockAction){
                $orderId=filter_var($_POST['stock_order_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $actor=filter_var($operator->operatorId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $hash=($_POST['action']==='confirm_stock_delivery'?($_POST['delivery_order_hash']??null):($_POST['reviewed_hash']??null));$evidence=$_POST['stock_evidence']??null;
                if(!is_int($orderId)||!is_int($actor)||!is_string($hash)||!is_string($evidence))throw new InvalidArgumentException('Ongeldige beoordeling.');
                if($_POST['action']==='approve_stock_order'){
                    \Brebo\Office\WorkingBudget\StockPurchaseControl::approve($db,$project,$orderId,$actor,$evidence,$hash);
                }elseif($_POST['action']==='confirm_stock_delivery'){
                    $open=\Brebo\Office\Resources\OfficeStockWorkspace::integer($_POST['delivery_open']??null,true);
                    $revision=\Brebo\Office\Resources\OfficeStockWorkspace::integer($_POST['delivery_revision']??null);
                    $operation=$_POST['delivery_operation']??null;$date=$_POST['delivery_date']??null;
                    if(!in_array($operation,['confirm','revoke'],true)||!is_string($date)
                        ||($operation==='confirm'&&$date==='')||($operation==='revoke'&&$date!==''))
                        throw new InvalidArgumentException('Kies een bevestigde leverdatum of maak de datum onbekend.');
                    \Brebo\Office\WorkingBudget\StockPurchaseControl::confirmDelivery($db,$project,$orderId,$actor,$open,$revision,
                        $operation==='revoke'?null:$date,$evidence,$hash);
                }else{
                    require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
                    $access=new \Brebo\Office\Project\OfficeNativeProjectAccess($db);
                    $issue=new \Brebo\Office\WorkingBudget\PurchaseOrderIssueService($db,
                        static fn(int $p,int $a,string $action):bool=>$action==='issue_purchase_order'&&$access->canManage($a,$p));
                    $issue->issue($project,$orderId,$actor,$evidence,$hash);
                }
                header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'stock_order'=>$orderId]),true,303);exit;
            }
            if ((($_POST['action']??null)==='save_drawing_marker' && !$drawingsEnabled)
                || (($_POST['action']??null)==='save_photo_marker' && !$markersEnabled)) {
                throw new DomainException('Markering niet vrijgegeven.');
            }
            $markerAction=$_POST['marker_operation']??'create';
            $markerId=null;$markerRevision=0;
            if (in_array($_POST['action']??null,['save_drawing_marker','save_photo_marker'],true)) {
                if (!in_array($markerAction,['create','move','remove'],true)) throw new InvalidArgumentException('Ongeldige actie.');
                if ($markerAction!=='create') {
                    $markerId=filter_var($_POST['marker_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    $markerRevision=filter_var($_POST['marker_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if (!$markerId || !$markerRevision) throw new InvalidArgumentException('Ongeldige revisie.');
                }
            }
            if ($drawingsEnabled && ($_POST['action']??null)==='save_drawing_marker') {
                $v=[];
                foreach (['restpoint_id','document_id','page','x','y'] as $key) {
                    $v[$key]=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>in_array($key,['x','y'],true)?0:1]]);
                    if (!is_int($v[$key])) throw new InvalidArgumentException('Ongeldige markering.');
                }
                try {
                    $file=$documents->authorizedDownload((int)$operator->operatorId,$project,$v['document_id']);
                } catch (RuntimeException $error) {
                    if (in_array($error->getMessage(),['project_access_denied','document_not_found','additional_context_authorization_required'],true)) throw new DomainException('Tekening niet toegankelijk.');
                    throw $error;
                }
                if ($file['mime_type']!=='application/pdf') throw new DomainException('Geen PDF.');
                $markerRepo->save($operator->operatorId,$project,$building,$v['restpoint_id'],$v['document_id'],$v['page'],$v['x'],$v['y'],$markerId,$markerRevision,$markerAction!=='remove');
                header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$v['restpoint_id'],'drawing'=>$v['document_id'],'page'=>$v['page']]),true,303);exit;
            }
            if ($markersEnabled && ($_POST['action']??null)==='save_photo_marker') {
                $v=[];
                foreach (['restpoint_id','document_id','x','y'] as $key) {
                    $v[$key]=filter_var($_POST[$key]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>in_array($key,['x','y'],true)?0:1]]);
                    if (!is_int($v[$key])) throw new InvalidArgumentException('Ongeldige markering.');
                }
                $linked=$photoService->listing($operator->operatorId,$project,$building,$v['restpoint_id']);
                if (!in_array($v['document_id'],array_map(static fn(array $p):int=>(int)$p['document_id'],$linked),true)) throw new DomainException('Foto niet gekoppeld.');
                $markerRepo->save($operator->operatorId,$project,$building,$v['restpoint_id'],$v['document_id'],1,$v['x'],$v['y'],$markerId,$markerRevision,$markerAction!=='remove');
                header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$v['restpoint_id'],'mark_photo'=>$v['document_id']]),true,303);exit;
            }
            if ($photoUpload) {
                $rid=filter_var($_POST['restpoint_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $files=array_values(array_filter([$_FILES['camera_photo']??[],$_FILES['existing_photo']??[]],static fn(array $f):bool=>($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE));
                if (!is_int($rid)||count($files)!==1||!is_string($_POST['photo_role']??null)) throw new InvalidArgumentException('Selecteer één foto.');
                $photoService->upload($operator->operatorId,$project,$building,$rid,$_POST['photo_role'],$files[0]);
                header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$rid]),true,303);exit;
            }
            if ($module==='procurement') {
                $price=$_POST['unit_price_euros']??null;
                if (!is_string($price)||!preg_match('/^([0-9]{1,8})(?:[.,]([0-9]{1,2}))?$/D',trim($price),$money)) throw new InvalidArgumentException('Ongeldige prijs.');
                $_POST['unit_price_cents']=(int)$money[1]*100+(int)str_pad($money[2]??'',2,'0');
            }
            $saved=$service->save($operator->operatorId,$module,$_POST);
            header('Location: '.$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$saved['id']]),true,303);exit;
        }
        if($stockReady){
            $actor=filter_var($operator->operatorId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $stockPage=filter_var($_GET['stock_page']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>10000]]);
            if(!is_int($actor)||!is_int($stockPage))throw new InvalidArgumentException('Ongeldige materiaalorderselectie.');
            try{
                $stockList=\Brebo\Office\WorkingBudget\StockPurchaseControl::listing($db,$project,$actor,$stockPage);
                if(isset($_GET['stock_order'])){
                    $id=filter_var($_GET['stock_order'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if(!is_int($id))throw new InvalidArgumentException('Ongeldige materiaalorder.');
                    $stockReview=\Brebo\Office\WorkingBudget\StockPurchaseControl::review($db,$project,$id,$actor);
                }
            }catch(DomainException $error){
                $stockNotice='Materiaalbestelbon niet beschikbaar voor deze scope of bron niet actueel. Controleer de bestaande registratie.';
            }
        }
        if (isset($_GET['id'])) {
            $id=filter_var($_GET['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!is_int($id)) throw new InvalidArgumentException('Ongeldig dossier.');
            foreach ($records as $r) if ((int)$r['id']===$id) $record=$r;
            if ($record===null) throw new OutOfBoundsException('Dossier niet gevonden.');
        }
        $photos=[];
        if ($photosEnabled && ($record['payload']['record_kind']??'')==='restpunt') {
            $photos=$photoService->listing($operator->operatorId,$project,$building,(int)$record['id']);
            if (isset($_GET['photo'])) {
                $photo=filter_var($_GET['photo'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$photo || !in_array($photo,array_map(static fn(array $p):int=>(int)$p['document_id'],$photos),true)) throw new OutOfBoundsException('Foto niet gevonden.');
                $file=$documents->authorizedDownload((int)$operator->operatorId,$project,$photo);
                if (!in_array($file['mime_type'],['image/jpeg','image/png'],true)) throw new OutOfBoundsException('Foto niet gevonden.');
                header('Content-Type: '.$file['mime_type']);
                header('Content-Disposition: inline');
                readfile($file['path']);exit;
            }
            $drawings=[];
            if ($drawingsEnabled) {
                $q=$db->prepare("SELECT DISTINCT d.id,d.title FROM office_documents d JOIN office_document_contexts c ON c.document_id=d.id WHERE c.context_type='project' AND c.context_id=? AND d.mime_type='application/pdf' AND d.lifecycle_status='active' ORDER BY d.title,d.id");
                $q->execute([(string)$project]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $drawing) {
                    try {
                        $documents->authorizedDownload((int)$operator->operatorId,$project,(int)$drawing['id']);
                        $drawings[]=$drawing;
                    } catch (RuntimeException $exception) { continue; }
                }
            }
            $selectedDrawing=null;$drawingMarkers=[];$drawingPage=1;
            if ($drawingsEnabled && isset($_GET['drawing'])) {
                $selectedDrawing=filter_var($_GET['drawing'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                $drawingPage=filter_var($_GET['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000]]);
                if (!$selectedDrawing || !$drawingPage || !in_array($selectedDrawing,array_map(static fn(array $d):int=>(int)$d['id'],$drawings),true)) throw new OutOfBoundsException('Tekening niet gevonden.');
                if (($_GET['render']??null)==='1') {
                    $file=$documents->authorizedDownload((int)$operator->operatorId,$project,$selectedDrawing);
                    $bytes=$pdf->render($file['path'],$drawingPage);
                    header('Content-Type: image/png');header('Content-Disposition: inline');echo $bytes;exit;
                }
                $drawingMarkers=$markerRepo->listing($operator->operatorId,$project,$building,$selectedDrawing,$drawingPage);
            }
            $selectedPhoto=null;$photoMarkers=[];
            if ($markersEnabled && isset($_GET['mark_photo'])) {
                $selectedPhoto=filter_var($_GET['mark_photo'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if (!$selectedPhoto || !in_array($selectedPhoto,array_map(static fn(array $p):int=>(int)$p['document_id'],$photos),true)) throw new OutOfBoundsException('Foto niet gevonden.');
                $photoMarkers=$markerRepo->listing($operator->operatorId,$project,$building,$selectedPhoto,1);
            }
            header("Content-Security-Policy: default-src 'none'; img-src 'self'; script-src 'self'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        } elseif (isset($_GET['photo'])) throw new OutOfBoundsException('Foto niet gevonden.');
    } elseif ($method==='POST') throw new InvalidArgumentException('Context ontbreekt.');
} catch (OutOfBoundsException $e) {http_response_code(404);exit('Dossier niet gevonden.');}
catch (DomainException $e) {http_response_code(403);exit('Wijziging niet toegestaan. Controleer status, rechten en revisie.');}
catch (InvalidArgumentException $e) {http_response_code(422);exit('Ongeldige invoer. Controleer verplichte velden en datum.');}
catch (Throwable $e) {
    $incident=bin2hex(random_bytes(8));
    error_log('OFFICE_GOVERNANCE_FAILURE incident='.$incident.' module='.$module.' class='.get_class($e).' code='.$e->getCode().' file='.basename($e->getFile()).' line='.$e->getLine());
    // Office-test only: bounded latest incident, no message, trace, request or customer data.
    if ($host==='office-test.brebobv.nl' && $module==='quality'
        && realpath((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'))==='/srv/brebo/private/office-test-documents') {
        $diagnosticRoot='/srv/brebo/private/office-test-documents';
        $diagnosticTmp=null;
        try {
            $diagnosticTmp=tempnam($diagnosticRoot,'.governance-');
            if ($diagnosticTmp!==false && dirname($diagnosticTmp)===$diagnosticRoot) {
                chmod($diagnosticTmp,0600);
                $safeClass=preg_replace('/[^A-Za-z0-9_]/','_',get_class($e));
                $safeCode=preg_replace('/[^A-Za-z0-9]/','',(string)$e->getCode());
                $safeFile=preg_replace('/[^A-Za-z0-9_.-]/','_',basename($e->getFile()));
                $diagnostic='OFFICE_GOVERNANCE_FAILURE incident='.$incident.' module=quality class='.$safeClass.' code='.$safeCode.' file='.$safeFile.' line='.$e->getLine()."\n";
                if (strlen($diagnostic)<=512 && file_put_contents($diagnosticTmp,$diagnostic)===strlen($diagnostic)) {
                    rename($diagnosticTmp,$diagnosticRoot.'/.governance-latest-incident');
                }
            }
        } catch (Throwable $ignored) {
            // Diagnostics must never replace the original error response.
        } finally {
            if (is_string($diagnosticTmp) && dirname($diagnosticTmp)===$diagnosticRoot && is_file($diagnosticTmp)) @unlink($diagnosticTmp);
        }
    }
    http_response_code(503);exit('Onderdeel tijdelijk niet beschikbaar. Referentie: '.$incident);
}
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$titles=['quality'=>'Kwaliteit','risk'=>'Risico’s','procurement'=>'Inkoop'];
$statusLabels=['open'=>'Open','deviation'=>'Afwijking','recheck'=>'Hercontrole','accepted'=>'Akkoord','mitigating'=>'In beheersing','closed'=>'Gesloten','draft'=>'Concept','submitted'=>'Ter goedkeuring','approved'=>'Goedgekeurd','ordered'=>'Opdracht verstrekt','received'=>'Ontvangen','cancelled'=>'Geannuleerd'];
$fields=match($module) {
    'quality'=>['requirement'=>'Eis / toetsingskader','observation'=>'Constatering','remedy'=>'Herstelmaatregel','evidence'=>'Bewijsreferentie','inspection_finding_id'=>'Inspectiebevinding (optioneel)'],
    'risk'=>['cause'=>'Oorzaak','event'=>'Gebeurtenis','consequence'=>'Gevolg','probability'=>'Kans (1–5)','impact'=>'Impact (1–5)','measure'=>'Beheersmaatregel','residual_risk'=>'Restrisico','evidence'=>'Beheersbewijs'],
    'procurement'=>['supplier_relation_id'=>'Leverancier','description'=>'Omschrijving opdracht','quantity'=>'Aantal eenheden','unit_price_cents'=>'Prijs per eenheid excl. btw (€)','selection_reason'=>'Onderbouwing leverancierskeuze','evidence'=>'Opdracht- / prestatiebewijs'],
};
$statuses=match($module) {'quality'=>['open','deviation','recheck','accepted'],'risk'=>['open','mitigating','closed'],'procurement'=>['draft','submitted','approved','ordered','received','cancelled']};
// Read-only operational KPIs for the selected project/building, derived from authorized rows.
$counts=[];$late=0;$today=gmdate('Y-m-d');$urgent=0;$amount=0;
foreach($records as $item) {
    $state=(string)($item['status']??'');
    $counts[$state]=($counts[$state]??0)+1;
    $payload=$item['payload']??[];
    $done=in_array($state,['accepted','closed','received','cancelled'],true);
    if(!$done && is_string($payload['due_date']??null) && $payload['due_date']<$today) $late++;
    if($module==='quality' && !$done && !empty($payload['blocks_release'])) $urgent++;
    if($module==='risk' && !$done && (int)($payload['score']??((int)($payload['probability']??0)*(int)($payload['impact']??0)))>=15) $urgent++;
    if($module==='procurement' && in_array($state,['ordered','received'],true)) {
        $amount+=(int)($payload['amount_cents']??0);
    }
}
$activeCount=count($records)-array_sum(array_intersect_key($counts,array_flip(['accepted','closed','received','cancelled'])));
$filterStatus=is_string($_GET['status']??null)?(string)$_GET['status']:'all';
if(!in_array($filterStatus,['all','open','overdue','closed'],true)) $filterStatus='all';
$visibleRecords=array_values(array_filter($records,static function(array $r)use($filterStatus,$today):bool {
    $status=(string)($r['status']??'');
    $closed=in_array($status,['accepted','closed','received','cancelled'],true);
    return match($filterStatus) {
        'open'=>!$closed,
        'overdue'=>!$closed && is_string($r['payload']['due_date']??null) && $r['payload']['due_date']<$today,
        'closed'=>$closed,
        default=>true,
    };
}));
usort($visibleRecords,static function(array $a,array $b):int {
    $ad=(string)($a['payload']['due_date']??'9999-12-31');
    $bd=(string)($b['payload']['due_date']??'9999-12-31');
    return strcmp($ad,$bd) ?: ((int)$b['id']<=>(int)$a['id']);
});

$moduleLinks=['quality'=>'kwaliteit','risk'=>'risicos','procurement'=>'inkoop'];
$projectOverview=[];
$projectActions=[];
if(is_int($project)&&is_int($building)) {
    // Cross-module overview is read-only and respects each module's live object ACL.
    foreach($moduleLinks as $key=>$route) {
        if(!$store->allowed($operator->operatorId,$key,'read',$project,$building)) continue;
        $moduleRows=$key===$module?$records:$service->read($operator->operatorId,$key,$project,$building);
        $open=0;$overdue=0;$blocking=0;$high=0;$commitments=0;
        foreach($moduleRows as $item) {
            $state=(string)($item['status']??'');
            $payload=$item['payload']??[];
            $finished=in_array($state,['accepted','closed','received','cancelled'],true);
            if(!$finished) {
                $open++;
                if(is_string($payload['due_date']??null)&&$payload['due_date']<$today) $overdue++;
            }
            if(!$finished) {
                $due=is_string($payload['due_date']??null)?$payload['due_date']:'';
                $isLate=$due!=='' && $due<$today;
                $isBlock=$key==='quality'&&!empty($payload['blocks_release']);
                $isHigh=$key==='risk'&&(int)($payload['probability']??0)*(int)($payload['impact']??0)>=15;
                if($isLate||$isBlock||$isHigh) {
                    $projectActions[]=['module'=>$key,'route'=>$route,'id'=>(int)$item['id'],
                        'title'=>(string)($item['title']??''),'due'=>$due,
                        'reason'=>$isBlock?'Vrijgave geblokkeerd':($isHigh?'Hoog risico':'Termijn verstreken'),
                        'priority'=>$isBlock?0:($isHigh?1:2)];
                }
            }
            if($key==='quality'&&!$finished&&!empty($payload['blocks_release'])) $blocking++;
            if($key==='risk'&&!$finished&&(int)($payload['probability']??0)*(int)($payload['impact']??0)>=15) $high++;
            if($key==='procurement'&&in_array($state,['ordered','received'],true)) {
                $commitments+=(int)($payload['amount_cents']??0);
            }
        }
        $projectOverview[$key]=['route'=>$route,'open'=>$open,'overdue'=>$overdue,
            'blocking'=>$blocking,'high'=>$high,'commitments'=>$commitments];
    }
}

usort($projectActions,static fn(array $a,array $b):int=>
    ($a['priority']<=>$b['priority']) ?: strcmp($a['due']?:'9999-12-31',$b['due']?:'9999-12-31')
    ?: ($a['id']<=>$b['id']));
$values=$record['payload']??[];
$labels=[];
foreach($choices as $key=>$options) foreach($options as $option) $labels[$key][(string)$option['id']]=$option['label'];
$display=static function(string $key,mixed $value)use($labels):string {
    if($key==='unit_price_cents')return '€ '.number_format((int)$value/100,2,',','.');
    return isset($labels[$key][(string)$value]) ? (string)$labels[$key][(string)$value] : (string)$value;
};
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $e($titles[$module]) ?> · BREBO Office</title>
<style>body{margin:0;font:16px system-ui;background:#f4f6fa;color:#203247}main{max-width:1100px;margin:auto;padding:28px}a{color:#175a91}section{background:var(--office-surface,#fff);padding:22px;margin:18px 0;border:1px solid #dce3eb;border-radius:10px}label{display:block;margin:14px 0 5px}input,textarea,select{box-sizing:border-box;width:100%;padding:10px;border:1px solid #bdcbd7;border-radius:6px;font:inherit}textarea{min-height:85px}button{margin-top:18px;padding:12px 22px;background:#175a91;color:white;border:0;border-radius:6px;font:inherit}.kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px}.kpi{border:1px solid #dce3eb;border-radius:10px;padding:16px;background:var(--office-surface,#fff)}.kpi strong{font-size:26px;display:block}.kpi small{color:var(--office-muted,#536779)}.kpi.warn{border-left:5px solid #d18c21}.kpi.danger{border-left:5px solid #b33d37}.tabs{display:flex;gap:10px;flex-wrap:wrap;margin:14px 0}.tabs a{display:inline-block;background:#e7eef5;border-radius:7px;padding:10px 14px;text-decoration:none}.tabs a.current{background:#175a91;color:white}table{border-collapse:collapse;width:100%}td,th{text-align:left;border-bottom:1px solid #dce3eb;padding:12px}.fields{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:0 20px}</style></head><body><main>
<a href="/office-test/">BREBO Office</a><h1><?= $e($titles[$module]) ?></h1>
<section><h2>Project en gebouw</h2><?php if(count($contexts)>1): ?><p>Kies het gebouw waarvoor je de dossiers wilt bekijken. Projectgegevens blijven gekoppeld aan het juiste gebouw.</p><?php endif; ?><?php foreach($contexts as $c): ?><p><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$c['project_id'],'building_id'=>$c['building_id']])) ?>"><?= $e($c['title']) ?> · <?= $e($c['building_name']) ?></a></p><?php endforeach; ?></section>
<?php if (is_int($project)&&is_int($building)): ?>
<section><h2>Projectbeheersing · totaaloverzicht</h2><div class="kpis"><?php foreach($projectOverview as $key=>$stats): ?><div class="kpi <?= ($stats['blocking']||$stats['high'])?'danger':($stats['overdue']?'warn':'') ?>"><small><?= $e($titles[$key]) ?></small><strong><?= $stats['open'] ?> open</strong><p><?= $stats['overdue'] ?> te laat<?php if($key==='quality'): ?> · <?= $stats['blocking'] ?> blokkades<?php elseif($key==='risk'): ?> · <?= $stats['high'] ?> hoog<?php else: ?> · € <?= $e(number_format($stats['commitments']/100,2,',','.')) ?> verplicht<?php endif; ?></p><a href="<?= $e('/office-test/'.$stats['route'].'?'.http_build_query(['project_id'=>$project,'building_id'=>$building])) ?>">Bekijk dossiers</a></div><?php endforeach; ?></div><p><a href="<?= $e('/office-test/projecten/detail?id='.$project) ?>">Terug naar projectdashboard</a></p></section>
<section><h2>Acties met prioriteit</h2><p>Openstaande vrijgaveblokkades, hoge risico’s en verlopen termijnen uit de onderdelen waarvoor toegang bestaat.</p><?php if($projectActions===[]): ?><p>Geen prioritaire acties geregistreerd.</p><?php else: ?><table><thead><tr><th>Onderdeel</th><th>Actie</th><th>Prioriteit</th><th>Termijn</th></tr></thead><tbody><?php foreach(array_slice($projectActions,0,25) as $action): ?><tr><td><?= $e($titles[$action['module']]) ?></td><td><a href="<?= $e('/office-test/'.$action['route'].'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$action['id']])) ?>"><?= $e($action['title']) ?></a></td><td><?= $e($action['reason']) ?></td><td><?= $e($action['due']) ?></td></tr><?php endforeach; ?></tbody></table><?php if(count($projectActions)>25): ?><p>Toont 25 van <?= count($projectActions) ?> prioritaire acties.</p><?php endif; ?><?php endif; ?></section>
<nav class="tabs" aria-label="Projectbeheersing"><?php foreach($moduleLinks as $key=>$route): ?><?php if(!isset($projectOverview[$key])) continue; ?><a class="<?= $key===$module?'current':'' ?>" href="<?= $e('/office-test/'.$route.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building])) ?>"><?= $e($titles[$key]) ?></a><?php endforeach; ?></nav>
<div class="kpis"><div class="kpi"><small>Registraties</small><strong><?= count($records) ?></strong></div><div class="kpi"><small>Openstaand</small><strong><?= $activeCount ?></strong></div><div class="kpi <?= $late?'warn':'' ?>"><small>Termijn verstreken</small><strong><?= $late ?></strong></div><?php if($module!=='procurement'): ?><div class="kpi <?= $urgent?'danger':'' ?>"><small><?= $module==='quality'?'Vrijgaveblokkades':'Hoge risico’s (15+)' ?></small><strong><?= $urgent ?></strong></div><?php else: ?><div class="kpi"><small>Verstrekte opdrachten excl. btw</small><strong>€ <?= $e(number_format($amount/100,2,',','.')) ?></strong></div><?php endif; ?></div>
<p><a href="/office-test/projecten/detail?id=<?= $e($project) ?>">Terug naar project</a> · Gebouw <?= $e($building) ?></p>
<?php if($module==='procurement'&&($stockReady||$stockNotice!=='')): ?>
<section><h2>Materiaalbestelbonnen vanuit Resources</h2>
<p>Projectbrede voorraadtekorten. Dezelfde bestaande materiaalbestelbon wordt beoordeeld; geen tweede registratie. Deze werkvoorraad wordt nog niet bij het bestaande verplichtingentotaal opgeteld.</p>
<?php if($stockNotice!==''): ?><p role="status"><?= $e($stockNotice) ?></p><?php endif; ?>
<?php if($stockList!==null): ?>
<table><thead><tr><th>Bestelbon</th><th>Status</th><th>Beoordelaar</th></tr></thead><tbody>
<?php foreach($stockList['rows'] as $stockOrder): ?>
<tr><td><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'stock_order'=>$stockOrder['id'],'stock_page'=>$stockPage])) ?>">Materiaalbestelbon <?= $e($stockOrder['id']) ?></a></td><td><?= $e(match($stockOrder['status']){'draft'=>$stockOrder['approved_by']===null?'Ter beoordeling':'Goedgekeurd (hercontrole bij verstrekking)','issued'=>'Opdracht geregistreerd','cancelled'=>'Geannuleerd',default=>'Controle vereist'}) ?></td><td><?= $stockOrder['approved_by']===null?'—':$e($stockOrder['approved_by']) ?></td></tr>
<?php endforeach; ?></tbody></table>
<?php if($stockList['rows']===[]): ?><p>Geen voorraadgestuurde materiaalbestelbonnen.</p><?php endif; ?>
<nav aria-label="Materiaalbestelbonnen paginering"><?php if($stockPage>0): ?><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'stock_page'=>$stockPage-1])) ?>">Vorige</a> <?php endif; ?><?php if($stockList['more']): ?><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'stock_page'=>$stockPage+1])) ?>">Volgende</a><?php endif; ?></nav>
<?php endif; ?>
<?php if($stockReview!==null):
$sr=$stockReview;
$qty=static fn(mixed $n):string=>is_int($n)&&$n>=0?\Brebo\Office\Resources\OfficeStockWorkspace::format($n):'Onbekend';
$money=static fn(int $n):string=>intdiv($n,100).','.str_pad((string)($n%100),2,'0',STR_PAD_LEFT);
?>
<h3>Materiaalbestelbon <?= $e($sr['order_id']) ?> — inhoud beoordelen</h3>
<dl>
<dt>Leverancier</dt><dd><?= $e($sr['supplier_name']) ?> (<?= $e($sr['supplier_relation_id']) ?>)</dd>
<dt>Artikel</dt><dd><?= $e($sr['article_code'].' · '.$sr['specification']) ?></dd>
<dt>Werkbegroting / regel</dt><dd><?= $e($sr['baseline_id'].' / '.$sr['baseline_line_id']) ?></dd>
<dt>Benodigd</dt><dd><?= $e($qty($sr['source']['budget_milli']).' '.$sr['unit']) ?></dd>
<dt>Nieuw gereserveerd</dt><dd><?= $e($qty($sr['source']['new_reservation_milli']).' '.$sr['unit']) ?></dd>
<dt>Bestaande orderdekking</dt><dd><?= $e($qty($sr['source']['existing_order_coverage_milli']).' '.$sr['unit']) ?></dd>
<dt>Netto tekort bij generatie</dt><dd><?= $e($qty($sr['source']['shortage_milli']).' '.$sr['unit']) ?></dd>
<dt>Te bestellen</dt><dd><?= $e($qty($sr['quantity_milli']).' '.$sr['unit']) ?></dd>
<dt>Verpakking / afrondingsoverschot</dt><dd><?= $e($qty($sr['source']['pack_milli']).' / '.$qty($sr['source']['rounding_surplus_milli']).' '.$sr['unit']) ?></dd>
<dt>Prijs per basiseenheid excl. btw</dt><dd>€ <?= $e($money($sr['unit_price_cents'])) ?></dd>
<dt>Prijsbron</dt><dd><?= $e($sr['source']['price_source_ref']??'Onbekend') ?></dd>
<dt>Voorraadscope</dt><dd><?= $e($sr['source']['scope_ref']??'Onbekend') ?></dd>
<dt>Opsteller</dt><dd><?= $e($sr['maker']) ?></dd>
<dt>Broncontrole</dt><dd><code><?= $e($sr['hash']) ?></code></dd>
</dl>
<?php if($sr['conflict']): ?><p role="alert">Bestaande inkoopregistraties vereisen afstemming. Goedkeuren en verstrekken geblokkeerd.</p><?php endif; ?>
<?php if($sr['approval']!==null): ?><p>Beoordeling: <?= $e($sr['approval']['approved_by']) ?> · <?= $e($sr['approval']['approved_at']) ?> · <?= $e($sr['approval']['reason']) ?>. <?= $sr['approval_matches']?'Bron komt overeen.':'Bron gewijzigd: controle vereist.' ?></p><?php endif; ?>
<?php if($sr['approval']!==null&&$sr['approval']['issued_by']!==null): ?><p>Verstrekking geregistreerd: <?= $e($sr['approval']['issued_by']) ?> · <?= $e($sr['approval']['issued_at']) ?> · <?= $e($sr['approval']['issue_evidence']) ?></p><?php endif; ?>
<?php if($sr['delivery']!==null): $delivery=$sr['delivery']; ?>
<h3>Leveringsplanning</h3>
<p>Ontvangen: <?= $e($qty($delivery['received_milli']).' '.$sr['unit']) ?> · Nog te leveren: <?= $e($qty($delivery['open_milli']).' '.$sr['unit']) ?>.</p>
<p><?= $e(match($delivery['state']){'confirmed'=>'Bevestigde leverdatum: '.$delivery['expected_on'],'complete'=>'Volledig ontvangen','review_required'=>'Leverbevestiging vereist broncontrole',default=>'Leverdatum nog niet bevestigd'}) ?></p>
<?php if($delivery['last_evidence']!==null): ?><p>Laatste bevestigingsreferentie: <?= $e($delivery['last_evidence']) ?> · <?= $e($delivery['last_recorded_at']) ?> · medewerker <?= $e($delivery['last_actor']) ?></p><?php endif; ?>
<?php if($canWrite&&$sr['can_confirm_delivery']): ?>
<form class="office-dossier-form" method="post" action="<?= $e($path) ?>">
<?php foreach(['action'=>'confirm_stock_delivery','csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'stock_order_id'=>$sr['order_id'],
'delivery_order_hash'=>$sr['hash'],'delivery_open'=>$delivery['open_milli'],'delivery_revision'=>$delivery['revision']] as $k=>$value): ?>
<input type="hidden" name="<?= $e($k) ?>" value="<?= $e($value) ?>">
<?php endforeach; ?>
<label>Levering<select name="delivery_operation"><option value="confirm">Datum voor volledig resterend aantal bevestigen</option><option value="revoke">Bevestiging intrekken / datum onbekend</option></select></label>
<label>Leverdatum<input type="date" name="delivery_date" value="<?= $e($delivery['expected_on']??'') ?>"></label>
<label>Referentie leveranciersbevestiging of reden intrekking<input name="stock_evidence" required maxlength="500"></label>
<p>Gebruik uitsluitend een bevestigde datum voor de gehele openstaande hoeveelheid. Bij verschillende deelleverdatums de datum onbekend laten totdat de restantplanning is bevestigd. Dit is geen ontvangstboeking.</p>
<button>Leverdatum registreren</button></form>
<?php endif; endif; ?>
<?php if($canWrite&&($sr['can_approve']||$sr['can_issue'])): ?>
<form class="office-dossier-form" method="post" action="<?= $e($path) ?>">
<?php foreach(['action'=>$sr['can_approve']?'approve_stock_order':'issue_stock_order','csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'stock_order_id'=>$sr['order_id'],'reviewed_hash'=>$sr['hash']] as $k=>$value): ?>
<input type="hidden" name="<?= $e($k) ?>" value="<?= $e($value) ?>">
<?php endforeach; ?>
<label><?= $sr['can_approve']?'Reden onafhankelijke goedkeuring':'Referentie daadwerkelijke opdrachtverstrekking (geen verzending vanuit dit scherm)' ?><input name="stock_evidence" required maxlength="500"></label>
<button><?= $sr['can_approve']?'Materiaalbestelbon goedkeuren':'Verstrekking registreren' ?></button></form>
<?php endif; ?>
<?php endif; ?></section><?php endif; ?>
<section><h2>Dossieroverzicht</h2><nav class="tabs" aria-label="Dossierfilter"><?php foreach(['all'=>'Alles','open'=>'Openstaand','overdue'=>'Te laat','closed'=>'Afgerond'] as $key=>$label): ?><a class="<?= $filterStatus===$key?'current':'' ?>" href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'status'=>$key])) ?>"><?= $e($label) ?> (<?= $key==='all'?count($records):($key==='open'?$activeCount:($key==='overdue'?$late:count($records)-$activeCount)) ?>)</a><?php endforeach; ?></nav><table><thead><tr><th>Onderwerp</th><th>Status</th><th>Eigenaar</th><th>Termijn</th></tr></thead><tbody>
<?php foreach(array_slice($visibleRecords,0,200) as $r): ?><tr><td><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$r['id']])) ?>"><?= $e($r['title']) ?></a><?php if($module==='quality' && ($r['payload']['record_kind']??'quality')==='restpunt'): ?> · Restpunt<?php endif; ?></td><td><?= $e($statusLabels[$r['status']]??$r['status']) ?></td><td><?= $e($display('owner',$r['payload']['owner'])) ?></td><td><?= $e($r['payload']['due_date']) ?></td></tr><?php endforeach; ?>
</tbody></table><?php if($visibleRecords===[]): ?><p>Geen registraties voor dit filter.</p><?php endif; ?><p>Gesorteerd op termijn (eerstvolgende bovenaan). Maximaal 200 resultaten per filter.</p></section>
<?php if($record!==null): ?><section><h2><?= $e($record['title']) ?></h2><?php foreach($fields as $key=>$label): ?><p><strong><?= $e($label) ?>:</strong> <?= nl2br($e($display($key,$values[$key]??''))) ?></p><?php endforeach; ?></section><?php endif; ?>
<?php if($photosEnabled && ($record['payload']['record_kind']??'')==='restpunt'): ?><section><h2>Fotodossier</h2><?php foreach(['before'=>'Voor herstel','after'=>'Na herstel','review'=>'Hercontrole'] as $role=>$label): ?><h3><?= $e($label) ?></h3><div class="kpis"><?php foreach($photos as $photo): ?><?php if($photo['photo_role']!==$role) continue; $url=$path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'photo'=>$photo['document_id']]); ?><figure><a href="<?= $e($url) ?>"><img loading="lazy" style="width:100%;height:auto" src="<?= $e($url) ?>" alt="<?= $e($photo['title']) ?>"></a><figcaption><?php if($markersEnabled): ?><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'mark_photo'=>$photo['document_id']])) ?>">Markeringen</a> · <?php endif; ?><?= $e($photo['created_at']) ?> · Medewerker <?= $e($photo['created_by']) ?></figcaption></figure><?php endforeach; ?></div><?php endforeach; ?><?php if(!$photos): ?><p>Nog geen foto's geregistreerd.</p><?php endif; ?></section><?php endif; ?>
<?php if($drawingsEnabled && ($record['payload']['record_kind']??'')==='restpunt'): ?><section><h2>Projecttekeningen</h2><?php if(!$drawings): ?><p>Geen toegankelijke PDF-documenten.</p><?php else: ?><ul><?php foreach($drawings as $drawing): ?><li><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'drawing'=>$drawing['id'],'page'=>1])) ?>"><?= $e($drawing['title']) ?></a></li><?php endforeach; ?></ul><?php endif; ?></section><?php endif; ?>
<?php if(!empty($selectedDrawing)): ?><section data-restpoint-photo><h2>Tekening markeren</h2><form method="get" action="<?= $e($path) ?>"><?php foreach(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'drawing'=>$selectedDrawing] as $k=>$v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?><label>Pagina<input type="number" name="page" min="1" max="1000" value="<?= $drawingPage ?>" required></label><button>Pagina openen</button></form><div style="position:relative;display:inline-block;max-width:100%"><img style="display:block;max-width:100%;height:auto" alt="Tekeningpagina" src="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'drawing'=>$selectedDrawing,'page'=>$drawingPage,'render'=>1])) ?>"><?php foreach($drawingMarkers as $m): ?><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$m['restpoint_id']])) ?>" style="position:absolute;left:<?= (int)$m['x_millionths']/10000 ?>%;top:<?= (int)$m['y_millionths']/10000 ?>%;transform:translate(-50%,-50%);border-radius:50%;padding:5px;color:white;background:<?= match($m['status']){'accepted'=>'#18743d','recheck'=>'#a45a00',default=>'#b42318'} ?>"><?= (int)$m['restpoint_id'] ?></a><?php endforeach; ?></div><?php if($canWrite): ?><form class="office-dossier-form" method="post" action="<?= $e($path) ?>"><?php foreach(['action'=>'save_drawing_marker','csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'restpoint_id'=>$record['id'],'document_id'=>$selectedDrawing,'page'=>$drawingPage] as $k=>$v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?><label>Markering<select name="marker_selection"><option value="">Nieuwe stip</option><?php foreach($drawingMarkers as $m): ?><?php if((int)$m['restpoint_id']!==(int)$record['id']) continue; ?><option value="<?= (int)$m['id'] ?>" data-revision="<?= (int)$m['revision'] ?>" data-x="<?= (int)$m['x_millionths'] ?>" data-y="<?= (int)$m['y_millionths'] ?>">Stip <?= (int)$m['id'] ?></option><?php endforeach; ?></select></label><input type="hidden" name="marker_id"><input type="hidden" name="marker_revision"><label>Actie<select name="marker_operation"><option value="create">Toevoegen</option><option value="move">Verplaatsen</option><option value="remove">Verwijderen</option></select></label><label>X<input name="x" type="number" min="0" max="1000000" required></label><label>Y<input name="y" type="number" min="0" max="1000000" required></label><button>Markering opslaan</button></form><script src="/office-test/assets/restpoint-photo.js" defer></script><?php endif; ?></section><?php endif; ?>
<?php if(!empty($selectedPhoto)): ?><section data-restpoint-photo><h2>Foto markeren</h2><div style="position:relative;display:inline-block;max-width:100%"><img style="display:block;max-width:100%;height:auto;image-orientation:from-image" alt="Restpuntfoto" src="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building,'id'=>$record['id'],'photo'=>$selectedPhoto])) ?>"><?php foreach($photoMarkers as $m): ?><span style="position:absolute;left:<?= (int)$m['x_millionths']/10000 ?>%;top:<?= (int)$m['y_millionths']/10000 ?>%;transform:translate(-50%,-50%);border-radius:50%;padding:5px;color:white;background:<?= match($m['status']){'accepted'=>'#18743d','recheck'=>'#a45a00',default=>'#b42318'} ?>"><?= (int)$m['restpoint_id'] ?></span><?php endforeach; ?></div><?php if($canWrite): ?><form class="office-dossier-form" method="post" action="<?= $e($path) ?>"><?php foreach(['action'=>'save_photo_marker','csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'restpoint_id'=>$record['id'],'document_id'=>$selectedPhoto] as $k=>$v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?><label>Markering<select name="marker_selection"><option value="">Nieuwe stip</option><?php foreach($photoMarkers as $m): ?><?php if((int)$m['restpoint_id']!==(int)$record['id']) continue; ?><option value="<?= (int)$m['id'] ?>" data-revision="<?= (int)$m['revision'] ?>" data-x="<?= (int)$m['x_millionths'] ?>" data-y="<?= (int)$m['y_millionths'] ?>">Stip <?= (int)$m['id'] ?></option><?php endforeach; ?></select></label><input type="hidden" name="marker_id"><input type="hidden" name="marker_revision"><label>Actie<select name="marker_operation"><option value="create">Toevoegen</option><option value="move">Verplaatsen</option><option value="remove">Verwijderen</option></select></label><label>X<input name="x" type="number" min="0" max="1000000" required></label><label>Y<input name="y" type="number" min="0" max="1000000" required></label><button>Markering opslaan</button></form><script src="/office-test/assets/restpoint-photo.js" defer></script><?php endif; ?></section><?php endif; ?>
<?php if($photosEnabled && $canWrite && ($record['payload']['record_kind']??'')==='restpunt'): ?><section><h2>Foto toevoegen</h2><form method="post" enctype="multipart/form-data" action="<?= $e($path.'?action=upload_restpoint_photo') ?>"><?php foreach(['csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'restpoint_id'=>$record['id']] as $k=>$v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?><label>Fototype<select name="photo_role"><option value="before">Voor herstel</option><option value="after">Na herstel</option><option value="review">Hercontrole</option></select></label><label>Foto maken<input type="file" name="camera_photo" accept="image/jpeg,image/png" capture="environment"></label><label>Bestaande foto toevoegen<input type="file" name="existing_photo" accept="image/jpeg,image/png"></label><button>Foto opslaan</button></form></section><?php endif; ?>
<?php if($canWrite): ?><section><h2><?= $record===null?'Nieuwe registratie':'Registratie bewerken' ?></h2><form class="office-dossier-form" method="post" action="<?= $e($path) ?>">
<?php foreach(['csrf'=>$csrf,'project_id'=>$project,'building_id'=>$building,'id'=>$record['id']??0,'revision'=>$record['revision']??0,'command'=>bin2hex(random_bytes(16))] as $k=>$v): ?><input type="hidden" name="<?= $e($k) ?>" value="<?= $e($v) ?>"><?php endforeach; ?>
<div class="fields"><div><label for="title">Onderwerp</label><input id="title" name="title" required maxlength="255" value="<?= $e($record['title']??'') ?>"></div>
<?php if($module==='quality'): ?><div><label for="record_kind">Registratietype</label><?php if($record!==null): ?><p><?= ($values['record_kind']??'quality')==='restpunt'?'Restpunt':'Kwaliteitscontrole' ?></p><?php else: ?><select id="record_kind" name="record_kind"><option value="quality">Kwaliteitscontrole</option><option value="restpunt"<?= ($_GET['record_kind']??'')==='restpunt'?' selected':'' ?>>Restpunt</option></select><?php endif; ?></div><?php endif; ?>
<?php if($module==='quality' && ($record===null || ($values['record_kind']??'quality')==='restpunt')): ?><?php foreach(['dwelling_id'=>'Woning (restpunt)','room_id'=>'Ruimte (restpunt)'] as $key=>$label): ?><?php if(!isset($choices[$key])) continue; ?><div><label for="<?= $e($key) ?>"><?= $e($label) ?></label><select id="<?= $e($key) ?>" name="<?= $e($key) ?>"><option value="0">Niet van toepassing</option><?php foreach($choices[$key] as $choice): ?><option value="<?= $e($choice['id']) ?>"<?= (string)($values[$key]??'')===(string)$choice['id']?' selected':'' ?>><?= $e($choice['label']) ?></option><?php endforeach; ?></select></div><?php endforeach; ?><?php endif; ?>
<div><label for="status">Status</label><select id="status" name="status"><?php foreach($statuses as $s): ?><option value="<?= $e($s) ?>"<?= ($record['status']??$statuses[0])===$s?' selected':'' ?>><?= $e($statusLabels[$s]) ?></option><?php endforeach; ?></select></div>
<div><label for="owner">Eigenaar</label><select id="owner" name="owner" required><?php foreach($choices['owner'] as $choice): ?><option value="<?= $e($choice['id']) ?>"<?= (string)($values['owner']??$operator->operatorId)===(string)$choice['id']?' selected':'' ?>><?= $e($choice['label']) ?></option><?php endforeach; ?></select></div>
<div><label for="due_date">Termijn</label><input id="due_date" type="date" name="due_date" required value="<?= $e($values['due_date']??'') ?>"></div>
<?php foreach($fields as $key=>$label): ?><div><label for="<?= $e($key) ?>"><?= $e($label) ?></label><?php if(in_array($key,['inspection_finding_id','supplier_relation_id'],true)): ?><select id="<?= $e($key) ?>" name="<?= $e($key) ?>"><option value="<?= $key==='inspection_finding_id'?'0':'' ?>">Selecteren</option><?php foreach($choices[$key] as $choice): ?><option value="<?= $e($choice['id']) ?>"<?= (string)($values[$key]??'')===(string)$choice['id']?' selected':'' ?>><?= $e($choice['label']) ?></option><?php endforeach; ?></select><?php elseif($key==='unit_price_cents'): ?><input id="unit_price_cents" name="unit_price_euros" inputmode="decimal" required value="<?= isset($values[$key])?$e(number_format($values[$key]/100,2,',','')):'' ?>"><?php elseif(in_array($key,['probability','impact','quantity'],true)): ?><input type="number" id="<?= $e($key) ?>" name="<?= $e($key) ?>" min="<?= $key==='inspection_finding_id'?'0':'1' ?>" step="1" value="<?= $e($values[$key]??($key==='inspection_finding_id'?0:'')) ?>"><?php else: ?><textarea id="<?= $e($key) ?>" name="<?= $e($key) ?>" maxlength="<?= in_array($key,['description','observation'],true)?8000:(in_array($key,['evidence'],true)?2000:4000) ?>"><?= $e($values[$key]??'') ?></textarea><?php endif; ?></div><?php endforeach; ?>
<?php if($module==='quality'): ?><div><label for="blocks_release">Blokkeert vrijgave</label><select id="blocks_release" name="blocks_release"><option value="0">Nee</option><option value="1"<?= !empty($values['blocks_release'])?' selected':'' ?>>Ja</option></select></div><?php endif; ?></div><button>Opslaan</button>
<?php if($module==='procurement'): ?><p>Prijs en opdrachtwaarde zijn exclusief btw. Een andere bevoegde medewerker beoordeelt de opdracht. Registratie van verstrekking verzendt geen opdracht aan de leverancier.</p><?php endif; ?>
</form><?php if($record!==null): ?><p><a href="<?= $e($path.'?'.http_build_query(['project_id'=>$project,'building_id'=>$building])) ?>">Nieuwe registratie</a></p><?php endif; ?></section><?php endif; ?>
<?php endif; ?></main></body></html>
