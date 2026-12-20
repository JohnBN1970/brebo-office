<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
$scriptNonce=base64_encode(random_bytes(18));
header("Content-Security-Policy: script-src 'nonce-".$scriptNonce."'; default-src 'none'; img-src data:; style-src 'self' 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
header('Referrer-Policy: same-origin');
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_BASE_PATH')!=='/office-test' || getenv('OFFICE_SALES_ENABLED')!=='enabled' || getenv('OFFICE_SALES_SCHEMA_VERIFIED')!=='enabled' || getenv('OFFICE_CRM_SESSION_MODE')!=='enabled') { http_response_code(503); exit('Verkoopfacturen zijn nog niet geactiveerd.'); }
$host=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($host) || $host==='' || !hash_equals($host,(string)($_SERVER['HTTP_HOST']??'')) || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
if ((int)($_SERVER['CONTENT_LENGTH']??0)>262144) { http_response_code(413); exit; }
try {
  foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
  foreach (['OfficeSalesService','OfficeSalesTransport','OfficeSalesView'] as $class) require_once dirname(__DIR__).'/src/Sales/'.$class.'.php';
  require_once dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
  $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
  $operator=(new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
  if ($operator===null) { header('Location: /office-test/inloggen',true,302); exit; }
  $access=new \Brebo\Office\Finance\OfficeFinanceAccess($db,$operator->operatorId);
  if (!$access->allows()) throw new DomainException('Geen toegang tot verkoopfacturen.');
  $canWrite=$access->allows('draft_edit');
  if (session_status()!==PHP_SESSION_ACTIVE) {
    session_name('brebo_office_sales');
    session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/office-test']);
    session_start();
  }
  if (!isset($_SESSION['sales_csrf'])) $_SESSION['sales_csrf']=bin2hex(random_bytes(32));
  $csrf=(string)$_SESSION['sales_csrf'];
  $service=new \Brebo\Office\Sales\OfficeSalesService($db,$operator->operatorId);
  $today=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
  $taxMap=json_decode(getenv('OFFICE_SALES_MONEYBIRD_TAX_RATES')?:'{}',true);
  $canSend=getenv('OFFICE_SALES_SEND_ENABLED')==='enabled' && function_exists('curl_init') && is_array($taxMap) && strlen(getenv('OFFICE_INTEGRATION_SHARED_SECRET')?:'')>=24;
  $error='';$saveFailed=false;$postedId=0;
  if ($method==='POST') {
    if (!$canWrite || !is_string($_POST['csrf']??null) || !hash_equals($csrf,$_POST['csrf'])) { http_response_code(403); exit('Actie geweigerd.'); }
    try {
      $id=filter_var($_POST['id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
      $revision=filter_var($_POST['revision']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
      if ($id===false || $revision===false) throw new InvalidArgumentException('Ongeldige factuur.');
      $postedId=(int)$id;$action=$_POST['action']??'';
      if ($action==='save') {
        $input=$_POST;
        if (!is_array($input['lines']??null)) throw new InvalidArgumentException('Factuurregels ontbreken.');
        $input['lines']=array_values(array_filter($input['lines'],static fn($l): bool => !is_array($l) || trim((string)($l['description']??''))!=='' || trim((string)($l['price']??''))!==''));
        $id=$service->save($input,$id===0?null:$id,$revision);
      } elseif ($action==='archive_draft') {
        if($id<1||($_POST['confirmed']??'')!=='yes'||!is_string($_POST['reason']??null))throw new DomainException('Verwijdering niet bevestigd.');
        $service->archiveDraft($id,$revision,$_POST['reason']);
        header('Location: /office-test/finance/verkoop?status=archived',true,303); exit;
      } elseif (in_array($action,['request_approval','approve'],true)) {
        if($id<1)throw new DomainException('Sla eerst het concept op.');
        if($action==='request_approval')$service->requestApproval($id,$revision,(string)($_POST['recipient']??''),(string)($_POST['message']??''));
        else{if(($_POST['confirmed']??'')!=='yes')throw new DomainException('Goedkeuring niet bevestigd.');$service->approve($id,$revision);}
      } elseif ($action==='internal_note') {
        if($id<1||!is_string($_POST['note']??null))throw new DomainException('Notitie ontbreekt.');
        $service->addInternalNote($id,$revision,$_POST['note']);
      } elseif ($action==='receipt') {
        if (($_POST['confirmed']??'')!=='yes' || $id<1) throw new DomainException('Ontvangst niet bevestigd.');
        if(\Brebo\Office\Sales\OfficeSalesApproval::enabled()){
          require_once dirname(__DIR__).'/src/Finance/Center/Ledger.php';
          (new \Brebo\Office\Finance\Center\Ledger($db,$operator->operatorId))->payment('sale',$id,$revision,(string)($_POST['receipt_amount']??''),(string)($_POST['receipt_date']??''),(string)($_POST['evidence_reference']??''),(string)($_POST['account_bucket']??''),$today);
        }else $service->recordReceipt($id,$revision,(string)($_POST['receipt_amount']??''),(string)($_POST['receipt_date']??''),(string)($_POST['evidence_reference']??''),$today);
      } elseif (in_array($action,['invoice','reminder'],true)) {
        if (!$canSend || ($action==='reminder' && getenv('OFFICE_SALES_REMINDERS_ENABLED')!=='enabled') || ($_POST['confirmed']??'')!=='yes' || $id<1) throw new DomainException('Verzending nog niet beschikbaar of niet bevestigd.');
        $delivery=$service->prepare($id,$revision,$action,(string)($_POST['recipient']??''),(string)($_POST['message']??''),$taxMap,$today);
        $service->dispatch($delivery,\Brebo\Office\Sales\OfficeSalesTransport::send(...),$today);
      } else throw new InvalidArgumentException('Onbekende actie.');
      header('Location: /office-test/finance/verkoop?id='.$id,true,303); exit;
    } catch (InvalidArgumentException|DomainException $e) { $error=$e->getMessage();$saveFailed=($_POST['action']??'')==='save'; }
      catch (RuntimeException $e) { $error=in_array($_POST['action']??'',['invoice','reminder'],true)?'Verzenduitkomst controleren; probeer niet opnieuw. De factuur en de poging blijven vastgelegd.':'Opslaan is niet gelukt. De invoer staat hieronder; probeer later opnieuw.';$saveFailed=($_POST['action']??'')==='save'; }
  }
  $id=isset($_GET['id']) ? filter_var($_GET['id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : null;
  if ($id===false) throw new DomainException('Factuur niet beschikbaar.');
  if($saveFailed)$id=$postedId>0?$postedId:null;
  $invoice=$id===null?null:$service->get($id);
  if (($_GET['download']??'')==='ubl') {
    if($method!=='GET'||$invoice===null)throw new DomainException('Factuur niet beschikbaar.');
    try{$xml=$service->ubl((int)$invoice['id']);}
    catch(InvalidArgumentException|DomainException $e){http_response_code(409);header('Content-Type: text/plain; charset=utf-8');exit($e->getMessage());}
    header('X-Office-Document-Source: generated-export');
    header('Content-Type: application/xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="BREBO-factuur-'.(int)$invoice['id'].'.xml"');
    header('Content-Length: '.strlen($xml));
    echo $xml;exit;
  }
  if (($_GET['download']??'')==='pdf' || ($_GET['preview']??'')==='pdf') {
    if ($method!=='GET' || $invoice===null) throw new DomainException('Factuur niet beschikbaar.');
    $document=$service->pdf((int)$invoice['id']);$pdf=$document['bytes'];
    header('X-Office-Document-Source: '.($document['archived']?'issued-archive':'generated-export'));
    header('Content-Type: application/pdf');
    $disposition=($_GET['download']??'')==='pdf'?'attachment':'inline';
    header('Content-Disposition: '.$disposition.'; filename="BREBO-factuur-'.(int)$invoice['id'].'.pdf"');
    header('Content-Length: '.strlen($pdf));
    echo $pdf; exit;
  }
  if($invoice!==null){$invoice['_issued_document']=$service->pdfMetadata((int)$invoice['id']);$invoice['_office_history']=$service->auditHistory((int)$invoice['id']);}
  $draftPreview=null;$new=isset($_GET['new']);$termSelector=isset($_GET['terms']);
  if(isset($_GET['from_term'])){
    if(!$canWrite||$invoice!==null)throw new DomainException('Termijn niet beschikbaar.');
    $termId=filter_var($_GET['from_term'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if($termId===false)throw new DomainException('Termijn niet beschikbaar.');
    $draftPreview=$service->termDraft($termId,$today);$new=true;
  }
  if($saveFailed){
    $new=$invoice===null;$s=static fn(mixed $v): string=>is_string($v)?$v:'';
    $source=filter_var($_POST['source_term_id']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    if($source===false)throw new DomainException('Termijn niet beschikbaar.');
    $draftPreview=$invoice??($source>0?$service->termDraft($source,$today):\Brebo\Office\Sales\OfficeSalesBilling::defaults(['id'=>0,'revision'=>0,'status'=>'draft','relation_id'=>'','office_project_id'=>'','invoice_date'=>$today,'due_date'=>$today,'reference'=>'','lines_json'=>'[]','net_cents'=>0,'vat_cents'=>0,'gross_cents'=>0]));
    foreach(['relation_id','office_project_id','invoice_date','due_date','reference'] as $field)$draftPreview[$field]=$s($_POST[$field]??'');
    $draftPreview['_contact_input']=$s($_POST['contact_id']??'');
    $draftPreview['_payment_days_input']=$s($_POST['payment_days']??'');
    $draftPreview['price_mode']=in_array($_POST['price_mode']??'',['incl','excl'],true)?$_POST['price_mode']:'excl';
    foreach(['labor_amount'=>'_labor_input','g_percent'=>'_g_percent_input','term_percent'=>'_term_percent_input','g_iban'=>'g_iban'] as $field=>$target)$draftPreview[$target]=$s($_POST[$field]??'');
    $lines=[];foreach(array_slice(is_array($_POST['lines']??null)?$_POST['lines']:[],0,100) as $line){if(!is_array($line))continue;$safe=[];foreach(['description','quantity','price','vat'] as $field)$safe[$field]=$s($line[$field]??'');$lines[]=$safe;}
    $draftPreview['lines_json']=json_encode($lines,JSON_THROW_ON_ERROR);$draftPreview['_unsaved']=true;
  }
  $search=is_string($_GET['q']??null)?trim(substr($_GET['q'],0,150)):'';
  $statusFilter=is_string($_GET['status']??null)?$_GET['status']:'';
  $terms=[];
  if ($termSelector) {
    if (!$canWrite) throw new DomainException('Termijnfacturatie niet toegestaan.');
    $termProject=isset($_GET['project_id']) ? filter_var($_GET['project_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) : null;
    if ($termProject===false) throw new DomainException('Ongeldig project.');
    $terms=$service->termChoices($termProject);
  }
  $html=\Brebo\Office\Sales\OfficeSalesView::render($service->list(),$invoice,$service->customers(),$service->projects(),$id===null?[]:$service->history($id),$csrf,$canWrite,$canSend,$today,$error,$new,getenv('OFFICE_SALES_REMINDERS_ENABLED')==='enabled',$id===null?[]:$service->receipts($id),$scriptNonce,$draftPreview,$terms,$termSelector,$search,$statusFilter,$access->allowsBankRead()&&getenv('OFFICE_FINANCE_CENTER_ENABLED')==='enabled'&&getenv('OFFICE_MONEYBIRD_BANK_READ_ENABLED')==='enabled');
  header('Content-Type: text/html; charset=utf-8'); echo $html;
} catch (DomainException $e) { http_response_code(403); exit('Geen toegang tot deze verkoopfactuur.'); }
  catch (Throwable $e) { http_response_code(503); exit('Verkoopfacturen zijn tijdelijk niet beschikbaar.'); }
