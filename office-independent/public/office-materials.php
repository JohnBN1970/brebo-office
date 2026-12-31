<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('X-Frame-Options: DENY');header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if(!in_array($_SERVER['REQUEST_METHOD']??'',['GET','POST'],true)){header('Allow: GET, POST');http_response_code(405);exit;}
if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_MATERIALS_ENABLED')!=='enabled'){http_response_code(404);exit;}
if(!is_string(getenv('OFFICE_PUBLIC_HOST'))||!hash_equals((string)getenv('OFFICE_PUBLIC_HOST'),(string)($_SERVER['HTTP_HOST']??''))||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'){http_response_code(403);exit;}
try{
 foreach(['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider']as$class)require_once dirname(__DIR__).'/src/Intake/'.$class.'.php';
 foreach(['MaterialCatalogReadModel','MaterialImportRows','MaterialSourceReader','MaterialCatalogStore','PdoMaterialCatalogStore','MaterialCatalogPublisher','MaterialCatalogConnection','OfficeMaterialAccess','MaterialInvoiceSource','MaterialManagedExtraction','MaterialDocumentSource','MaterialSupplierRegistry','MaterialMailCatalogueSource','MaterialSalesMailReview','MaterialGenericPriceComparison','MaterialSupplierProfileService','MaterialGenericMailPublication']as$class)require_once dirname(__DIR__).'/src/Materials/'.$class.'.php';
 require_once dirname(__DIR__).'/src/Finance/OfficeFinanceAccess.php';
 foreach(['OfficePrivateFileStorage','OfficeDocumentRegistry','OfficeDocumentAccessGate']as$class)require_once dirname(__DIR__).'/src/Documents/'.$class.'.php';
 require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
 $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $operator=(new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
 if($operator===null){header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302);exit;}
 $access=new \Brebo\Office\Materials\OfficeMaterialAccess($db);
 if(!$access->allows($operator->operatorId,'read')){http_response_code(403);exit('Geen toegang tot materialen.');}
 $canonical=\Brebo\Office\Materials\MaterialCatalogConnection::fromEnvironment();$prefix=getenv('OFFICE_MATERIALS_CANONICAL_TABLE_PREFIX')?:'';
 if(!preg_match('/^[A-Za-z0-9_]{0,32}$/D',$prefix))throw new RuntimeException('Ongeldig artikelbronprefix.');
 $suppliers=$canonical->query('SELECT id,name FROM `'.$prefix.'brebo_supplier` WHERE active=1 ORDER BY name,id')->fetchAll(PDO::FETCH_ASSOC);
 $registry=new \Brebo\Office\Materials\MaterialSupplierRegistry($db,$operator->operatorId);
 $nativeCatalog=\Brebo\Office\Materials\MaterialSupplierRegistry::nativeTarget($canonical);
 $canManage=$registry->canManage();
 $nativeReady=!$nativeCatalog||$registry->sourceReady();
 $bindings=$nativeCatalog&&$nativeReady?$registry->bindings():[];
 $importSuppliers=$nativeCatalog?array_values(array_filter($suppliers,static function(array $s)use($bindings):bool{
     $b=$bindings[$s['id']]??null;return $b!==null&&$b['status']==='active'&&(int)$b['supplier_role']===1;
 })):$suppliers;
 $supplierNames=array_column($importSuppliers,'name','id');$canImport=$nativeReady&&$access->allows($operator->operatorId,'import');
 $profileService=new \Brebo\Office\Materials\MaterialSupplierProfileService($db);
 $profileAvailable=$nativeCatalog&&$nativeReady&&$canImport&&$profileService->available($operator->operatorId);
 if(session_status()!==PHP_SESSION_ACTIVE){session_name('brebo_material_review_test');session_set_cookie_params(['secure'=>true,'httponly'=>true,'samesite'=>'Strict','path'=>'/office-test']);session_start();}
 $_SESSION['material_csrf']??=bin2hex(random_bytes(32));$_SESSION['material_reviews']??=[];
 foreach($_SESSION['material_reviews']as$key=>$review)if(($review['expires']??0)<time()||($review['actor_id']??null)!==$operator->operatorId)unset($_SESSION['material_reviews'][$key]);
 $documentSource=static function()use($db,$access):\Brebo\Office\Materials\MaterialDocumentSource{
  $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:''));
  $gate=new \Brebo\Office\Documents\OfficeDocumentAccessGate(static function(string $actor,string $type,string $id,string $action)use($db,$access):bool{
   if($type==='brebo'&&$id==='material-catalog')return $access->allows($actor,'read');
   if($type==='project'&&ctype_digit($actor)&&ctype_digit($id))return (new \Brebo\Office\Project\OfficeNativeProjectAccess($db))->canRead((int)$actor,(int)$id);
   return false;
  });
  return new \Brebo\Office\Materials\MaterialDocumentSource($db,$storage,$gate,new \Brebo\Office\Materials\MaterialSourceReader(\Brebo\Office\Materials\MaterialManagedExtraction::fromEnvironment(),true));
 };
 $storeUpload=static function(string $path,string $filename,string $mime)use($db):int{
  // Fail before storing a binary when the central registry has not been installed.
  $db->query('SELECT id FROM office_documents LIMIT 0');
  $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:''));
  $stored=$storage->put($path);$registry=new \Brebo\Office\Documents\OfficeDocumentRegistry($db);
  $id=$registry->register($stored,$filename,$filename,$mime,'office_material_import');$registry->attachContext($id,'brebo','material-catalog','supporting');return $id;
 };
 // A cached mail proposal never outlives access to its original.
 foreach([$_GET['review_token']??null,$_POST['review_token']??null]as$token){
  if(!is_string($token))continue;
  $cached=$_SESSION['material_reviews'][$token]??null;
  if(!is_array($cached)||($cached['proposal']['source']['kind']??'')!=='mail_attachment_preview')continue;
  try{
   if(!$nativeCatalog||!$nativeReady||!$canImport)throw new DomainException('Bron niet beschikbaar.');
   (new \Brebo\Office\Materials\MaterialMailCatalogueSource($db))->verifyProposal($operator->operatorId,$cached['proposal']['source']);
  }catch(Throwable $error){unset($_SESSION['material_reviews'][$token]);http_response_code(403);exit('Zakelijke materiaalbron niet meer beschikbaar. Lees de bron opnieuw in.');}
 }
 $message='';$proposal=null;$reviewToken='';$genericPlan=null;$genericSettings=[];$profileRevision=null;$page=max(0,(int)($_GET['page']??0));
 if(is_string($_GET['review_token']??null)){
  $reviewToken=$_GET['review_token'];$pending=$_SESSION['material_reviews'][$reviewToken]??null;
  if(is_array($pending)&&$pending['actor_id']===$operator->operatorId&&$pending['expires']>=time())$proposal=$pending['proposal'];
  else{$reviewToken='';$message='De materiaalreview is verlopen.';}
 }
 $mailRequested=($_GET['view']??'')==='mail_catalogues';
 $salesPublish=$mailRequested&&($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='sales_publish';
 $salesOnboard=$mailRequested&&($_SERVER['REQUEST_METHOD']??'')==='POST'&&($_POST['action']??'')==='sales_supplier_onboard';
 if($mailRequested&&($_SERVER['REQUEST_METHOD']??'')!=='GET'&&!$salesPublish&&!$salesOnboard){header('Allow: GET, POST');http_response_code(405);exit;}
 if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
  if(!$canImport){http_response_code(403);exit('Geen recht om materialen te importeren.');}
  $access->requireImport($operator->operatorId);
  if(!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['material_csrf'],$_POST['csrf'])){http_response_code(403);exit('Ongeldige materiaalreview.');}
  try{
   if($salesOnboard){
    if(!$nativeCatalog||!$nativeReady||!$registry->canOnboardSales()
       ||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){http_response_code(403);exit('Geen bevoegd CRM- en leveranciersbeheer.');}
    $attachmentId=filter_var($_POST['attachment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $relation=filter_var($_POST['relation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    foreach(['entry','archive_sha256','entry_sha256','relation_choice','supplier_code','onboard_q','confirm']as$field)if(!is_string($_POST[$field]??null))throw new DomainException('Leveranciersbevestiging is onvolledig.');
    if(!is_int($attachmentId)||!is_int($relation)||$_POST['confirm']!=='1'||mb_strlen($_POST['onboard_q'])>120)throw new DomainException('Bevestig de gekozen CRM-leverancier en bronidentiteit.');
    $supplierId=$registry->onboardSales($attachmentId,$_POST['entry'],$_POST['archive_sha256'],$_POST['entry_sha256'],$_POST['relation_choice'],$relation,$_POST['supplier_code'],$_POST['onboard_q']);
    header('Location: /office-test/materialen?'.http_build_query(['view'=>'mail_catalogues','attachment_id'=>$attachmentId,'entry'=>$_POST['entry'],'sales_supplier_id'=>$supplierId]),true,303);exit;
   }elseif($salesPublish){
    if(!$nativeCatalog||!$nativeReady||!\Brebo\Office\Materials\MaterialSalesMailReview::publicationEnabled()
       ||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){http_response_code(403);exit('SALES-publicatie is niet toegestaan.');}
    $supplierId=filter_var($_POST['supplier_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $attachmentId=filter_var($_POST['attachment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    foreach(['entry','plan_sha256','reason','confirm']as$field)if(!is_string($_POST[$field]??null))throw new DomainException('Catalogusreview is onvolledig.');
    if(!is_int($supplierId)||!isset($supplierNames[$supplierId])||!is_int($attachmentId)||strlen($_POST['entry'])>512||$_POST['confirm']!=='1')throw new DomainException('Bevestig leverancier, bron, prijsbasis en volledige catalogus.');
    $result=(new \Brebo\Office\Materials\MaterialSalesMailReview($db))->publish($operator->operatorId,$supplierId,$attachmentId,$_POST['entry'],$_POST['plan_sha256'],$_POST['reason']);
    header('Location: /office-test/materialen?'.http_build_query(['view'=>'mail_catalogues','attachment_id'=>$attachmentId,'entry'=>$_POST['entry'],'sales_supplier_id'=>$supplierId]),true,303);exit;
   }elseif(($_POST['action']??'')==='supplier_bind'){
    if(!$canManage||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){http_response_code(403);exit('Geen bevoegd leveranciersbeheer.');}
    $relation=filter_var($_POST['relation_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    foreach(['mode','supplier_code','reason','confirm']as$field)if(!is_string($_POST[$field]??null))throw new DomainException('Leveranciersformulier is onvolledig.');
    if(!is_int($relation)||$_POST['confirm']!=='1')throw new DomainException('Bevestig de gekozen CRM-leverancier en koppeling.');
    $registry->bind($relation,$_POST['mode'],$_POST['supplier_code'],$_POST['reason']);
    header('Location: /office-test/materialen?view=suppliers&saved=1',true,303);exit;
   }elseif(($_POST['action']??'')==='publish'){
    $reviewToken=(string)($_POST['review_token']??'');$review=$_SESSION['material_reviews'][$reviewToken]??null;
    if(!is_array($review)||$review['actor_id']!==$operator->operatorId||$review['expires']<time())throw new DomainException('De materiaalreview is verlopen. Lees de bron opnieuw in.');
    if(($review['proposal']['source']['kind']??'')==='mail_attachment_preview')throw new DomainException('Deze zakelijke bron is alleen vrijgegeven voor herkenning. Prijspublicatie vraagt de afzonderlijke prijsvergelijking.');
    $supplierId=filter_var($_POST['supplier_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!is_int($supplierId)||!isset($supplierNames[$supplierId]))throw new DomainException('Kies een bestaande leverancier.');
    $visible=array_filter(explode(',',(string)($_POST['visible_rows']??'')),static fn(string $id):bool=>ctype_digit($id));
    if($visible===[]||!is_array($_POST['rows']??null))throw new DomainException('De review is onvolledig verzonden.');
    foreach($visible as$id){foreach(['article_code','description','price','unit','price_quantity','discount_percentage','supplier']as$field)if(!is_string($_POST['rows'][$id][$field]??null))throw new DomainException('De review is onvolledig verzonden. Verwerk minder regels tegelijk.');}
    $input=[];$selectedIds=[];
    foreach($review['proposal']['rows']as$i=>$original){
     $change=$_POST['rows'][$i]??[];if(!is_array($change)||!in_array((string)$i,$visible,true)||(($change['selected']??'')!=='1'&&($_POST['select_visible']??'')!=='1'))continue;
     $selectedIds[]=$i;
     $row=$original;
     $old=$change['replaces_code']??'';
     if(!is_string($old)||(!array_key_exists('replaces_code',$change)&&!empty($original['replaces_code'])))throw new DomainException('Controleer de vervangende artikelcode.');
     $row['replaces_code']=trim($old);
     if($row['replaces_code']!==''&&($_POST['confirm_replace']??'')!=='1')throw new DomainException('Bevestig de vervangingen afzonderlijk.');
     $stockFields=['stock_profile_key','stock_length_mm','stock_pack_size','stock_price_basis'];
     $hasStock=false;
     foreach($stockFields as$field)if(array_key_exists($field,$change)||trim((string)($original[$field]??''))!=='')$hasStock=true;
     if($hasStock)foreach($stockFields as$field)if(!is_string($change[$field]??null))throw new DomainException('De technische materiaalreview is onvolledig verzonden.');
     foreach(array_merge(['article_code','description','price','unit','price_quantity','discount_percentage','supplier','source_price_unit','use_per_price_unit'],$stockFields)as$field)if(isset($change[$field])&&is_string($change[$field]))$row[$field]=$change[$field];
     if(trim((string)($row['supplier']??''))==='')$row['supplier']=$supplierNames[$supplierId];
     $row['currency']=(string)($_POST['currency']??'');$row['price_date']=(string)($_POST['price_date']??'');$row['number_format']=(string)($_POST['number_format']??'auto');
     $row['price_is_ex_vat']=($_POST['price_is_ex_vat']??'')==='1';$row['approved']=true;$input[]=$row;
    }
    if($nativeCatalog&&!$registry->importAllowed($supplierId))throw new DomainException('Koppel eerst een actieve CRM-leverancier.');
    $source=$review['proposal']['source'];
    if($source['kind']==='native_purchase_invoice')(new \Brebo\Office\Materials\MaterialInvoiceSource($db))->verify($operator->operatorId,$source);
    elseif($source['kind']==='office_document')$documentSource()->verify($operator->operatorId,$source);
    else throw new DomainException('Onbekende materiaalbron.');
    $publisher=new \Brebo\Office\Materials\MaterialCatalogPublisher(new \Brebo\Office\Materials\PdoMaterialCatalogStore($canonical,$prefix),new \Brebo\Office\Materials\MaterialImportRows(),static fn(string $actor):bool=>$access->allows($actor,'read')&&$access->allows($actor,'import'));
    $result=$publisher->publish($operator->operatorId,$supplierId,$source,$input,time());
    $remaining=$review['proposal'];foreach($selectedIds as$id)unset($remaining['rows'][$id]);
    unset($_SESSION['material_reviews'][$reviewToken]);$reviewToken='';
    if($remaining['rows']!==[]){$reviewToken=bin2hex(random_bytes(24));$proposal=$remaining;$_SESSION['material_reviews'][$reviewToken]=['actor_id'=>$operator->operatorId,'expires'=>time()+1800,'proposal'=>$remaining];$page=0;}
    $message=($result['status']==='already_imported'?'Deze selectie was al verwerkt. ':'Materialen en prijsversies opgeslagen. ').$result['records'].' regel(s). Bestaande vastgestelde calculaties blijven behouden.';
   }elseif(($_POST['action']??'')==='compare_mail_prices'){
    if(!$nativeCatalog||!$nativeReady||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){http_response_code(403);exit('Geen bevoegde zakelijke prijsvergelijking.');}
    $reviewToken=is_string($_POST['review_token']??null)?$_POST['review_token']:'';
    $review=$_SESSION['material_reviews'][$reviewToken]??null;
    if(!is_array($review)||$review['actor_id']!==$operator->operatorId||$review['expires']<time())throw new DomainException('De materiaalreview is verlopen.');
    $proposal=$review['proposal'];
    if(($proposal['source']['kind']??'')!=='mail_attachment_preview')throw new DomainException('Kies een zakelijke mailbron.');
    unset($_SESSION['material_reviews'][$reviewToken]['comparison']);
    $supplierId=filter_var($_POST['supplier_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!is_int($supplierId)||!isset($supplierNames[$supplierId]))throw new DomainException('Kies een gekoppelde CRM-leverancier.');
    $genericSettings=['supplier_id'=>$supplierId];
    foreach(['source_scope','price_date','currency','number_format','price_kind','default_price_quantity','default_discount','confirm_semantics','price_is_ex_vat']as$field)$genericSettings[$field]=is_string($_POST[$field]??null)?$_POST[$field]:'';
    $suggestion=$review['profile_suggestion']??null;
    if(is_array($suggestion)&&(!$profileAvailable||($suggestion['settings']['supplier_id']??null)!==$supplierId
       ||($suggestion['settings']['source_scope']??null)!==$genericSettings['source_scope']))throw new DomainException('Het toegepaste profiel hoort bij een andere leverancier of documentsoort. Kies opnieuw een profiel of koppel de velden handmatig.');
    $genericPlan=(new \Brebo\Office\Materials\MaterialGenericPriceComparison($db))->compare($operator->operatorId,$supplierId,$proposal,$genericSettings);
    $_SESSION['material_reviews'][$reviewToken]['comparison']=$genericSettings;
   }elseif(($_POST['action']??'')==='publish_mail_catalogue'){
    if(!$nativeCatalog||!$nativeReady||!$canManage||!\Brebo\Office\Materials\MaterialGenericMailPublication::enabled()
       ||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){
      http_response_code(403);exit('Geen bevoegde generieke prijspublicatie.');
    }
    $reviewToken=is_string($_POST['review_token']??null)?$_POST['review_token']:'';
    $review=$_SESSION['material_reviews'][$reviewToken]??null;
    if(!is_array($review)||$review['actor_id']!==$operator->operatorId||$review['expires']<time())throw new DomainException('De materiaalreview is verlopen.');
    $proposal=$review['proposal'];$genericSettings=$review['comparison']??[];
    if(!is_array($genericSettings)||!is_int($genericSettings['supplier_id']??null)
       ||!is_string($_POST['publication_sha256']??null)||!is_string($_POST['publication_reason']??null)
       ||($_POST['confirm_catalogue_publication']??'')!=='1')throw new DomainException('Bevestig de volledige prijsselectie en reden.');
    $supplierId=$genericSettings['supplier_id'];
    $suggestion=$review['profile_suggestion']??null;
    if(is_array($suggestion)&&(!$profileAvailable||($suggestion['settings']['supplier_id']??null)!==$supplierId
       ||($suggestion['settings']['source_scope']??null)!==$genericSettings['source_scope']))throw new DomainException('Het profiel is niet meer beschikbaar voor deze leverancier of documentsoort.');
    $result=(new \Brebo\Office\Materials\MaterialGenericMailPublication($db))->publish($operator->operatorId,$supplierId,$proposal,$genericSettings,$_POST['publication_sha256'],$_POST['publication_reason']);
    // Retain the checked token briefly for safe replay; no client-supplied
    // prices or row selection are accepted by this action.
    $message=($result['status']==='already_imported'?'Deze bron was al gepubliceerd. ':'Nieuwe prijsversie gepubliceerd. ').$result['records'].' regel(s). Historische prijzen en vastgestelde calculaties blijven behouden.';
    $genericPlan=(new \Brebo\Office\Materials\MaterialGenericPriceComparison($db))->compare($operator->operatorId,$supplierId,$proposal,$genericSettings);
   }elseif(in_array(($_POST['action']??''),['apply_supplier_profile','save_supplier_profile'],true)){
    if(!$profileAvailable||!is_string($_SERVER['HTTP_ORIGIN']??null)||!hash_equals('https://'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])){http_response_code(403);exit('Geen bevoegde leveranciersprofielactie.');}
    $reviewToken=is_string($_POST['review_token']??null)?$_POST['review_token']:'';
    $review=$_SESSION['material_reviews'][$reviewToken]??null;
    if(!is_array($review)||$review['actor_id']!==$operator->operatorId||$review['expires']<time())throw new DomainException('De materiaalreview is verlopen.');
    $proposal=$review['proposal'];
    if(($proposal['source']['kind']??'')!=='mail_attachment_preview')throw new DomainException('Kies een zakelijke mailbron.');
    if($_POST['action']==='apply_supplier_profile'){
     $supplierId=filter_var($_POST['supplier_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
     if(!is_int($supplierId)||!isset($supplierNames[$supplierId])||!is_string($_POST['source_scope']??null))throw new DomainException('Kies leverancier en documentsoort.');
     $suggested=$profileService->suggest($operator->operatorId,$supplierId,$proposal,$_POST['source_scope']);
     $proposal=$suggested['proposal'];$genericSettings=$suggested['settings'];$profileRevision=$suggested['revision'];
     $_SESSION['material_reviews'][$reviewToken]['proposal']=$proposal;
     $_SESSION['material_reviews'][$reviewToken]['profile_suggestion']=['revision'=>$profileRevision,'settings'=>$genericSettings];
     unset($_SESSION['material_reviews'][$reviewToken]['comparison']);
     $message='Goedgekeurd profiel revisie '.$profileRevision.' als voorstel toegepast. Bevestig de nieuwe bron, datum en prijssemantiek opnieuw.';
    }else{
     $genericSettings=$review['comparison']??[];
     if(!is_array($genericSettings)||!is_int($genericSettings['supplier_id']??null)||!is_string($_POST['plan_sha256']??null)
        ||!is_string($_POST['profile_reason']??null)||($_POST['confirm_profile']??'')!=='1')throw new DomainException('Bevestig de actuele vergelijking en de reden voor het profiel.');
     $saved=$profileService->save($operator->operatorId,$genericSettings['supplier_id'],$proposal,$genericSettings,$_POST['plan_sha256'],$_POST['profile_reason']);
     $genericPlan=$saved['plan'];$profileRevision=$saved['revision'];
     if(is_array($review['profile_suggestion']??null)){
      $freshSuggestion=array_replace($genericSettings,['price_date'=>'','confirm_semantics'=>'','price_is_ex_vat'=>'']);
      $_SESSION['material_reviews'][$reviewToken]['profile_suggestion']=['revision'=>$profileRevision,'settings'=>$freshSuggestion];
     }
     $message=($saved['status']==='already_approved'?'Dit leveranciersprofiel was al goedgekeurd.':'Leveranciersprofiel goedgekeurd.').' Revisie '.$profileRevision.'. Geen prijzen gewijzigd.';
    }
   }elseif(($_POST['action']??'')==='map'){
    $reviewToken=(string)($_POST['review_token']??'');$review=$_SESSION['material_reviews'][$reviewToken]??null;
    if(!is_array($review)||$review['actor_id']!==$operator->operatorId||$review['expires']<time())throw new DomainException('De materiaalreview is verlopen.');
    $original=$review['proposal'];$matrix=$original['matrix']??[];
    if(isset($original['unmapped_tables'])&&isset($_POST['table_index'])){
      $tableIndex=filter_var($_POST['table_index'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
      if(!is_int($tableIndex)||!isset($original['unmapped_tables'][$tableIndex]))throw new DomainException('Ongeldige werkbladkeuze.');
      $matrix=$original['unmapped_tables'][$tableIndex]['matrix'];
    }
    $first=filter_var($_POST['first_row']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
    if(!is_int($first)||!is_array($matrix))throw new DomainException('Kies de eerste gegevensregel.');
    $mapping=[];
    foreach((array)($_POST['mapping']??[])as$field=>$column){
      if($column==='')continue;
      $column=filter_var($column,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>16383]]);
      if(!is_int($column))throw new DomainException('Ongeldige bronkolom.');$mapping[$field]=$column;
    }
    if($mapping===[])throw new DomainException('Koppel minimaal één bronkolom.');
    $selected=array_filter($matrix,static fn($key):bool=>is_int($key)&&$key>=$first-1,ARRAY_FILTER_USE_KEY);
    $proposal=(new \Brebo\Office\Materials\MaterialImportRows(in_array(($original['source']['kind']??''),['office_document','native_purchase_invoice'],true)))->proposeTable($selected,$mapping);
    $proposal['source']=$original['source'];$proposal['matrix']=$matrix;$proposal['unmapped_tables']=$original['unmapped_tables']??[];
    $proposal['profile_first_data_row']=$first;
    if(is_string($original['profile_sheet']??null)&&$matrix===($original['matrix']??null)){
     $proposal['profile_sheet']=$original['profile_sheet'];$proposal['method']='xlsx';
     foreach($proposal['rows']as&$row)$row['source_row']=$original['profile_sheet'].':'.$row['source_row'];unset($row);
     $proposal['unmapped_tables']=[];
     foreach($original['issues']??[]as$warning)if(is_string($warning)&&str_starts_with($warning,'Excel bevat formules:'))$proposal['issues'][]=$warning;
    }
    $_SESSION['material_reviews'][$reviewToken]['proposal']=$proposal;
    unset($_SESSION['material_reviews'][$reviewToken]['comparison'],$_SESSION['material_reviews'][$reviewToken]['profile_suggestion']);
   }elseif(($_POST['action']??'')==='preview'){
    $mode=(string)($_POST['source_mode']??'file');
    if($mode==='mail_attachment'){
     if(!$nativeCatalog||!$nativeReady||!is_string($_SERVER['HTTP_ORIGIN']??null)
        ||!hash_equals('https:'.'//'.getenv('OFFICE_PUBLIC_HOST'),$_SERVER['HTTP_ORIGIN'])||($_POST['confirm_business_source']??'')!=='1'){
      http_response_code(403);exit('Bevestig de zakelijke bron en documentherkenning.');
     }
     $id=filter_var($_POST['attachment_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
     foreach(['entry','archive_sha256','entry_sha256']as$field)if(!is_string($_POST[$field]??null))throw new DomainException('Bronselectie is onvolledig.');
     if(!is_int($id)||strlen($_POST['entry'])>512||!preg_match('/^[a-f0-9]{64}$/D',$_POST['archive_sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$_POST['entry_sha256']))throw new DomainException('Ongeldige bronselectie.');
     $reader=new \Brebo\Office\Materials\MaterialSourceReader(\Brebo\Office\Materials\MaterialManagedExtraction::fromEnvironment());
     $proposal=(new \Brebo\Office\Materials\MaterialMailCatalogueSource($db))->propose($operator->operatorId,$id,$_POST['entry'],$_POST['archive_sha256'],$_POST['entry_sha256'],$reader);
    }elseif($mode==='invoice'){
     $invoiceId=filter_var($_POST['invoice_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!is_int($invoiceId))throw new InvalidArgumentException('Geldig factuurnummer vereist.');
     $proposal=(new \Brebo\Office\Materials\MaterialInvoiceSource($db))->read($operator->operatorId,$invoiceId);
    }elseif($mode==='document'){
     $id=filter_var($_POST['document_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!is_int($id))throw new InvalidArgumentException('Geldig Office-documentnummer vereist.');$proposal=$documentSource()->read($operator->operatorId,$id);
    }elseif($mode==='file'){
     $file=$_FILES['source']??null;
     if(!is_array($file)||($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK||!is_uploaded_file((string)$file['tmp_name'])||(int)$file['size']>20000000)throw new DomainException('Kies een geldig bestand van maximaal 20 MB.');
     $name=basename(str_replace('\\','/',(string)$file['name']));if(!in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),['csv','tsv','txt','xml','xlsx','docx','pdf','jpg','jpeg','png','webp','heic','heif'],true))throw new DomainException('Dit bronformaat wordt nog niet ondersteund.');
     $mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$file['tmp_name']);$id=$storeUpload((string)$file['tmp_name'],$name,(string)$mime);$proposal=$documentSource()->read($operator->operatorId,$id);
    }elseif($mode==='text'){
     $text=trim((string)($_POST['source_text']??''));if($text===''||strlen($text)>1000000)throw new DomainException('Vul maximaal 1 MB brontekst in.');
     $tmp=tempnam(sys_get_temp_dir(),'material-text-');if($tmp===false)throw new RuntimeException('Brontekst kon niet worden verwerkt.');
     try{file_put_contents($tmp,$text);$id=$storeUpload($tmp,'Materiaallijst.txt','text/plain');$proposal=$documentSource()->read($operator->operatorId,$id);}finally{@unlink($tmp);}
    }else throw new DomainException('Onbekende bronkeuze.');
    if(count($proposal['rows'])>10000)throw new DomainException('Deze bron bevat meer dan 10.000 reviewregels. Splits de bron voor een controleerbare import.');
    $reviewToken=bin2hex(random_bytes(24));
    while(count($_SESSION['material_reviews'])>=3)array_shift($_SESSION['material_reviews']);
    $_SESSION['material_reviews'][$reviewToken]=['actor_id'=>$operator->operatorId,'expires'=>time()+1800,'proposal'=>$proposal];
   }else throw new DomainException('Onbekende materiaalactie.');
  }catch(DomainException|InvalidArgumentException|OutOfBoundsException $error){http_response_code(422);$message=$error->getMessage();if(isset($review))$proposal=$review['proposal'];}
 }
 $genericReview=is_array($proposal)&&($proposal['source']['kind']??'')==='mail_attachment_preview';
 if($genericReview&&$reviewToken!==''){
  $suggestion=$_SESSION['material_reviews'][$reviewToken]['profile_suggestion']??null;
  if(is_array($suggestion)){
   if(!$profileAvailable){unset($_SESSION['material_reviews'][$reviewToken]);http_response_code(403);exit('Leveranciersprofiel niet meer beschikbaar. Lees de bron opnieuw in.');}
   $profileRevision=(int)$suggestion['revision'];
   if($genericSettings===[])$genericSettings=$suggestion['settings'];
  }
 }
 // Pagination recomputes from current approved prices, rather than treating a
 // cached comparison as a durable or publishable price version.
 if($genericReview&&($_SERVER['REQUEST_METHOD']??'')==='GET'&&$reviewToken!==''){
  $savedComparison=$_SESSION['material_reviews'][$reviewToken]['comparison']??null;
  if(is_array($savedComparison)){
   $genericSettings=$savedComparison;
   try{$genericPlan=(new \Brebo\Office\Materials\MaterialGenericPriceComparison($db))->compare($operator->operatorId,(int)$genericSettings['supplier_id'],$proposal,$genericSettings);}
   catch(DomainException|InvalidArgumentException|OutOfBoundsException $error){unset($_SESSION['material_reviews'][$reviewToken]['comparison']);http_response_code(422);$message=$error->getMessage();}
  }
 }
 $mailAvailable=$nativeCatalog&&$nativeReady&&$canImport&&getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')==='enabled'
  &&preg_match('/^[1-9][0-9]{0,18}$/D',$operator->operatorId)===1;
 $mailView=($_GET['view']??'')==='mail_catalogues'&&$reviewToken==='';
 if($mailView&&!$mailAvailable){http_response_code(403);exit('Geen toegang tot zakelijke materiaalbronnen.');}
 if($mailView&&($_SERVER['REQUEST_METHOD']??'')!=='GET'&&!$salesPublish&&!$salesOnboard){header('Allow: GET, POST');http_response_code(405);exit;}
 $mailCandidates=[];$mailPreview=null;$mailError='';$salesPlan=null;$salesError='';$salesSupplierId=null;$mailCrmRecognition=[];$mailCrmRecognizer=null;
 $onboarding=null;$onboardingError='';$onboardSearch=is_string($_GET['onboard_q']??null)?mb_substr(trim($_GET['onboard_q']),0,120):'';
 if($mailView){
  try{
   $mailSource=new \Brebo\Office\Materials\MaterialMailCatalogueSource($db);
   $mailCandidates=$mailSource->candidates($operator->operatorId);
   require_once dirname(__DIR__).'/src/Crm/OfficeCrmMailRelationCandidates.php';
   $mailCrmRecognizer=new \Brebo\Office\Crm\OfficeCrmMailRelationCandidates($db);
   try{$mailCrmRecognition=$mailCrmRecognizer->forMessages(array_column($mailCandidates,'message_id'),$operator->operatorId,static fn(string $id):bool=>true);}
   catch(Throwable $recognitionError){error_log('office_material_mail_crm_recognition_unavailable: '.$recognitionError::class);}
   if(isset($_GET['attachment_id'])){
    $attachment=filter_var($_GET['attachment_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $entry=$_GET['entry']??null;
    $mailPage=filter_var($_GET['mail_page']??'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>199]]);
    if(!is_int($attachment)||!is_int($mailPage)||($entry!==null&&(!is_string($entry)||strlen($entry)>512)))throw new DomainException('Ongeldige bronselectie.');
    $mailPreview=$mailSource->read($operator->operatorId,$attachment,$entry,$mailPage);
    $sourceMailId=$mailPreview['message_id'];
    if(!isset($mailCrmRecognition[$sourceMailId])){
     try{$mailCrmRecognition+=$mailCrmRecognizer->forMessages([$sourceMailId],$operator->operatorId,static fn(string $id):bool=>true);}
     catch(Throwable $recognitionError){error_log('office_material_mail_crm_recognition_unavailable: '.$recognitionError::class);}
    }
    if(isset($mailPreview['catalogue'])&&!isset($_GET['sales_supplier_id'])&&$registry->canOnboardSales()){
     try{$onboarding=$registry->salesOnboardingProposal($mailPreview,$onboardSearch);}
     catch(DomainException|InvalidArgumentException $error){$onboardingError=$error->getMessage();}
    }
    if(isset($_GET['sales_supplier_id'])&&isset($mailPreview['catalogue'])){
     try{
      $salesSupplierId=filter_var($_GET['sales_supplier_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
      if(!is_int($salesSupplierId)||!isset($supplierNames[$salesSupplierId]))throw new DomainException('Kies een gekoppelde CRM-leverancier.');
      $salesPlan=(new \Brebo\Office\Materials\MaterialSalesMailReview($db))->preview($operator->operatorId,$salesSupplierId,$attachment,$mailPreview['archive']['entry']);
     }catch(DomainException|InvalidArgumentException $error){http_response_code(422);$salesError=$error->getMessage();}
    }
   }
  }catch(DomainException|InvalidArgumentException $error){http_response_code(422);$mailError=$error->getMessage();}
  catch(Throwable $error){http_response_code(503);$mailError='De zakelijke bron is niet beschikbaar. Controleer de private bijlagenopslag en het mailschema.';}
 }
 $supplierView=(($_GET['view']??'')==='suppliers'||($_POST['action']??'')==='supplier_bind')&&$reviewToken==='';
 $crmSearch=is_string($_GET['crm_q']??null)?mb_substr(trim($_GET['crm_q']),0,120):'';
 $crmCandidates=$supplierView&&$canManage?$registry->candidates($crmSearch):[];
 $supplierSearch=is_string($_GET['supplier_q']??null)?mb_substr(trim($_GET['supplier_q']),0,120):'';
 $supplierPage=max(0,min(100000,(int)($_GET['supplier_page']??0)));
 $supplierRows=[];$supplierHasMore=false;
 if($supplierView){
  $supplierQuery=$canonical->prepare('SELECT id,code,name,branch,active FROM `'.$prefix.'brebo_supplier` WHERE (?=\'\' OR code LIKE ? OR name LIKE ? OR branch LIKE ?) ORDER BY name,id LIMIT 51 OFFSET '.($supplierPage*50));
  $pattern='%'.$supplierSearch.'%';
  $supplierQuery->execute([$supplierSearch,$pattern,$pattern,$pattern]);
  $supplierRows=$supplierQuery->fetchAll(PDO::FETCH_ASSOC);
  $supplierHasMore=count($supplierRows)>50;$supplierRows=array_slice($supplierRows,0,50);
 }
 $catalogSearch=is_string($_GET['q']??null)?mb_substr($_GET['q'],0,120):'';
 $catalogSupplier=filter_var($_GET['catalog_supplier']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!is_int($catalogSupplier))$catalogSupplier=null;
 $catalogPage=max(0,min(100000,(int)($_GET['catalog_page']??0)));
 // The received-source and supplier tabs do not render the current-price list.
 // Do not run its history joins after a large publication or a rejected source.
 $catalogRows=[];$catalogHasMore=false;$catalogAuthors=[];$stockRequested=false;$stockDetails=null;
 if(!$mailView&&!$supplierView&&!$genericReview){
  $catalog=new \Brebo\Office\Materials\MaterialCatalogReadModel($canonical,$prefix);
  $catalogDate=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
  $requestedDate=$_GET['catalog_date']??'';
  if(is_string($requestedDate)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$requestedDate)&&$requestedDate<=$catalogDate&&checkdate((int)substr($requestedDate,5,2),(int)substr($requestedDate,8,2),(int)substr($requestedDate,0,4))){
   $catalogDate=$requestedDate;
  }
  $catalogRows=$catalog->search($catalogSearch,$catalogSupplier,$catalogDate,$catalogPage);
  $stockRequested=isset($_GET['stock_article'])||isset($_GET['stock_price']);$stockDetails=null;
  if($stockRequested){
   $stockArticle=filter_var($_GET['stock_article']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $stockPrice=filter_var($_GET['stock_price']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if(is_int($stockArticle)&&is_int($stockPrice)){
    try{$stockDetails=$catalog->currentLinearStock($stockArticle,$stockPrice,$catalogDate);}
    catch(DomainException|JsonException $error){$stockDetails=null;}
   }
  }
  $catalogHasMore=count($catalogRows)>50;$catalogRows=array_slice($catalogRows,0,50);$catalogAuthors=[];
  foreach($catalogRows as$row)if(is_string($row['actor_id']??null))$catalogAuthors[$row['actor_id']]=$row['actor_id'];
  if($catalogAuthors!==[]){$q=$db->prepare('SELECT id,username FROM office_operator_accounts WHERE id IN ('.implode(',',array_fill(0,count($catalogAuthors),'?')).')');$q->execute(array_keys($catalogAuthors));foreach($q->fetchAll(PDO::FETCH_ASSOC)as$author)$catalogAuthors[$author['id']]=$author['username'];}
 }
}catch(Throwable $error){http_response_code(503);exit('Materialen zijn nog niet beschikbaar: controleer de canonieke artikelbron, rechten en het documentregister.');}
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
header('Content-Type: text/html; charset=utf-8');
?>
<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Materialen en prijzen · CompanyControl</title>
<link rel="stylesheet" href="/office-test/assets/office-stock.css">
</head><body><main class="stock-workspace material-workspace"><header class="stock-heading"><p>Resources / Materialen en prijzen</p><h1>Materialen en prijzen</h1><p>Controleer leveranciersartikelen uit prijslijsten, offertes en inkoopfacturen.</p></header>
<nav class="office-tabs" aria-label="Materiaalonderdelen"><a href="/office-test/materialen"<?=$supplierView||$mailView?'':' aria-current="page"'?>>Materialen en prijzen</a><a href="/office-test/materialen?view=suppliers"<?=$supplierView?' aria-current="page"':''?>>Leveranciers</a><?php if($mailAvailable):?><a href="/office-test/materialen?view=mail_catalogues"<?=$mailView?' aria-current="page"':''?>>Ontvangen prijslijsten</a><?php endif?></nav>
<?php if($message!==''):?><p class="stock-notice" role="status"><?=$h($message)?></p><?php elseif(($_GET['saved']??'')==='1'&&$supplierView):?><p class="stock-notice" role="status">Leverancierskoppeling opgeslagen.</p><?php endif?>
<?php if($mailView):?>
<section class="stock-panel"><h2>Ontvangen prijslijsten</h2><p class="muted">Mogelijke prijslijstbronnen uit originele zakelijke mailbijlagen, zonder downloaden of opnieuw uploaden. SALES-XML gebruikt de specifieke cataloguscontrole. Andere ondersteunde bestanden gebruiken de bestaande materiaalherkenning, uitsluitend na expliciete bevestiging. ZIP en gzip worden begrensd uitgelezen; kies bij meerdere bestanden het gewenste onderdeel.</p>
<?php if($mailError!==''):?><p class="material-warning" role="alert"><?=$h($mailError)?></p><?php endif?>
<div class="table"><table><thead><tr><th>Ontvangen</th><th>Onderwerp</th><th>CRM-herkenning e-mail</th><th>Bestand</th><th>Bytes</th><th>Actie</th></tr></thead><tbody>
<?php foreach($mailCandidates as$candidate):$recognition=$mailCrmRecognition[(int)$candidate['message_id']]??null;?><tr><td><?=$h($candidate['received_at'])?></td><td><?=$h($candidate['subject'])?></td><td><?php if($recognition!==null):?><strong><?=$h(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($recognition))?></strong><?php if(in_array($recognition['status'],['known_supplier','known_relation'],true)):?> · <?=$h($recognition['candidates'][0]['display_name'])?><?php endif?><br><a href="/office-test/email?inspect_mail=<?=(int)$candidate['message_id']?>#mailbord">E-mail en CRM controleren</a><?php else:?>Niet vastgesteld<?php endif?></td><td><?=$h($candidate['filename'])?></td><td><?=$h($candidate['byte_size'])?></td><td><a href="?<?=$h(http_build_query(['view'=>'mail_catalogues','attachment_id'=>$candidate['id']]))?>">Bron controleren</a></td></tr><?php endforeach?>
<?php if($mailCandidates===[]):?><tr><td colspan="6">Geen toegankelijke zakelijke bijlagen met ondersteund materiaalbronformaat gevonden.</td></tr><?php endif?>
</tbody></table></div><p class="muted">Maximaal 50 recente passende bijlagen; selectie vereist mailbox- en materiaalimportrecht.</p></section>
<?php if(is_array($mailPreview)):$archive=$mailPreview['archive'];$baseQuery=['view'=>'mail_catalogues','attachment_id'=>$mailPreview['attachment_id']];?>
<section class="stock-panel"><h2><?=$h($mailPreview['filename'])?></h2>
<?php $sourceRecognition=$mailCrmRecognition[(int)$mailPreview['message_id']]??null;if($sourceRecognition!==null):?>
<div><h3>Leveranciersherkenning vanuit de e-mail</h3><p><strong><?=$h(\Brebo\Office\Crm\OfficeCrmMailRelationCandidates::label($sourceRecognition))?></strong> · <?=$h($sourceRecognition['address']?:'Afzender niet eenduidig')?></p>
<?php if(isset($sourceRecognition['receipt_checked_at'])):?><p class="muted">Automatische importcontrole: <?=$h($sourceRecognition['receipt_checked_at'])?> UTC. Het getoonde voorstel is actueel herberekend.</p><?php endif?>
<?php if($sourceRecognition['forwarded']):?><p>Oorspronkelijke afzender uit doorgestuurde tekst: controleren, niet automatisch koppelen aan de doorstuurder.</p><?php endif?>
<?php foreach($sourceRecognition['candidates']as$c):?><p><a href="/office-test/crm/relaties/detail?id=<?=$h($c['id'])?>"><?=$h($c['display_name'])?></a> · <?=$c['supplier']?'Leverancier':'Geen leveranciersrol'?> · <?=$h($c['reason'])?></p><?php endforeach?>
<p><a href="/office-test/email?inspect_mail=<?=(int)$mailPreview['message_id']?>#mailbord">Open oorspronkelijke e-mail en CRM-voorstellen</a></p></div>
<?php endif?>
<p>Bronintegriteit gecontroleerd. <?=$h($archive['format'])?> · <?=$h($archive['archive_bytes'])?> bytes origineel · <?=$h($archive['expanded_bytes'])?> bytes uitgepakt.</p>
<?php if($archive['status']==='selection_required'):?><h3>Kies het bronbestand</h3><div class="table"><table><thead><tr><th>Archiefbestand</th><th>Bytes</th><th>Actie</th></tr></thead><tbody>
<?php foreach($archive['entries']as$entry):?><tr><td><?=$h($entry['name'])?></td><td><?=$h($entry['size'])?></td><td><a href="?<?=$h(http_build_query($baseQuery+['entry'=>$entry['name']]))?>">Controleren</a></td></tr><?php endforeach?>
</tbody></table></div>
<?php else:?><p>Bestand: <?=$h($archive['entry'])?></p><details><summary>Bronvingerafdrukken</summary><p>Archief: <?=$h($archive['archive_sha256'])?></p><p>Bestand: <?=$h($archive['entry_sha256'])?></p></details>
<?php if(isset($mailPreview['unsupported'])):?><p class="material-warning"><?=$h($mailPreview['unsupported'])?></p><?php endif?>
<?php if(isset($mailPreview['generic_preview'])):?>
<form method="post" action="/office-test/materialen">
<input type="hidden" name="action" value="preview"><input type="hidden" name="source_mode" value="mail_attachment"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>">
<input type="hidden" name="attachment_id" value="<?=$h($mailPreview['attachment_id'])?>"><input type="hidden" name="entry" value="<?=$h($archive['entry'])?>">
<input type="hidden" name="archive_sha256" value="<?=$h($archive['archive_sha256'])?>"><input type="hidden" name="entry_sha256" value="<?=$h($archive['entry_sha256'])?>">
<p>Office maakt een herkenningsvoorstel. PDF en scans gebruiken, indien geconfigureerd, de bestaande Office-documentherkenning. Er wordt niets gepubliceerd.</p>
<label><input type="checkbox" name="confirm_business_source" value="1" required> Ik heb de geselecteerde zakelijke bron gecontroleerd en geef toestemming voor verwerking via de bestaande documentherkenning indien nodig. Geen privémail.</label>
<button type="submit">Herkennen en controleren</button></form>
<?php endif?>
<?php if(isset($mailPreview['catalogue'])):$catalogue=$mailPreview['catalogue'];$meta=$catalogue['metadata'];$counts=$catalogue['summary'];$pageNumber=$catalogue['page'];$pages=(int)ceil($counts['articles']/$catalogue['page_size']);?>
<h3>SALES-catalogus · broncontrole</h3>
<p>Leverancier uit XML: <strong><?=$h(implode(' / ',$meta['supplier_name'])?:'Onbekend')?></strong> · GLN: <?=$h(implode(' / ',$meta['supplier_gln'])?:'Onbekend')?> · Catalogusnummer: <?=$h(implode(' / ',$meta['catalogue_number'])?:'Onbekend')?> · Bronstartdatum: <?=$h(implode(' / ',$meta['catalogue_start'])?:'Onbekend')?></p>
<div class="table"><table><thead><tr><th>Artikelregels</th><th>Prijsregels</th><th>Nettoprijzen</th><th>GTIN-velden</th><th>Ontbrekende identiteit</th><th>Dubbele codes</th><th>Meerdere prijzen</th><th>Ontbrekende nettoprijzen</th></tr></thead><tbody><tr>
<?php foreach(['articles','price_records','net_prices','gtin_records','missing_identity','duplicate_article_codes','multiple_prices','missing_net_price']as$key):?><td><?=$h($counts[$key])?></td><?php endforeach?>
</tr></tbody></table></div>
<?php foreach($catalogue['issues']as$issue):?><p class="material-warning"><?=$h($issue)?></p><?php endforeach?>
<p class="muted">De tabel hieronder toont letterlijke bronwaarden. Gebruik de volledige prijsvergelijking voor de omgerekende netto prijs per gebruikseenheid. Afwijkende of niet eenduidige prijsconstructies blokkeren publicatie.</p>
<h3>Prijsversie vergelijken</h3>
<?php if(is_array($onboarding)):?>
<section class="stock-panel"><h4>Leverancier uit deze bron koppelen of aanmaken</h4>
<p>Bronidentiteit: <strong><?=$h($onboarding['name'])?></strong> · GLN <?=$h($onboarding['gln'])?>. Controleer de bedrijfsidentiteit. Office gebruikt de bestaande CRM-relatie en materialenbibliotheek; er worden nog geen artikelen of prijzen gepubliceerd.</p>
<form method="get" action="/office-test/materialen" class="stock-search">
<input type="hidden" name="view" value="mail_catalogues"><input type="hidden" name="attachment_id" value="<?=$h($mailPreview['attachment_id'])?>"><input type="hidden" name="entry" value="<?=$h($archive['entry'])?>">
<label>Zoek een bestaande CRM-relatie<input name="onboard_q" maxlength="120" value="<?=$h($onboardSearch)?>"></label><button type="submit">Zoeken</button></form>
<?php if(count($onboarding['relations'])>50):?><p class="material-warning">Meer dan 50 mogelijke relaties; zoek specifieker. Nieuwe aanmaak is geblokkeerd.</p><?php endif?>
<?php $choices=array_values(array_filter(array_slice($onboarding['relations'],0,50),static fn(array $r):bool=>$r['status']==='active'&&in_array($r['relation_kind'],['company','organization'],true)));?>
<?php if($onboarding['relations']!==[]):?><p>Mogelijke bestaande relaties (naam is een voorstel, geen automatische match): <?php foreach(array_slice($onboarding['relations'],0,50)as$r):?><span><?=$h($r['display_name'].' (#'.$r['id'].', '.$r['status'].')')?>; </span><?php endforeach?></p><?php endif?>
<?php if($choices!==[]||$onboarding['can_create']):?>
<form method="post" action="?<?=$h(http_build_query($baseQuery+['entry'=>$archive['entry'],'onboard_q'=>$onboardSearch]))?>">
<input type="hidden" name="action" value="sales_supplier_onboard"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>">
<input type="hidden" name="attachment_id" value="<?=$h($mailPreview['attachment_id'])?>"><input type="hidden" name="entry" value="<?=$h($archive['entry'])?>">
<input type="hidden" name="archive_sha256" value="<?=$h($archive['archive_sha256'])?>"><input type="hidden" name="entry_sha256" value="<?=$h($archive['entry_sha256'])?>">
<input type="hidden" name="onboard_q" value="<?=$h($onboardSearch)?>">
<?php if($choices!==[]):?><input type="hidden" name="relation_choice" value="existing">
<label>Bestaande bedrijfsrelatie<select name="relation_id" required><option value="">Selecteer relatie</option><?php foreach($choices as$r):?><option value="<?=$h($r['id'])?>"><?=$h($r['display_name'].' (#'.$r['id'].')')?></option><?php endforeach?></select></label>
<p>Voeg zo nodig de leveranciersrol toe; behoud alle andere CRM-gegevens en rollen.</p>
<?php else:?><input type="hidden" name="relation_choice" value="new"><input type="hidden" name="relation_id" value="0">
<p>Nieuwe bedrijfsrelatie met leveranciersrol: <strong><?=$h($onboarding['name'])?></strong>. Onbekende adres-, KvK- en contactgegevens blijven leeg.</p><?php endif?>
<?php if($onboarding['legacy']!==[]):?><label>Bestaande cataloguscode (alleen indien deze exact bij de gekozen leverancier hoort)<input name="supplier_code" maxlength="64" list="sales-onboarding-codes" autocomplete="off"></label>
<datalist id="sales-onboarding-codes"><?php foreach(array_slice($onboarding['legacy'],0,50)as$s):?><option value="<?=$h($s['code'])?>"><?=$h($s['name'])?></option><?php endforeach?></datalist>
<p class="muted">Bestaande actieve catalogusleveranciers moeten eerst worden gereconcilieerd. Laat de code leeg om een reeds gekoppelde leverancier te gebruiken of, na reconciliatie, een nieuwe code aan te maken.</p>
<?php else:?><input type="hidden" name="supplier_code" value=""><?php endif?>
<label><input type="checkbox" name="confirm" value="1" required> Ik heb de naam, GLN en mogelijke bestaande relaties gecontroleerd en bevestig deze leverancierskoppeling.</label>
<button type="submit"><?=$choices!==[]?'Leverancier koppelen en vergelijken':'Leverancier aanmaken en vergelijken'?></button></form>
<?php else:?><p class="material-warning">Geen eenduidige actieve bedrijfsrelatie beschikbaar. Controleer bestaande relaties voordat een nieuwe leverancier wordt aangemaakt.</p><?php endif?>
</section>
<?php elseif($onboardingError!==''):?><p class="material-warning"><?=$h($onboardingError)?></p><?php endif?>
<?php if($importSuppliers===[]):?><p class="material-warning">Er is nog geen actieve gekoppelde CRM-leverancier. Gebruik de bronactie hierboven of het tabblad Leveranciers (bevoegd CRM- en leveranciersbeheer vereist).</p><?php else:?>
<form method="get" action="/office-test/materialen">
<input type="hidden" name="view" value="mail_catalogues"><input type="hidden" name="attachment_id" value="<?=$h($mailPreview['attachment_id'])?>"><input type="hidden" name="entry" value="<?=$h($archive['entry'])?>">
<label>Gekoppelde leverancier<select name="sales_supplier_id" required><option value="">Selecteer leverancier</option><?php foreach($importSuppliers as$s):?><option value="<?=$h($s['id'])?>"<?=$salesSupplierId===(int)$s['id']?' selected':''?>><?=$h($s['name'])?></option><?php endforeach?></select></label>
<button type="submit">Volledige catalogus vergelijken</button></form>
<?php endif?>
<?php if($salesError!==''):?><p class="material-warning" role="alert"><?=$h($salesError)?></p><?php endif?>
<?php if(is_array($salesPlan)):?>
<?php if($salesPlan['status']==='already_imported'):?><p class="stock-notice">Deze XML-prijsversie is al gepubliceerd (import <?=$h($salesPlan['import_id'])?>). Er worden geen dubbele prijzen aangemaakt.</p>
<?php else:$reviewMeta=$salesPlan['source']['metadata'];?><p>Berichtdatum: <?=$h($reviewMeta['message_date']??'Niet aanwezig')?> · Valuta uit catalogus: <?=$h($reviewMeta['currency']??'Per prijsregel')?> · Mutatiecode: <?=$h($reviewMeta['mutation_code'])?> (<?=$reviewMeta['mutation_code']==='4'?'mutatiebestand':'volledig bestand'?>). Ontbrekende artikelen worden niet automatisch gedeactiveerd.</p><?php $changeLabels=['new'=>'Nieuwe prijsregels bij nieuwe artikelen','up'=>'Prijs hoger','down'=>'Prijs lager','unchanged'=>'Prijs gelijk','no_previous_price'=>'Geen vergelijkbare eerdere prijs','metadata_changed'=>'Artikelgegevens gewijzigd','missing_from_source'=>'Niet in deze bron','blocked'=>'Geblokkeerde artikelregels'];?>
<div class="table"><table><thead><tr><?php foreach($changeLabels as$label):?><th><?=$h($label)?></th><?php endforeach?></tr></thead><tbody><tr><?php foreach($changeLabels as$key=>$label):?><td><?=$h($salesPlan['counts'][$key])?></td><?php endforeach?></tr></tbody></table></div>
<p class="muted">Prijsverschillen zijn per prijsregel en op ingangsdatum; ontbrekende artikelen blijven actief. Alleen volledige catalogi zonder blokkades kunnen collectief worden goedgekeurd.</p>
<?php if($salesPlan['blocked']!==[]):?><details open><summary>Geblokkeerde regels (maximaal 50 voorbeelden)</summary><div class="table"><table><thead><tr><th>Bronregel</th><th>Artikelcode</th><th>Reden</th></tr></thead><tbody><?php foreach(array_slice($salesPlan['blocked'],0,50)as$b):?><tr><td><?=$h($b['line'])?></td><td><?=$h($b['code'])?></td><td><?=$h($b['reason'])?></td></tr><?php endforeach?></tbody></table></div></details><?php endif?>
<?php if($salesPlan['missing_sample']!==[]):?><details><summary>Niet in deze bron (maximaal 50 voorbeelden)</summary><p><?=$h(implode(', ',$salesPlan['missing_sample']))?></p></details><?php endif?>
<?php $changePage=max(0,min((int)ceil(count($salesPlan['changes'])/50)-1,(int)($_GET['change_page']??0)));$changeQuery=$baseQuery+['entry'=>$archive['entry'],'sales_supplier_id'=>$salesSupplierId];?>
<p>Prijsvergelijking pagina <?=$changePage+1?> van <?=max(1,(int)ceil(count($salesPlan['changes'])/50))?> <?php foreach(['Vorige'=>$changePage-1,'Volgende'=>$changePage+1]as$label=>$target):if($target<0||$target*50>=count($salesPlan['changes']))continue;?><a href="?<?=$h(http_build_query($changeQuery+['change_page'=>$target]))?>"><?=$label?></a> <?php endforeach?></p>
<div class="table"><table><thead><tr><th>Artikel</th><th>Omschrijving</th><th>Eenheid</th><th>Geldig vanaf</th><th>Oude prijs</th><th>Nieuwe prijs</th><th>Verschil</th></tr></thead><tbody>
<?php foreach(array_slice($salesPlan['changes'],$changePage*50,50)as$c):?><tr><td><?=$h($c['code'])?></td><td><?=$h($c['description'])?></td><td><?=$h($c['unit'])?></td><td><?=$h($c['from'])?></td><td><?=$h($c['old_price']??'—')?></td><td><?=$h($c['new_price'])?></td><td><?=$h($changeLabels[$c['status']])?></td></tr><?php endforeach?>
</tbody></table></div>
<?php if($salesPlan['status']==='ready'&&\Brebo\Office\Materials\MaterialSalesMailReview::publicationEnabled()):?>
<form method="post" action="/office-test/materialen?<?=$h(http_build_query($changeQuery))?>">
<input type="hidden" name="action" value="sales_publish"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="attachment_id" value="<?=$h($mailPreview['attachment_id'])?>"><input type="hidden" name="entry" value="<?=$h($archive['entry'])?>"><input type="hidden" name="supplier_id" value="<?=$h($salesSupplierId)?>"><input type="hidden" name="plan_sha256" value="<?=$h($salesPlan['sha256'])?>">
<p>Publiceer <?=$h($salesPlan['article_count'])?> artikelregels als één gecontroleerde prijsversie van <?=$h($salesPlan['supplier']['name'])?>.</p>
<label>Reden<textarea name="reason" maxlength="500" required></textarea></label>
<label><input type="checkbox" name="confirm" value="1" required> Ik heb de leverancier en GLN, nettoprijzen exclusief btw, prijsbasis, eenheden en volledige vergelijking gecontroleerd. De getoonde catalogus mag in één transactie worden gepubliceerd.</label>
<button type="submit">Volledige prijsversie goedkeuren</button></form>
<?php elseif($salesPlan['status']==='ready'):?><p class="material-warning">Collectieve publicatie is nog niet vrijgegeven. De prijsvergelijking is wel beschikbaar.</p><?php endif?>
<?php endif;endif?>
<p>Pagina <?=$pageNumber+1?> van <?=$pages?> <?php foreach(['Vorige'=>$pageNumber-1,'Volgende'=>$pageNumber+1]as$label=>$target):if($target<0||$target>=$pages)continue;?><a href="?<?=$h(http_build_query($baseQuery+['entry'=>$archive['entry'],'mail_page'=>$target]+($salesSupplierId?['sales_supplier_id'=>$salesSupplierId]:[])))?>"><?=$label?></a> <?php endforeach?></p>
<div class="table"><table><thead><tr><th>Bronregel</th><th>Artikelcode</th><th>Omschrijving</th><th>GTIN</th><th>Besteleenheid</th><th>Gebruikseenheid</th><th>Omrekenfactor uit bron</th><th>Minimumorder</th><th>Nettoprijs uit bron</th><th>Prijsdatum uit bron</th><th>Bronvelden</th></tr></thead><tbody>
<?php foreach($catalogue['rows']as$row):?><tr>
<?php foreach(['line','code','description','gtin','order_unit','use_unit','conversion','minimum_order','net_price','price_date']as$field):?><td><?=$h($row[$field]===''?'—':$row[$field])?></td><?php endforeach?>
<td><details><summary><?=$h($row['price_count'])?> prijsregel(s), bronvelden</summary><?php if($row['raw_truncated']):?><p>Voorbeeld begrensd; origineel blijft behouden.</p><?php endif?><dl><?php foreach($row['raw_fields']as$field):?><dt><?=$h($field['path'])?></dt><dd><?=$h($field['value'])?></dd><?php endforeach?></dl></details></td>
</tr><?php endforeach?>
</tbody></table></div>
<?php endif;endif?></section><?php endif?>
<?php elseif($supplierView):?>
<section class="stock-panel"><h2>Leveranciers</h2><p class="muted">Bestaande leveranciers uit de centrale artikelbron. Artikel- en leveranciersidentiteiten blijven behouden.</p>
<form method="get" class="stock-search"><input type="hidden" name="view" value="suppliers"><label>Naam, code of vestiging<input name="supplier_q" maxlength="120" value="<?=$h($supplierSearch)?>"></label><button type="submit">Zoeken</button></form>
<div class="table"><table><thead><tr><th>Code</th><th>Leverancier</th><th>Vestiging</th><th>Status</th><?php if($nativeReady&&$nativeCatalog):?><th>CRM-leverancier</th><?php endif?></tr></thead><tbody><?php foreach($supplierRows as$supplier):$binding=$bindings[$supplier['id']]??null;?><tr><td><?=$h($supplier['code'])?></td><td><?=$h($supplier['name'])?><?php if((int)$supplier['active']===1):?><br><a href="?catalog_supplier=<?=(int)$supplier['id']?>">Prijzenboek bekijken</a><?php endif?></td><td><?=$h($supplier['branch']??'—')?></td><td><?=(int)$supplier['active']===1?'Actief':'Inactief'?></td><?php if($nativeReady&&$nativeCatalog):?><td><?=$binding?$h($binding['display_name'].' (#'.$binding['id'].')'):'Nog niet gekoppeld'?></td><?php endif?></tr><?php endforeach?><?php if($supplierRows===[]):?><tr><td colspan="<?=$nativeReady&&$nativeCatalog?5:4?>">Geen leveranciers gevonden.</td></tr><?php endif?></tbody></table></div>
<p>Pagina <?=$supplierPage+1?> <?php foreach(['Vorige'=>$supplierPage-1,'Volgende'=>$supplierPage+1]as$label=>$target):if($target<0||($label==='Volgende'&&!$supplierHasMore))continue;?><a href="?<?=$h(http_build_query(['view'=>'suppliers','supplier_q'=>$supplierSearch,'supplier_page'=>$target]))?>"><?=$label?></a> <?php endforeach?></p>
<?php if(!$canManage):?><p class="muted">Leveranciersbeheer vereist een gereconcilieerde native artikelbron, beheerbevoegdheid en materiaalimportrecht.</p><?php endif?></section>
<?php if($canManage):?><section class="stock-panel"><h2>CRM-leverancier koppelen</h2><p class="muted">Maak de bedrijfsrelatie eerst in Relaties aan met de leveranciersrol. Hergebruik de bestaande cataloguscode als die al aanwezig is. Er worden geen bestaande leveranciersgegevens gewijzigd.</p>
<form method="get" class="stock-search"><input type="hidden" name="view" value="suppliers"><label>Zoek nog niet gekoppelde CRM-leverancier<input name="crm_q" value="<?=$h($crmSearch)?>" maxlength="120"></label><button type="submit">Zoeken</button></form>
<?php if($crmCandidates===[]):?><p>Geen nog niet gekoppelde actieve CRM-leveranciers gevonden.</p><?php else:?>
<form method="post" action="/office-test/materialen?view=suppliers"><input type="hidden" name="action" value="supplier_bind"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>">
<div class="material-fields"><label>CRM-leverancier<select name="relation_id" required><option value="">Selecteer leverancier</option><?php foreach($crmCandidates as$c):?><option value="<?=$h($c['id'])?>"><?=$h($c['display_name'].' (#'.$c['id'].')')?></option><?php endforeach?></select></label>
<label>Actie<select name="mode"><option value="link">Bestaande catalogusleverancier koppelen</option><option value="create">Nieuwe catalogusleverancier uit CRM</option></select></label><label>Exacte bestaande code (leeg bij nieuw)<input name="supplier_code" maxlength="64"></label></div>
<label>Reden<textarea name="reason" rows="2" maxlength="500" required></textarea></label><label><input type="checkbox" name="confirm" value="1" required> Ik heb de identiteit en eventuele bestaande leverancier gecontroleerd.</label><button type="submit">Koppeling opslaan</button></form><?php endif?></section><?php endif?>
<?php else:?>
<?php if(!$genericReview):?><section class="stock-panel"><h2>Vaste materialenprijslijst · Prijzenboek</h2><p class="muted">Basisprijzen op de gekozen peildatum in EUR exclusief btw per gebruikseenheid. Prijsversies uit eerdere importen blijven bewaard.</p>
<form method="get"><div class="material-fields"><label>Artikelcode, omschrijving of leverancier<input name="q" maxlength="120" value="<?=$h($catalogSearch)?>"></label><label>Peildatum<input type="date" name="catalog_date" value="<?=$h($catalogDate)?>" max="<?=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d')?>"></label><label>Leverancier<select name="catalog_supplier"><option value="">Alle leveranciers</option><?php foreach($suppliers as$supplier):?><option value="<?=$h($supplier['id'])?>"<?=$catalogSupplier===(int)$supplier['id']?' selected':''?>><?=$h($supplier['name'])?></option><?php endforeach?></select></label></div><button type="submit">Zoeken</button></form>
<div class="table"><table><thead><tr><th>Leverancier</th><th>Artikelcode</th><th>Omschrijving</th><th>Prijs excl. btw</th><th>Eenheid</th><th>Prijsdatum</th><th>Goedgekeurd door</th><th>Technische variant</th></tr></thead><tbody><?php foreach($catalogRows as$row):?><tr><td><?=$h($row['supplier'])?></td><td><?=$h($row['article_code'])?></td><td><?=$h($row['description'])?></td><td>€ <?=$h(number_format((float)$row['net_price'],4,',','.'))?></td><td><?=$h($row['unit'])?></td><td><?=$h($row['valid_from'])?></td><td><?=$h($catalogAuthors[$row['actor_id']]??'Bestaande artikelbron')?><?php if($row['reviewed_at']!==null):?><br><span class="muted"><?=$h((new DateTimeImmutable('@'.(int)$row['reviewed_at']))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i'))?></span><?php endif?></td><td><?php if($row['reviewed_at']!==null):?><a href="?<?=$h(http_build_query(['q'=>$catalogSearch,'catalog_supplier'=>$catalogSupplier,'catalog_date'=>$catalogDate,'catalog_page'=>$catalogPage,'stock_article'=>$row['supplier_article_id'],'stock_price'=>$row['price_id']]))?>#technische-variant">Handelslengte bekijken</a><?php else:?>Niet beoordeeld<?php endif?></td></tr><?php endforeach?><?php if($catalogRows===[]):?><tr><td colspan="8">Geen materialen gevonden op deze peildatum.</td></tr><?php endif?></tbody></table></div>
<p>Pagina <?=$catalogPage+1?> <?php foreach(['Vorige'=>$catalogPage-1,'Volgende'=>$catalogPage+1]as$label=>$target):if($target<0||($label==='Volgende'&&!$catalogHasMore))continue;?><a href="?<?=$h(http_build_query(['q'=>$catalogSearch,'catalog_supplier'=>$catalogSupplier,'catalog_date'=>$catalogDate,'catalog_page'=>$target]))?>"><?=$label?></a> <?php endforeach?></p></section>
<?php if($stockRequested):?><section class="stock-panel" id="technische-variant"><h2>Technische materiaalvariant</h2><?php if($stockDetails===null):?><p>Geen actuele beoordeelde handelslengte of prijsbasis beschikbaar. Vul de gegevens in tijdens de bestaande materiaalreview.</p><?php else:?><p><strong><?=$h($stockDetails['supplier'].' · '.$stockDetails['article_code'])?></strong> — <?=$h($stockDetails['description'])?></p><dl><dt>Profielcode</dt><dd><?=$h($stockDetails['profile_key'])?></dd><dt>Handelslengte</dt><dd><?=$h($stockDetails['stock_length_mm'])?> mm</dd><dt>Stuks per verpakking</dt><dd><?=$h($stockDetails['pack_size'])?></dd><dt>Exacte prijs excl. btw</dt><dd>€ <?=$h($stockDetails['unit_price'])?> per <?=$h(['stock'=>'handelslengte','m'=>'meter','package'=>'verpakking'][$stockDetails['price_basis']])?></dd><dt>Bron</dt><dd><?=$h($stockDetails['source_reference'])?> · import <?=$h($stockDetails['length_source_revision'])?> · prijsdatum <?=$h($stockDetails['source_price_date'])?></dd></dl><?php endif?></section><?php endif?>
<?php if($nativeCatalog&&!$nativeReady):?><p class="muted">Materiaalimport wacht op vrijgave van de gereconcilieerde artikelbron.</p><?php elseif($canImport&&$importSuppliers===[]):?><p class="muted">Koppel eerst een actieve leverancier op de tab Leveranciers.</p><?php endif?>
<?php if($canImport&&$importSuppliers!==[]):?><section class="stock-panel"><h2>Bron inlezen</h2><form method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="action" value="preview">
<label>Bron<select name="source_mode"><option value="file">Bestand uploaden</option><option value="text">Tekst plakken</option><option value="invoice"<?=isset($_GET['invoice_id'])?' selected':''?>>Bestaande inkoopfactuur</option><option value="document">Bestaand Office-document uit dossier of e-mail</option></select></label>
<label>Bestand<input type="file" name="source" accept=".csv,.tsv,.txt,.xml,.xlsx,.docx,.pdf,.jpg,.jpeg,.png,.webp,.heic,.heif"></label><p class="muted">Maximaal 20 MB. PDF en scans gebruiken de geconfigureerde Office-documentherkenning.</p>
<label>Brontekst<textarea name="source_text" rows="4"></textarea></label><div class="material-fields"><label>Inkoopfactuurnummer in Office<input name="invoice_id" inputmode="numeric" value="<?=$h($_GET['invoice_id']??'')?>"></label><label>Office-documentnummer<input name="document_id" inputmode="numeric" value="<?=$h($_GET['document_id']??'')?>"></label></div><button type="submit">Inlezen en controleren</button></form></section><?php endif;endif?>
<?php if(is_array($proposal)):$mailProposal=($proposal['source']['kind']??'')==='mail_attachment_preview';?><section class="stock-panel"><h2>Herkenning controleren</h2>
<?php if($mailProposal):?><p>Zakelijke bron: <?=$h($proposal['source']['entry'])?>. Herkenning, veldkoppeling en prijsvergelijking. Prijsversies worden alleen na afzonderlijke, bevoegde goedkeuring gepubliceerd.</p><details><summary>Gecontroleerde bronvingerafdrukken</summary><p>Originele bijlage: <?=$h($proposal['source']['archive_sha256'])?></p><p>Geselecteerd bestand: <?=$h($proposal['source']['sha256'])?></p></details><?php endif?><p class="muted">Neem uitsluitend materiaalregels op. Transport, arbeid en onderaanneming horen niet automatisch in de materialenprijslijst.</p>
<?php foreach($proposal['issues']??[]as$issue):?><p class="material-warning"><?=$h($issue)?></p><?php endforeach?>
<?php if($mailProposal):?>
<section class="stock-panel"><h3>Leveranciersprofielen</h3>
<?php if(!$profileAvailable):?><p class="muted">Duurzame leveranciersprofielen wachten op schemaverificatie en vrijgave.</p>
<?php elseif(!\Brebo\Office\Materials\MaterialSupplierProfileService::supports($proposal)):?><p class="muted">Een leveranciersprofiel vereist één eenduidige brontabel met kopregel. Controleer andere bronnen handmatig.</p>
<?php else:?>
<p class="muted">Een eerder goedgekeurde indeling kan als voorstel worden hergebruikt voor dezelfde leverancier, documentsoort en exacte kolomkoppen. Nieuwe datum, bron en prijssemantiek altijd opnieuw bevestigen.</p>
<?php if($profileRevision!==null):?><p>Leveranciersprofiel revisie <?=$h($profileRevision)?>.</p><?php endif?>
<form method="post" action="/office-test/materialen">
<input type="hidden" name="action" value="apply_supplier_profile"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>">
<div class="material-fields"><label>Leverancier voor profiel<select name="supplier_id" required><option value="">Kies leverancier</option><?php foreach($importSuppliers as$s):?><option value="<?=$h($s['id'])?>"<?=($genericSettings['supplier_id']??null)===(int)$s['id']?' selected':''?>><?=$h($s['name'])?></option><?php endforeach?></select></label>
<label>Documentsoort<select name="source_scope" required><option value="">Kies documentsoort</option><?php foreach(['partial_catalogue'=>'Prijslijst (deel)','complete_catalogue'=>'Volledige prijslijst','offer'=>'Leveranciersofferte','invoice'=>'Inkoopfactuur']as$key=>$label):?><option value="<?=$key?>"<?=($genericSettings['source_scope']??'')===$key?' selected':''?>><?=$h($label)?></option><?php endforeach?></select></label></div>
<button type="submit">Passend goedgekeurd profiel toepassen</button></form>
<?php endif?></section><?php endif?>
<?php if(!empty($proposal['matrix'])):
$matrix=$proposal['matrix'];$columns=[];foreach(array_slice($matrix,0,20,true)as$rawRow)foreach(array_keys($rawRow)as$column)$columns[(int)$column]=(int)$column;ksort($columns);
?><details<?=($proposal['rows']??[])===[]?' open':''?>><summary>Bronkolommen controleren of koppelen</summary><form method="post"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="action" value="map"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>">
<?php if(!empty($proposal['unmapped_tables'])):?><label>Werkblad<select name="table_index"><?php foreach($proposal['unmapped_tables']as$index=>$table):?><option value="<?=$index?>"><?=$h($table['sheet'])?></option><?php endforeach?></select></label><?php endif?>
<div class="table"><table><thead><tr><th>Bronregel</th><?php foreach($columns as$column):?><th>Kolom <?=$column+1?></th><?php endforeach?></tr></thead><tbody><?php foreach(array_slice($matrix,0,8,true)as$index=>$rawRow):?><tr><td><?=$index+1?></td><?php foreach($columns as$column):?><td><?=$h($rawRow[$column]??'')?></td><?php endforeach?></tr><?php endforeach?></tbody></table></div>
<div class="material-fields"><?php foreach(['supplier'=>'Leverancier','article_code'=>'Artikelcode','description'=>'Omschrijving','price'=>'Prijs','unit'=>'Eenheid','price_quantity'=>'Prijs per aantal','source_price_unit'=>'Bronprijseenheid','use_per_price_unit'=>'Gebruikseenheden per bronprijseenheid','discount_percentage'=>'Korting','currency'=>'Valuta']+($mailProposal?[]:['replaces_code'=>'Vervangt artikelcode','stock_profile_key'=>'Profielcode (zaagmateriaal)','stock_length_mm'=>'Handelslengte mm','stock_pack_size'=>'Stuks per verpakking','stock_price_basis'=>'Zaagprijsbasis'])as$field=>$label):?><label><?=$label?><select name="mapping[<?=$field?>]"><option value="">Niet in de bron</option><?php foreach($columns as$column):?><option value="<?=$column?>"<?=isset($proposal['mapping'][$field])&&$proposal['mapping'][$field]===$column?' selected':''?>>Kolom <?=$column+1?></option><?php endforeach?></select></label><?php endforeach?></div>
<label>Eerste gegevensregel<input type="number" name="first_row" min="1" max="100000" value="<?=$h($proposal['profile_first_data_row']??1)?>" required></label><button type="submit">Veldkoppeling toepassen</button></form></details>
<?php endif?>
<?php if(($proposal['rows']??[])!==[]):
$inputLimit=(int)ini_get('max_input_vars');$fieldsPerRow=$mailProposal?10:15;$pageSize=$inputLimit<=0?100:min(100,max(1,intdiv(max(32+$fieldsPerRow,$inputLimit)-32,$fieldsPerRow)));$page=min($page,max(0,(int)ceil(count($proposal['rows'])/$pageSize)-1));$visibleRows=array_slice($proposal['rows'],$page*$pageSize,$pageSize,true);$firstRow=reset($proposal['rows']);
?><p><?=count($proposal['rows'])?> nog te beoordelen regel(s) · pagina <?=$page+1?> van <?=(int)ceil(count($proposal['rows'])/$pageSize)?></p><nav><?php if($page>0):?><a href="?review_token=<?=$h($reviewToken)?>&amp;page=<?=$page-1?>">Vorige regels</a> <?php endif?><?php if(($page+1)*$pageSize<count($proposal['rows'])):?><a href="?review_token=<?=$h($reviewToken)?>&amp;page=<?=$page+1?>">Volgende regels</a><?php endif?></nav>
<?php if($mailProposal):?>
<section class="stock-panel"><h3>Prijsvergelijking met bestaande leverancier</h3>
<p class="muted">Vergelijk alle herkende regels in de selectie, niet alleen de zichtbare pagina. De gekozen leverancier, documentsoort, prijsdatum en prijsbasis worden expliciet bevestigd. Een offerte of factuur is geen volledige prijslijst. Ontbrekende velden worden niet stilzwijgend aangevuld.</p>
<form method="post" action="/office-test/materialen">
<input type="hidden" name="action" value="compare_mail_prices"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>">
<div class="material-fields">
<label>Gekoppelde leverancier<select name="supplier_id" required><option value="">Kies leverancier</option><?php foreach($importSuppliers as$s):?><option value="<?=$h($s['id'])?>"<?=($genericSettings['supplier_id']??null)===(int)$s['id']?' selected':''?>><?=$h($s['name'])?></option><?php endforeach?></select></label>
<label>Soort en omvang bron<select name="source_scope" required><option value="">Kies documentsoort</option><?php foreach(['partial_catalogue'=>'Prijslijst (deel)','complete_catalogue'=>'Volledige prijslijst, alle bronregels gecontroleerd','offer'=>'Leveranciersofferte','invoice'=>'Inkoopfactuur (netto materiaalregels)']as$key=>$label):?><option value="<?=$key?>"<?=($genericSettings['source_scope']??'')===$key?' selected':''?>><?=$h($label)?></option><?php endforeach?></select></label>
<label>Prijsdatum uit bron<input type="date" name="price_date" value="<?=$h($genericSettings['price_date']??'')?>" required></label>
<label>Gecontroleerde valuta<select name="currency" required><option value="">Kies valuta</option><option value="EUR"<?=($genericSettings['currency']??'')==='EUR'?' selected':''?>>EUR</option></select></label>
<label>Getalnotatie<select name="number_format" required><option value="">Kies getalnotatie</option><?php foreach(['auto'=>'Automatisch, twijfel blokkeert','nl'=>'Nederlands: 1.234,56','international'=>'Internationaal: 1,234.56']as$key=>$label):?><option value="<?=$key?>"<?=($genericSettings['number_format']??'')===$key?' selected':''?>><?=$h($label)?></option><?php endforeach?></select></label>
<label>Betekenis prijs uit bron<select name="price_kind" required><option value="">Kies prijssoort</option><option value="gross_before_discount"<?=($genericSettings['price_kind']??'')==='gross_before_discount'?' selected':''?>>Bruto excl. btw: korting nog toepassen</option><option value="net_after_discount"<?=($genericSettings['price_kind']??'')==='net_after_discount'?' selected':''?>>Netto excl. btw: korting al verwerkt</option></select></label>
<label>Prijs per aantal als dit veld ontbreekt<input name="default_price_quantity" maxlength="32" value="<?=$h($genericSettings['default_price_quantity']??'')?>" placeholder="Alleen na broncontrole"></label>
<label>Korting % bij brutoprijs als veld ontbreekt<input name="default_discount" maxlength="32" value="<?=$h($genericSettings['default_discount']??'')?>" placeholder="Bijv. 0 bij bevestigde brutoprijs zonder korting"></label></div>
<label><input type="checkbox" name="price_is_ex_vat" value="1" required<?=($genericSettings['price_is_ex_vat']??'')==='1'?' checked':''?>> De bronprijzen zijn exclusief btw.</label>
<label><input type="checkbox" name="confirm_semantics" value="1" required<?=($genericSettings['confirm_semantics']??'')==='1'?' checked':''?>> Ik heb de leverancier, materiaalregels, documentsoort, prijsdatum, kortingen, gebruikseenheden en eventuele prijsbasis gecontroleerd. De vergelijking wijzigt geen prijzen.</label>
<button type="submit">Herkende prijzen vergelijken</button></form>
<?php if(is_array($genericPlan)):
$compareLabels=['new'=>'Nieuw artikel','up'=>'Hoger','down'=>'Lager','unchanged'=>'Gelijk','no_previous_price'=>'Geen vergelijkbare prijs','metadata_changed'=>'Omschrijving gewijzigd','blocked'=>'Geblokkeerd','missing_from_source'=>'Niet in volledige bron'];
$compareCount=count($genericPlan['changes']);$comparePage=max(0,min(max(0,(int)ceil($compareCount/50)-1),(int)($_GET['compare_page']??0)));
?><h4>Prijsvergelijking · <?=$h($genericPlan['supplier']['name'])?></h4>
<p><?=$h($genericPlan['row_count'])?> herkende regels · <?=$h($genericPlan['settings']['price_date'])?> · EUR excl. btw per gebruikseenheid. Alleen een controlevoorstel.</p>
<div class="table"><table><thead><tr><?php foreach($compareLabels as$label):?><th><?=$h($label)?></th><?php endforeach?></tr></thead><tbody><tr><?php foreach($compareLabels as$key=>$label):?><td><?=$h($key==='missing_from_source'&&!$genericPlan['missing_evaluated']?'Niet beoordeeld':$genericPlan['counts'][$key])?></td><?php endforeach?></tr></tbody></table></div>
<?php if($genericPlan['blocked']!==[]):?><details open><summary>Geblokkeerde regels (maximaal 50 voorbeelden)</summary><div class="table"><table><thead><tr><th>Bronregel</th><th>Artikelcode</th><th>Reden</th></tr></thead><tbody><?php foreach(array_slice($genericPlan['blocked'],0,50)as$b):?><tr><td><?=$h($b['line'])?></td><td><?=$h($b['code'])?></td><td><?=$h($b['reason'])?></td></tr><?php endforeach?></tbody></table></div></details><?php endif?>
<?php if($genericPlan['missing_sample']!==[]):?><details><summary>Niet in volledige bron (maximaal 50 voorbeelden)</summary><p><?=$h(implode(', ',$genericPlan['missing_sample']))?></p></details><?php endif?>
<p>Vergelijking pagina <?=$comparePage+1?> van <?=max(1,(int)ceil($compareCount/50))?> <?php foreach(['Vorige'=>$comparePage-1,'Volgende'=>$comparePage+1]as$label=>$target):if($target<0||$target*50>=$compareCount)continue;?><a href="?<?=$h(http_build_query(['review_token'=>$reviewToken,'page'=>$page,'compare_page'=>$target]))?>"><?=$label?></a> <?php endforeach?></p>
<div class="table"><table><thead><tr><th>Bronregel</th><th>Artikelcode</th><th>Omschrijving</th><th>Eenheid</th><th>Eerdere prijs</th><th>Eerdere bron / datum</th><th>Nieuwe bronprijs omgerekend</th><th>Verschil per eenheid</th><th>Wijziging</th></tr></thead><tbody><?php foreach(array_slice($genericPlan['changes'],$comparePage*50,50)as$c):?><tr><td><?=$h($c['line'])?></td><td><?=$h($c['code'])?></td><td><?=$h($c['description'])?><?php if($c['description_changed']):?><p class="material-warning">Omschrijving gewijzigd.</p><?php endif?></td><td><?=$h($c['unit'])?></td><td><?=$h($c['old_price']??'—')?></td><td><?=$h(($c['old_source']??'').' '.($c['old_date']??''))?></td><td><?=$h($c['new_price'])?><details><summary>Prijsberekening</summary><p>Bronprijs: <?=$h($c['source_price'])?> · per <?=$h($c['price_quantity'])?> · toegepaste korting <?=$h($c['discount_applied'])?>%<?php if($c['source_price_unit']!==''):?> · <?=$h($c['use_per_price_unit'])?> gebruikseenheden per <?=$h($c['source_price_unit'])?><?php endif?></p></details></td><td><?=$h($c['difference']??'—')?></td><td><?=$h($compareLabels[$c['status']])?></td></tr><?php endforeach?></tbody></table></div>
<details><summary>Vingerafdruk vergelijking</summary><p><?=$h($genericPlan['sha256'])?></p></details><p>De vergelijking zelf wijzigt geen bestaande artikelen, prijzen, calculaties, werkbegrotingen of facturen.</p>
<?php if(\Brebo\Office\Materials\MaterialGenericMailPublication::enabled()&&$canManage):
$publicationBlocker=\Brebo\Office\Materials\MaterialGenericMailPublication::blocker($proposal,$genericPlan);
if($publicationBlocker!==null):?><p class="material-warning">Publicatie geblokkeerd: <?=$h($publicationBlocker)?></p>
<?php else:?><details><summary>Gecontroleerde prijsversie publiceren</summary>
<p>Publiceer alle <?=$h($genericPlan['row_count'])?> vergeleken materiaalregels als één nieuwe prijsversie. Eerdere prijsversies blijven bewaard; afwezige artikelen worden niet gedeactiveerd. Bevestig de oorspronkelijke bron, juiste leverancier, alle materiaalregels, eenheden, prijsdatum en prijssemantiek.</p>
<form method="post" action="/office-test/materialen"><input type="hidden" name="action" value="publish_mail_catalogue"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>"><input type="hidden" name="publication_sha256" value="<?=$h($genericPlan['sha256'])?>">
<label>Reden<textarea name="publication_reason" maxlength="500" required></textarea></label><label><input type="checkbox" name="confirm_catalogue_publication" value="1" required> Ik keur de volledige getoonde selectie en berekende prijsversie goed.</label><button type="submit">Gecontroleerde prijsversie publiceren</button></form></details>
<?php endif;else:?><p class="muted">Generieke prijspublicatie wacht op afzonderlijke vrijgave of bevoegdheid.</p><?php endif?>
<?php if($profileAvailable&&$canManage&&$genericPlan['blocked']===[]&&is_int($proposal['profile_first_data_row']??null)&&\Brebo\Office\Materials\MaterialSupplierProfileService::supports($proposal)):?>
<details><summary>Deze gecontroleerde indeling als leveranciersprofiel goedkeuren</summary>
<p>Bewaar alleen de veldkoppeling en gecontroleerde prijsinstellingen als versie. Geen broninhoud, prijsdatum of automatische goedkeuring voor een volgende bron.</p>
<form method="post" action="/office-test/materialen"><input type="hidden" name="action" value="save_supplier_profile"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>"><input type="hidden" name="plan_sha256" value="<?=$h($genericPlan['sha256'])?>">
<label>Reden<textarea name="profile_reason" maxlength="500" required></textarea></label><label><input type="checkbox" name="confirm_profile" value="1" required> Ik keur deze exacte veldkoppeling en prijssemantiek goed als voorstel voor volgende bronnen van deze leverancier.</label><button type="submit">Leveranciersprofiel goedkeuren</button></form></details>
<?php endif?>
<?php endif?></section>
<div class="table"><table><thead><tr><?php foreach(['Bronregel','Leverancier','Artikelcode','Omschrijving','Prijs uit bron','Prijs per aantal','Bronprijseenheid','Gebruikseenheden per bronprijseenheid','Gebruikseenheid','Korting %','Bron / controle']as$label):?><th><?=$h($label)?></th><?php endforeach?></tr></thead><tbody>
<?php foreach($visibleRows as$row):?><tr><?php foreach(['source_row','supplier','article_code','description','price','price_quantity','source_price_unit','use_per_price_unit','unit','discount_percentage']as$field):?><td><?=$h(($row[$field]??'')===''?'—':$row[$field])?></td><?php endforeach?><td><?php foreach($row['issues']??[]as$issue):?><p class="material-warning"><?=$h($issue)?></p><?php endforeach?><?=$h($row['source_fragment']??'')?></td></tr><?php endforeach?>
</tbody></table></div>
<?php else:?>
<form method="post"><input type="hidden" name="visible_rows" value="<?=$h(implode(',',array_keys($visibleRows)))?>"><input type="hidden" name="csrf" value="<?=$h($_SESSION['material_csrf'])?>"><input type="hidden" name="action" value="publish"><input type="hidden" name="review_token" value="<?=$h($reviewToken)?>">
<div class="material-fields"><label>Bestaande leverancier<select name="supplier_id" required><option value="">Kies leverancier…</option><?php foreach($importSuppliers as$supplier):?><option value="<?=$h($supplier['id'])?>"><?=$h($supplier['name'])?></option><?php endforeach?></select></label><label>Prijsdatum<input type="date" name="price_date" required value="<?=$h($firstRow['price_date']??date('Y-m-d'))?>"></label><label>Valuta<input name="currency" maxlength="3" value="<?=$h($firstRow['currency']??'EUR')?>" required></label><label>Getalnotatie<select name="number_format"><option value="auto">Automatisch, twijfel blijft open</option><option value="nl">Nederlands: 1.234,56</option><option value="international">Internationaal: 1,234.56</option></select></label></div>
<p class="muted">Een bestaande artikelcode krijgt een nieuwe prijsversie. Vul bij een opvolger de oude code van dezelfde leverancier in. De nieuwe ingangsdatum moet na de vorige prijsdatum liggen.</p>
<label><input type="checkbox" name="confirm_replace" value="1"> Ik bevestig de aangegeven vervangingen. Vanaf de prijsdatum vervallen de oude codes voor nieuwe keuzes. Bestaande calculaties, projecten en werkbegrotingen behouden hun prijzen.</label>
<p class="muted">Optionele zaaggegevens: gebruik dezelfde gecontroleerde profielcode uitsluitend voor technisch uitwisselbare artikelen; handelslengte in hele mm, stuks per verpakking en prijsbasis handelslengte, meter of verpakking. Laat alle vier velden leeg als de bron onvoldoende informatie bevat.</p><label><input type="checkbox" name="select_visible" value="1"> Alle getoonde regels zijn gecontroleerd materiaal en mogen worden opgenomen.</label><div class="table"><table><thead><tr><th>Materiaal opnemen</th><th>Leverancier uit bron</th><th>Artikelcode</th><th>Omschrijving</th><th>Prijs uit bron</th><th>Prijs per aantal</th><th>Bronprijseenheid</th><th>Gebruikseenheden per bronprijseenheid</th><th>Gebruikseenheid</th><th>Korting %</th><th>Profielcode (optioneel)</th><th>Handelslengte mm</th><th>Stuks per verpakking</th><th>Zaagprijsbasis</th><th>Vervangt artikelcode</th><th>Bron / controle</th></tr></thead><tbody>
<?php foreach($visibleRows as$i=>$row):?><tr><td><input aria-label="Materiaalregel <?=$i+1?> opnemen" type="checkbox" name="rows[<?=$i?>][selected]" value="1"></td><?php foreach(['supplier','article_code','description','price','price_quantity','source_price_unit','use_per_price_unit','unit','discount_percentage','stock_profile_key','stock_length_mm','stock_pack_size','stock_price_basis','replaces_code']as$field):?><td><input aria-label="<?=$h($field)?> regel <?=$i+1?>" name="rows[<?=$i?>][<?=$h($field)?>]" value="<?=$h($row[$field]??(in_array($field,['price_quantity'],true)?'1':($field==='discount_percentage'?'0':'')))?>"></td><?php endforeach?><td class="source"><?=$h($row['source_fragment']??('Bronregel '.($row['source_row']??$i+1)))?><?php foreach($row['issues']??[]as$issue):?><p class="material-warning"><?=$h($issue)?></p><?php endforeach?></td></tr><?php endforeach?>
</tbody></table></div><label><input type="checkbox" name="price_is_ex_vat" value="1" required> De geselecteerde prijzen, prijsbasis, korting, gebruikseenheden en ingevulde technische gegevens zijn gecontroleerd; de prijzen zijn exclusief btw.</label><button type="submit">Goedgekeurde materialen en prijsversies opslaan</button></form><?php endif;endif?></section><?php endif?>
<?php endif?>
</main></body></html>
