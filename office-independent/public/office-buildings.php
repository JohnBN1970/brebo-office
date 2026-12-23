<?php
declare(strict_types=1);

// Read-only buildings linked to projects visible to the current Office operator.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; img-src 'self' https://service.pdok.nl https://geo.api.vlaanderen.be data:; base-uri 'none'; frame-ancestors 'none'");
if (!in_array(($_SERVER['REQUEST_METHOD'] ?? ''), ['GET', 'POST'], true)) {
  header('Allow: GET, POST');
  http_response_code(405);
  exit;
}
if (getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
  || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled') {
  http_response_code(503);
  exit('Gebouwen zijn nog niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowedHost = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowedHost) || $allowedHost === '' || !hash_equals($allowedHost, (string)$host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
  http_response_code(403);
  exit;
}
try {
  foreach ([
    'OfficeMount.php',
    'WebsiteCrmOperatorContext.php',
    'WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php',
    'WebsiteOfficeCrmCookieSessionProvider.php',
  ] as $file) require_once dirname(__DIR__) . '/src/Intake/' . $file;
  $db = new PDO(
    getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
    getenv('OFFICE_INTAKE_DB_USER') ?: '',
    getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
  );
  $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time()
  );
  $operator = $provider->currentOperator();
  if ($operator === null) {
    header('Location: ' . \Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302);
    exit;
  }
  $registerReady=getenv('OFFICE_BASE_PATH')==='/office-test' && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled';
  $canCreate=false;
  $registerToken='';
  $registerError='';
  $newBuilding=[];
  if ($registerReady && getenv('OFFICE_BUILDING_CREATE_ENABLED')==='enabled') {
    $p=$db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1');
    $p->execute([$operator->operatorId]);
    $secret=getenv('OFFICE_CL204_CSRF_SECRET');
    $canCreate=(int)$p->fetchColumn()===1 && is_string($secret) && strlen($secret)>=32 && strlen((string)$operator->sessionId)===64;
    if ($canCreate) $registerToken=hash_hmac('sha256','building-register-create',(string)$operator->sessionId.$secret);
  }
  if (($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array(($_POST['building_action']??null),['create','search_pdok'],true)) {
    if (isset($_GET['id']) || !$canCreate || !is_string($_POST['csrf_token']??null) || !hash_equals($registerToken,$_POST['csrf_token'])) {http_response_code(403);exit;}
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateService.php';
    $newBuilding=is_array($_POST['new_building']??null)?$_POST['new_building']:[];
    unset($newBuilding['pdok_results']);
    if (($_POST['building_action']??null)==='search_pdok') {
        if (getenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED')!=='enabled') {http_response_code(403);exit;}
        try {
            require_once dirname(__DIR__).'/src/Buildings/OfficePdokAddressLookup.php';
            require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
            $query=\Brebo\Office\Buildings\OfficeBuildingCreateForm::searchQuery($newBuilding);
            if (!is_string($query)) throw new DomainException('Invalid query');
            $newBuilding['pdok_results']=(new \Brebo\Office\Buildings\OfficePdokAddressLookup())->search($query);
            if ($newBuilding['pdok_results']===[]) $registerError='Geen BAG-adressen gevonden.';
        } catch (Throwable $e) {$registerError='PDOK zoeken mislukt. Controleer het adres of probeer opnieuw.';}
    } else
    try {
      (new \Brebo\Office\Buildings\OfficeBuildingCreateService($db))->createForOperator($newBuilding,(int)$operator->operatorId,static fn():bool=>$canCreate);
      header('Location: /office-test/gebouwen',true,303);exit;
    } catch (DomainException $e) {
      $registerError=$e->getMessage()==='building_address_candidate_exists'?'Dit adres bestaat mogelijk al.':'Ongeldige gebouwgegevens.';
    } catch (Throwable $e) {$registerError='Gebouw aanmaken mislukt.';}
  }
  $statement = $db->prepare(
    "SELECT b.id, b.building_name, b.street_address, b.postal_code, b.city,
            COUNT(DISTINCT pb.project_id) AS project_count,
            NULL AS active_zone_count
       FROM office_buildings b
       INNER JOIN office_project_buildings pb ON pb.building_id = b.id
       INNER JOIN office_project_memberships m ON m.project_id = pb.project_id
       INNER JOIN office_operator_accounts a ON a.id = m.operator_id AND a.active = 1
      WHERE m.operator_id = ?
        AND m.permission IN ('read','manage')
      GROUP BY b.id, b.building_name, b.street_address, b.postal_code, b.city
      ORDER BY b.building_name, b.id LIMIT 200"
  );
  $statement->execute([$operator->operatorId]);
  $buildings = $statement->fetchAll(PDO::FETCH_ASSOC);
  if ($registerReady) {
    $q=$db->prepare('SELECT b.id,b.building_name,b.street_address,b.postal_code,b.city,0 AS project_count,NULL AS active_zone_count FROM office_buildings b JOIN office_building_register_grants g ON g.building_id=b.id JOIN office_operator_accounts a ON a.id=g.operator_id AND a.active=1 WHERE g.operator_id=? AND b.active=1 ORDER BY b.building_name,b.id LIMIT 200');
    $q->execute([$operator->operatorId]);
    $known=array_column($buildings,'id');
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) if (!in_array($row['id'],$known,false)) $buildings[]=$row;
  }
  // Map previews are optional: read coordinates only for already authorized buildings.
  if ($buildings !== []) {
    try {
      $ids = array_map(static fn(array $building): int => (int)$building['id'], $buildings);
      $placeholders = implode(',', array_fill(0, count($ids), '?'));
      $locations = $db->prepare("SELECT id, latitude, longitude FROM office_buildings WHERE id IN ($placeholders)");
      $locations->execute($ids);
      $byId = [];
      foreach ($locations->fetchAll(PDO::FETCH_ASSOC) as $location) $byId[(int)$location['id']] = $location;
      foreach ($buildings as &$building) {
        $location = $byId[(int)$building['id']] ?? [];
        $building['latitude'] = $location['latitude'] ?? null;
        $building['longitude'] = $location['longitude'] ?? null;
      }
      unset($building);
    } catch (PDOException $locationException) {
      // Older schemas remain usable, with location-unavailable cards.
      error_log('Office buildings: preview coordinates unavailable: ' . $locationException->getCode());
    }
  }
  // Zone counts are optional: missing or unready zone schema must not hide buildings.
  if ($buildings !== []) {
    try {
      $zoneIds = array_map(static fn(array $building): int => (int)$building['id'], $buildings);
      $placeholders = implode(',', array_fill(0, count($zoneIds), '?'));
      $zoneStatement = $db->prepare(
        "SELECT building_id, COUNT(*) AS zone_count FROM office_building_zones
         WHERE active = 1 AND building_id IN ($placeholders) GROUP BY building_id"
      );
      $zoneStatement->execute($zoneIds);
      $counts = $zoneStatement->fetchAll(PDO::FETCH_KEY_PAIR);
      foreach ($buildings as &$building) {
        $building['active_zone_count'] = (int)($counts[$building['id']] ?? 0);
      }
      unset($building);
    } catch (PDOException $zoneException) {
      // The building listing remains available even before zone schema rollout.
      error_log('Office buildings: zone counts unavailable: ' . $zoneException->getCode());
    }
  }
} catch (Throwable $exception) {
  http_response_code(503);
  exit('Gebouwenoverzicht tijdelijk niet beschikbaar.');
}
$buildingId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$detail = isset($_GET['id']);
$selectedBuilding = null;
if ($detail) {
  if (!is_int($buildingId)) { http_response_code(404); exit('Gebouw niet gevonden.'); }
  foreach ($buildings as $candidate) {
    if ((int)$candidate['id'] === $buildingId) { $selectedBuilding = $candidate; break; }
  }
  if ($selectedBuilding === null && !isset($_GET['deal_id'])) { http_response_code(404); exit('Gebouw niet gevonden of niet toegankelijk.'); }
}
// Validate opname selection before writing any HTML, so invalid IDs return a real 404.
$requestedCl204OpnameId = null;
if ($detail && isset($_GET['opname_id'])) {
  $requestedCl204OpnameId = filter_input(INPUT_GET, 'opname_id', FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
  if (!is_int($requestedCl204OpnameId) || getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED') !== 'enabled') {
    http_response_code(404);
    exit('Opname niet gevonden.');
  }
  try {
    require_once dirname(__DIR__) . '/src/Process/OfficeProcessFormRepository.php';
    $requestedCl204Opname = (new \Brebo\Office\Process\OfficeProcessFormRepository($db))->loadBuildingOpname((int)$buildingId, $requestedCl204OpnameId);
    if ($requestedCl204Opname === null) { http_response_code(404); exit('Opname niet gevonden.'); }
  } catch (PDOException $e) {
    http_response_code(503);
    exit('Opnames tijdelijk niet beschikbaar.');
  }
}

if ($detail && isset($_GET['deal_id'])) {
  if(isset($_GET['opname_id'])){http_response_code(404);exit('Opname niet gevonden.');}
  // Deal-scoped access is deliberately restricted to the element register.
  if (isset($_GET['deal_id']) && getenv('OFFICE_BASE_PATH')==='/office-test' && getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled') {
    try {
    $dealId=filter_input(INPUT_GET,'deal_id',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(is_int($dealId)){
      require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementAccess.php';
      if((new \Brebo\Office\Project\OfficeBuildingElementAccess($db))->canManageBeforeProject((int)$operator->operatorId,$buildingId,$dealId)){
        $q=$db->prepare('SELECT id,building_name FROM office_buildings WHERE id=?');
        $q->execute([$buildingId]);
        $dealBuilding=$q->fetch(PDO::FETCH_ASSOC);
        if($dealBuilding){
          require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementRepository.php';
          $secret=getenv('OFFICE_CL204_CSRF_SECRET');
          $session=(string)$operator->sessionId;
          if(!is_string($secret)||strlen($secret)<32||strlen($session)!==64){http_response_code(503);exit('Beveiligde opslag niet beschikbaar.');}
          $token=hash_hmac('sha256','deal-elements:'.$dealId.':'.$buildingId,$session.$secret);
          $url='/office-test/gebouwen?id='.$buildingId.'&deal_id='.$dealId;
          $repo=new \Brebo\Office\Project\OfficeBuildingElementRepository($db);
          if($_SERVER['REQUEST_METHOD']==='POST'){
            if(($_POST['action']??'')!=='create_building_element'){http_response_code(400);exit;}
            if(!is_string($_POST['csrf_token']??null)||!hash_equals($token,$_POST['csrf_token'])){http_response_code(403);exit;}
            try{
              $housingType=null;
              if(($_POST['housing_type_id']??'')!==''){
                $housingType=filter_var($_POST['housing_type_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if(!is_int($housingType))throw new InvalidArgumentException('Ongeldig woningtype');
              }
              $repo->create($buildingId,$housingType,(string)($_POST['classification']??''),(string)($_POST['code']??''),(string)($_POST['description']??''),(string)($_POST['unit']??''),str_replace(',','.',(string)($_POST['quantity']??'')),'manual');
              header('Location: '.$url,true,303);exit;
            }catch(InvalidArgumentException){http_response_code(422);exit('Ongeldige bouwdeelgegevens.');}
          }
          $esc=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
          header('Content-Type: text/html; charset=utf-8');
          echo '<!doctype html><html lang="nl"><meta charset="utf-8"><title>Bouwdelen</title><main><h1>'.$esc($dealBuilding['building_name']).' — Bouwdelen</h1><p>Deal #'.$dealId.'</p><ul>';
          foreach($repo->forBuilding($buildingId) as $element)echo '<li>'.$esc($element['classification_code'].' '.$element['description'].' — '.$element['quantity'].' '.$element['unit']).'</li>';
          $housingOptions='<option value="">Gebouwtotaal</option>';
          $q=$db->prepare('SELECT id,code,name FROM office_housing_types WHERE building_id=? ORDER BY name,id');
          $q->execute([$buildingId]);
          foreach($q->fetchAll(PDO::FETCH_ASSOC) as $housing)$housingOptions.='<option value="'.(int)$housing['id'].'">'.$esc($housing['code'].' · '.$housing['name']).'</option>';
          echo '</ul><form method="post" action="'.$esc($url).'"><input type="hidden" name="csrf_token" value="'.$esc($token).'"><input type="hidden" name="action" value="create_building_element"><p><label>Groep <input name="classification" pattern="[0-9]{2}" required></label></p><p><label>Code <input name="code" required></label></p><p><label>Omschrijving <input name="description" required></label></p><p><label>Eenheid <input name="unit" required></label></p><p><label>Scope <select name="housing_type_id">'.$housingOptions.'</select></label></p><p><label>Hoeveelheid voor gekozen scope <input name="quantity" type="number" min="0" step="0.0001" required></label></p><button>Opslaan</button></form></main></html>';exit;
        }
      }
    }
    http_response_code(403);exit('Geen toegang tot bouwdelen voor deze deal.');
    } catch (Throwable $e) { http_response_code(503);exit('Bouwdelen tijdelijk niet beschikbaar.'); }
  }

  http_response_code(403);exit('Geen toegang tot bouwdelen voor deze deal.');
}
// Read access to a building does not imply permission to change its opnames.
$cl204CanManage = false;
if ($detail && is_int($buildingId)) {
  $cl204Access = $db->prepare(
    "SELECT 1 FROM office_project_buildings pb
      JOIN office_project_memberships m ON m.project_id=pb.project_id
      WHERE pb.building_id=? AND m.operator_id=? AND m.permission='manage' LIMIT 1"
  );
  $cl204Access->execute([$buildingId, $operator->operatorId]);
  $cl204CanManage = (bool)$cl204Access->fetchColumn();
}
// CL-204 writes require explicit test-only activation and a session-bound HMAC CSRF token.
$cl204WriteEnabled = getenv('OFFICE_BASE_PATH') === '/office-test'
  && getenv('OFFICE_TEST_CL204_OPNAMES_WRITE_ENABLED') === 'enabled'
  && getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED') === 'enabled';
$cl204Secret = getenv('OFFICE_CL204_CSRF_SECRET');
$cl204SessionHash = isset($operator) ? (string)$operator->sessionId : '';
$cl204CsrfReady = $cl204CanManage && $cl204WriteEnabled && is_string($cl204Secret) && strlen($cl204Secret) >= 32
  && strlen($cl204SessionHash) === 64;
$cl204Csrf = $cl204CsrfReady
  ? hash_hmac('sha256', 'CL-204:building:' . (int)$buildingId, $cl204SessionHash . $cl204Secret)
  : '';
$elementsEnabled=getenv('OFFICE_BASE_PATH')==='/office-test'&&getenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED')==='enabled';
$elementCsrf=$elementsEnabled&&$cl204CanManage&&is_string($cl204Secret)&&strlen($cl204Secret)>=32&&strlen($cl204SessionHash)===64
  ?hash_hmac('sha256','building-elements:'.(int)$buildingId,$cl204SessionHash.$cl204Secret):'';
if (($_SERVER['REQUEST_METHOD'] ?? '')==='POST'&&($_POST['action']??'')==='create_building_element') {
  if(!$detail||$elementCsrf===''||!is_string($_POST['csrf_token']??null)||!hash_equals($elementCsrf,$_POST['csrf_token'])){http_response_code(403);exit('Bouwdeel opslaan niet toegestaan.');}
  try{
    require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementRepository.php';
    $housingType=null;
    if(($_POST['housing_type_id']??'')!==''){
      $housingType=filter_var($_POST['housing_type_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
      if(!is_int($housingType))throw new InvalidArgumentException('Ongeldig woningtype');
    }
    (new \Brebo\Office\Project\OfficeBuildingElementRepository($db))->create((int)$buildingId,$housingType,(string)($_POST['classification']??''),(string)($_POST['code']??''),(string)($_POST['description']??''),(string)($_POST['unit']??''),str_replace(',','.',(string)($_POST['quantity']??'')),'manual');
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=building-elements',true,303);exit;
  }catch(InvalidArgumentException $e){http_response_code(422);exit('Ongeldige bouwdeelgegevens.');}
  catch(Throwable $e){http_response_code(503);exit('Bouwdeel niet opgeslagen.');}
}
// Spatial concepts use the existing building dossier and project grants only.
$modelService=null;$modelCanRead=false;$modelCanManage=false;$modelReady=false;$modelToken='';
if ($detail && $selectedBuilding!==null && $elementsEnabled) {
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingModel.php';
  try {
    $modelService=new \Brebo\Office\Buildings\OfficeBuildingModel($db);
    $modelCanRead=$modelService->canAccess((int)$operator->operatorId,(int)$buildingId);
    $modelCanManage=$modelCanRead&&$cl204CanManage&&$elementCsrf!=='';
    if ($modelCanRead && (($_GET['tab']??null)==='gebouwmodel'||($_POST['action']??null)==='save_building_model')) {
      $modelReady=\Brebo\Office\Buildings\OfficeBuildingModel::schemaReady($db);
      if ($modelCanManage&&$modelReady) $modelToken=hash_hmac('sha256','building-model:'.$buildingId,$cl204SessionHash.$cl204Secret);
    }
  } catch (Throwable $e) {$modelCanRead=false;$modelCanManage=false;$modelReady=false;$modelToken='';}
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['action']??null)==='save_building_model') {
  if (!$modelCanManage||!$modelReady||$modelToken===''||!is_string($_POST['csrf_token']??null)||!hash_equals($modelToken,$_POST['csrf_token'])) {http_response_code(403);exit('Gebouwmodel opslaan niet toegestaan.');}
  $revision=filter_var($_POST['revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
  if (!is_int($revision)||!is_string($_POST['model_json']??null)) {http_response_code(422);exit('Ongeldig conceptmodel.');}
  try {
    $modelService->save((int)$operator->operatorId,(int)$buildingId,$revision,$_POST['model_json']);
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=gebouwmodel',true,303);exit;
  } catch (DomainException|JsonException $e) {http_response_code(409);exit('Concept niet opgeslagen. Controleer de invoer, bronrevisies en of het model elders gewijzigd is.');}
  catch (Throwable $e) {http_response_code(503);exit('Gebouwmodel tijdelijk niet beschikbaar.');}
}
 $editToken='';
 if ($detail && $selectedBuilding!==null && $registerReady && $canCreate) {
   $q=$db->prepare('SELECT 1 FROM office_building_register_grants WHERE building_id=? AND operator_id=?');
   $q->execute([$buildingId,$operator->operatorId]);
   if ($q->fetchColumn()) $editToken=hash_hmac('sha256','building-register-update:'.$buildingId,$registerToken);
 }
 if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['building_action']??null)==='update') {
   if ($editToken==='' || !is_string($_POST['csrf_token']??null) || !hash_equals($editToken,$_POST['csrf_token']) || !is_array($_POST['building']??null) || !is_string($_POST['revision']??null)) {http_response_code(403);exit;}
   require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingUpdateService.php';
   try {
     (new \Brebo\Office\Buildings\OfficeBuildingUpdateService($db))->update((int)$buildingId,(int)$operator->operatorId,$_POST['building'],$_POST['revision']);
     header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=gebouwgegevens',true,303);exit;
   } catch (Throwable $e) {http_response_code(409);exit('Wijziging niet opgeslagen. Controleer het adres en ververs de pagina.');}
 }
$dwellingEnabled=$detail && $editToken!=='' && getenv('OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED')==='enabled';
$dwellingToken=$dwellingEnabled?hash_hmac('sha256','dwelling-create:'.$buildingId,$editToken):'';
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array($_POST['building_action']??null,['create_dwelling','update_dwelling','import_dwellings'],true)) {
  if ($dwellingToken==='' || !is_string($_POST['csrf_token']??null) || !hash_equals($dwellingToken,$_POST['csrf_token'])) {http_response_code(403);exit;}
  try {
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRepository.php';
    $dwellingRepo=new \Brebo\Office\Buildings\OfficeBuildingDwellingRepository($db);
    if ($_POST['building_action']==='import_dwellings') {
      $file=$_FILES['dwelling_csv']??null;
      if (!is_array($file)||($file['error']??null)!==UPLOAD_ERR_OK||!is_string($file['tmp_name']??null)||!is_uploaded_file($file['tmp_name'])||filesize($file['tmp_name'])>250000) throw new InvalidArgumentException('Ongeldig CSV-bestand.');
      $csv=file_get_contents($file['tmp_name'],false,null,0,250001);
      if ($csv===false) throw new InvalidArgumentException('CSV niet leesbaar.');
      $dwellingRepo->importCsv((int)$operator->operatorId,(int)$buildingId,$csv);
    } elseif ($_POST['building_action']==='update_dwelling') {
      $dwellingId=filter_var($_POST['dwelling_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
      if (!is_int($dwellingId)||!is_string($_POST['revision']??null)) throw new InvalidArgumentException('Ongeldige woning.');
      $dwellingRepo->update((int)$operator->operatorId,(int)$buildingId,$dwellingId,$_POST,$_POST['revision']);
    } else $dwellingRepo->create((int)$operator->operatorId,(int)$buildingId,$_POST);
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=woningen',true,303);exit;
  } catch (Throwable $e) {http_response_code(409);exit('Woning niet opgeslagen. Controleer invoer, woningcode en rechten.');}
}
$roomEnabled=$dwellingEnabled && getenv('OFFICE_TEST_BUILDING_DWELLING_ROOMS_SCHEMA_VERIFIED')==='enabled';
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['building_action']??null)==='save_dwelling_room') {
  if (!$roomEnabled || $dwellingToken==='' || !is_string($_POST['csrf_token']??null) || !hash_equals($dwellingToken,$_POST['csrf_token'])) {http_response_code(403);exit;}
  try {
    $did=filter_var($_POST['dwelling_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $rid=isset($_POST['room_id'])?filter_var($_POST['room_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]):null;
    if (!is_int($did)||$rid===false||($rid!==null&&!is_string($_POST['revision']??null))) throw new InvalidArgumentException('Ongeldige ruimte.');
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRoomRepository.php';
    (new \Brebo\Office\Buildings\OfficeBuildingDwellingRoomRepository($db))->save((int)$operator->operatorId,(int)$buildingId,$did,$_POST,$rid,$_POST['revision']??null);
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=woningen#woning-'.$did,true,303);exit;
  } catch (Throwable $e) {http_response_code(409);exit('Ruimte niet opgeslagen. Controleer invoer en rechten.');}
}
$bagRow=null;
$bagToken='';
if ($detail && $selectedBuilding!==null && $registerReady && getenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED')==='enabled') {
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingPdokLocationRepository.php';
  $q=$db->prepare('SELECT building_name,street_address,address_line,postal_code,city,latitude,longitude,bag_id,bag_verified_at FROM office_buildings WHERE id=? AND active=1');
  $q->execute([$buildingId]);$bagRow=$q->fetch(PDO::FETCH_ASSOC)?:null;
  if ($canCreate && $bagRow!==null && getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')==='enabled') {
    $q=$db->prepare("SELECT 1 FROM office_buildings b WHERE b.id=? AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission='manage'))");
    $q->execute([$buildingId,$operator->operatorId,$operator->operatorId]);
    if ($q->fetchColumn()) $bagToken=hash_hmac('sha256','building-bag:'.$buildingId,$registerToken);
  }
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['building_action']??null)==='link_flemish_address') {
  if ($bagToken==='' || !is_string($_POST['csrf_token']??null) || !hash_equals($bagToken,$_POST['csrf_token'])
      || !hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??''))
      || !is_string($_POST['flemish_query']??null) || !is_string($_POST['flemish_selection']??null)
      || !is_string($_POST['revision']??null)) {http_response_code(403);exit;}
  try {
    (new \Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository($db))->linkFlemishVerified(
      (int)$operator->operatorId,(int)$buildingId,$_POST['flemish_query'],$_POST['flemish_selection'],$_POST['revision']);
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=locatie',true,303);exit;
  } catch (Throwable $e) {
    error_log('Office building Flemish address save failed: '.get_class($e));
    http_response_code(409);exit('Adreslocatie niet opgeslagen. Ververs de pagina en controleer adres, bestaande koppeling en rechten.');
  }
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['building_action']??null)==='link_bag') {
  if ($bagToken==='' || !is_string($_POST['csrf_token']??null) || !hash_equals($bagToken,$_POST['csrf_token']) || !is_string($_POST['bag_id']??null) || !is_string($_POST['revision']??null)) {http_response_code(403);exit;}
  try {
    (new \Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository($db))->linkVerified((int)$operator->operatorId,(int)$buildingId,$_POST['bag_id'],$_POST['revision']);
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=locatie',true,303);exit;
  } catch (Throwable $e) {http_response_code(409);exit('BAG-koppeling niet opgeslagen. Controleer adres en rechten.');}
}
// Header map and zones use the existing building-owned zone repository.
$headerZones = null;
$headerZoneToken = '';
$headerLocation = null;
if ($detail && $selectedBuilding !== null) {
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingMapCards.php';
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingZoneRepository.php';
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingHeaderMap.php';
  $headerLocation = \Brebo\Office\Buildings\OfficeBuildingHeaderMap::location(
    $selectedBuilding['latitude'] ?? null, $selectedBuilding['longitude'] ?? null,
    \Brebo\Office\Buildings\OfficeBuildingMapCards::sourceForPostalCode($selectedBuilding['postal_code']??null));
  $zoneRepo = new \Brebo\Office\Buildings\OfficeBuildingZoneRepository($db);
  try {
    $headerZones = $zoneRepo->forBuilding((string)$buildingId,
      static fn(string $id): bool => $id === (string)$selectedBuilding['id']);
  } catch (Throwable $e) {
    error_log('Office building header zones unavailable: '.get_class($e));
  }
  // Match the existing Office-test zone creation gates, without enabling any flags.
  if ($headerLocation !== null && $headerZones !== null && $cl204CanManage
      && getenv('OFFICE_BASE_PATH') === '/office-test'
      && getenv('OFFICE_TEST_PROJECT_MAP_COORDINATES_VERIFIED') === 'enabled'
      && getenv('OFFICE_TEST_ZONE_WRITE_ENABLED') === 'enabled'
      && is_string($cl204Secret) && strlen($cl204Secret)>=32 && strlen($cl204SessionHash)===64) {
    $headerZoneToken = hash_hmac('sha256','building-zone-create:'.$buildingId,$cl204SessionHash.$cl204Secret);
  }
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && in_array($_POST['building_action']??null,['update_map_zone','remove_map_zone'],true)) {
  if ($headerZoneToken==='' || !is_string($_POST['csrf_token']??null)
      || !hash_equals($headerZoneToken,$_POST['csrf_token'])
      || !hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??''))) {
    http_response_code(403);exit('Zonebeheer niet toegestaan.');
  }
  try {
    $id=$_POST['zone_id']??null;
    $revision=filter_var($_POST['zone_revision']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,18}$/D',$id) || $revision===false) throw new InvalidArgumentException('invalid_zone_identity');
    $remove=$_POST['building_action']==='remove_map_zone';
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAudit.php';
    $db->beginTransaction();
    $authorize=static function(string $candidate) use ($db,$operator,$buildingId):bool {
      if ($candidate !== (string)$buildingId) return false;
      $q=$db->prepare("SELECT 1 FROM office_buildings b JOIN office_project_buildings pb ON pb.building_id=b.id
        JOIN office_project_memberships m ON m.project_id=pb.project_id
        JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
        WHERE b.id=? AND b.active=1 AND m.operator_id=? AND m.permission='manage' LIMIT 1 FOR UPDATE");
      $q->execute([$buildingId,$operator->operatorId]);
      return $q->fetchColumn()!==false;
    };
    if (!$authorize((string)$buildingId)) throw new InvalidArgumentException('unauthorized_building_zone');
    $snapshot=static function() use ($db,$id,$buildingId):array {
      $q=$db->prepare('SELECT id,building_id,zone_name,latitude,longitude,radius_metres,active,revision FROM office_building_zones WHERE id=? AND building_id=? FOR UPDATE');
      $q->execute([$id,$buildingId]);$row=$q->fetch(PDO::FETCH_ASSOC);
      if (!is_array($row)) throw new InvalidArgumentException('zone_not_found');
      return ['zone'=>$row];
    };
    $before=$snapshot();
    $ok=$remove?$zoneRepo->deactivate($id,(string)$buildingId,$revision,$authorize)
      :$zoneRepo->update($id,(string)$buildingId,$revision,$_POST,$authorize);
    if (!$ok) throw new RuntimeException('zone_revision_conflict');
    (new \Brebo\Office\Buildings\OfficeBuildingAudit($db))->record((int)$buildingId,(int)$operator->operatorId,'updated','register',null,$before,$snapshot());
    $db->commit();
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=gebouwkaart#gebouwkaart',true,303);exit;
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('Office building zone mutation failed: '.get_class($e));
    http_response_code(409);exit('Zone niet gewijzigd. Ververs de pagina en controleer invoer, rechten en beschikbaarheid van historie.');
  }
}
if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_POST['building_action']??null)==='create_map_zone') {
  if ($headerZoneToken==='' || !is_string($_POST['csrf_token']??null)
      || !hash_equals($headerZoneToken,$_POST['csrf_token'])
      || !hash_equals('https://'.$host,(string)($_SERVER['HTTP_ORIGIN']??''))) {
    http_response_code(403);exit('Zone aanmaken niet toegestaan.');
  }
  try {
    $zoneRepo->create([
      'building_id'=>(string)$buildingId, 'zone_name'=>$_POST['zone_name']??null,
      'latitude'=>$_POST['latitude']??null, 'longitude'=>$_POST['longitude']??null,
      'radius_metres'=>$_POST['radius_metres']??null,
    ], static function(string $candidate) use ($db,$operator,$buildingId): bool {
      if ($candidate !== (string)$buildingId) return false;
      $q=$db->prepare("SELECT 1 FROM office_buildings b JOIN office_project_buildings pb ON pb.building_id=b.id
        JOIN office_project_memberships m ON m.project_id=pb.project_id
        JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
        WHERE b.id=? AND b.active=1 AND m.operator_id=? AND m.permission='manage' LIMIT 1");
      $q->execute([$buildingId,$operator->operatorId]);
      return $q->fetchColumn()!==false;
    });
    header('Location: /office-test/gebouwen?id='.(int)$buildingId.'&tab=gebouwkaart#gebouwkaart',true,303);exit;
  } catch (InvalidArgumentException $e) {
    http_response_code(422);exit('Zone niet opgeslagen. Controleer invoer en beheerrechten.');
  } catch (Throwable $e) {
    error_log('Office building zone create failed: '.get_class($e));
    http_response_code(503);exit('Zoneopslag tijdelijk niet beschikbaar.');
  }
}


// Private photo read for an authorized CL-204 opname.
// Authorized BREBO kozijnopname PDF export.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['building_action'] ?? '') === 'cl204_pdf_register') {
    if (!$cl204CsrfReady
        || !is_string($_POST['csrf_token'] ?? null)
        || !hash_equals($cl204Csrf, $_POST['csrf_token'])
        || ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'https://'.$host
        || !$detail
        || !$cl204CanManage
        || getenv('OFFICE_BASE_PATH') !== '/office-test'
        || getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED')
            !== 'enabled') {
        http_response_code(403);
        exit;
    }

    try {
        $opnameId = filter_var(
            $_POST['form_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $expectedRevision = filter_var(
            $_POST['revision'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        if (!is_int($opnameId) || !is_int($expectedRevision)) {
            throw new DomainException('PDF unavailable');
        }

        $src = dirname(__DIR__) . '/src/';

        foreach ([
            'Documents/OfficePrivateFileStorage.php',
            'Documents/OfficeDocumentAccessGate.php',
            'Process/OfficeCl204KozijnPhotoRead.php',
            'Process/OfficeCl204KozijnPdfService.php',
            'Process/OfficeCl204KozijnPdfRegistration.php',
            'Documents/OfficeDocumentRegistry.php'
        ] as $file) {
            require_once $src . $file;
        }

        $actor = (string)$operator->operatorId;

        $gate = new \Brebo\Office\Documents\OfficeDocumentAccessGate(
            static function(
                string $who,
                string $type,
                string $context,
                string $action
            ) use ($db, $actor, $buildingId): bool {

                if ($who !== $actor || !in_array($action, ['read','upload','link'], true)) {
                    return false;
                }

                if ($type === 'building') {
                    if ($context !== (string)$buildingId) {
                        return false;
                    }

                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_buildings pb
                           JOIN office_project_memberships m
                             ON m.project_id=pb.project_id
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                           JOIN office_buildings b
                             ON b.id=pb.building_id AND b.active=1
                          WHERE pb.building_id=?
                            AND m.operator_id=?
                            AND m.permission='manage'
                          LIMIT 1"
                    );

                    $q->execute([$buildingId,$actor]);

                    return $q->fetchColumn() !== false;
                }

                if ($type === 'project') {
                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_memberships m
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                          WHERE m.project_id=?
                            AND m.operator_id=?
                            AND m.permission='manage'
                          LIMIT 1"
                    );

                    $q->execute([$context,$actor]);

                    return $q->fetchColumn() !== false;
                }

                return false;
            }
        );

        $root = (string)getenv(
            'OFFICE_DOCUMENT_STORAGE_ROOT'
        );

        if (realpath($root)
            !== '/srv/brebo/private/office-test-documents') {
            throw new RuntimeException(
                'Test document storage unavailable'
            );
        }

        $reader = new \Brebo\Office\Process\OfficeCl204KozijnPhotoRead(
            $db,
            new \Brebo\Office\Documents\OfficePrivateFileStorage(
                $root
            ),
            $gate
        );


        $service = new \Brebo\Office\Process\OfficeCl204KozijnPdfService(
            $db,
            $reader,
            $gate
        );


        $registration =
            new \Brebo\Office\Process\OfficeCl204KozijnPdfRegistration(
                $db,
                $service,
                new \Brebo\Office\Documents\OfficePrivateFileStorage(
                    $root
                ),
                new \Brebo\Office\Documents\OfficeDocumentRegistry(
                    $db
                ),
                $gate
            );

        $saved = $registration->register(
            $actor,
            (int)$buildingId,
            $opnameId,
            $expectedRevision
        );

        header(
            'Location: /office-test/gebouwen?'
            . http_build_query([
                'id'=>(int)$buildingId,
                'tab'=>'opnames',
                'opname_id'=>$opnameId,
                'kozijn_pdf_saved'=>1
            ]),
            true,
            303
        );

        exit;

    } catch (Throwable $e) {
        http_response_code(409);
        exit('PDF niet geregistreerd. Controleer de opname en revisie.');
    }
}

if (isset($_GET['cl204_pdf'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
        || !$detail
        || !$cl204CanManage
        || getenv('OFFICE_BASE_PATH') !== '/office-test'
        || getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED')
            !== 'enabled') {
        http_response_code(403);
        exit;
    }

    try {
        $opnameId = filter_var(
            $_GET['opname_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $expectedRevision = filter_var(
            $_GET['revision'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        if (!is_int($opnameId) || !is_int($expectedRevision)) {
            throw new DomainException('PDF unavailable');
        }

        $src = dirname(__DIR__) . '/src/';

        foreach ([
            'Documents/OfficePrivateFileStorage.php',
            'Documents/OfficeDocumentAccessGate.php',
            'Process/OfficeCl204KozijnPhotoRead.php',
            'Process/OfficeCl204KozijnPdfService.php'
        ] as $file) {
            require_once $src . $file;
        }

        $actor = (string)$operator->operatorId;

        $gate = new \Brebo\Office\Documents\OfficeDocumentAccessGate(
            static function(
                string $who,
                string $type,
                string $context,
                string $action
            ) use ($db, $actor, $buildingId): bool {

                if ($who !== $actor || $action !== 'read') {
                    return false;
                }

                if ($type === 'building') {
                    if ($context !== (string)$buildingId) {
                        return false;
                    }

                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_buildings pb
                           JOIN office_project_memberships m
                             ON m.project_id=pb.project_id
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                           JOIN office_buildings b
                             ON b.id=pb.building_id AND b.active=1
                          WHERE pb.building_id=?
                            AND m.operator_id=?
                            AND m.permission IN ('read','manage')
                          LIMIT 1"
                    );

                    $q->execute([$buildingId,$actor]);

                    return $q->fetchColumn() !== false;
                }

                if ($type === 'project') {
                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_memberships m
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                          WHERE m.project_id=?
                            AND m.operator_id=?
                            AND m.permission IN ('read','manage')
                          LIMIT 1"
                    );

                    $q->execute([$context,$actor]);

                    return $q->fetchColumn() !== false;
                }

                return false;
            }
        );

        $root = (string)getenv(
            'OFFICE_DOCUMENT_STORAGE_ROOT'
        );

        if (realpath($root)
            !== '/srv/brebo/private/office-test-documents') {
            throw new RuntimeException(
                'Test document storage unavailable'
            );
        }

        $reader = new \Brebo\Office\Process\OfficeCl204KozijnPhotoRead(
            $db,
            new \Brebo\Office\Documents\OfficePrivateFileStorage(
                $root
            ),
            $gate
        );


        $service = new \Brebo\Office\Process\OfficeCl204KozijnPdfService(
            $db,
            $reader,
            $gate
        );

        $export = $service->generate(
            $actor,
            (int)$buildingId,
            $opnameId,
            $expectedRevision
        );

        header('Content-Type: application/pdf');
        header('Content-Length: '.strlen($export['bytes']));
        header(
            'Content-Disposition: attachment; filename="'
            .$export['filename'].'"'
        );
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');

        echo $export['bytes'];
        exit;

    } catch (Throwable $e) {
        http_response_code(404);
        exit('PDF niet beschikbaar. Controleer de opname en revisie.');
    }
}

if (isset($_GET['cl204_photo'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET'
        || !$detail
        || !$cl204CanManage
        || getenv('OFFICE_BASE_PATH') !== '/office-test'
        || getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED')
            !== 'enabled') {
        http_response_code(403);
        exit;
    }

    try {
        $opnameId = filter_var(
            $_GET['opname_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $documentId = filter_var(
            $_GET['cl204_photo'],
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        if (!is_int($opnameId) || !is_int($documentId)) {
            throw new DomainException('Photo unavailable');
        }

        $src = dirname(__DIR__) . '/src/';

        foreach ([
            'Documents/OfficePrivateFileStorage.php',
            'Documents/OfficeDocumentAccessGate.php',
            'Process/OfficeCl204KozijnPhotoRead.php'
        ] as $file) {
            require_once $src . $file;
        }

        $actor = (string)$operator->operatorId;

        $gate = new \Brebo\Office\Documents\OfficeDocumentAccessGate(
            static function(
                string $who,
                string $type,
                string $context,
                string $action
            ) use ($db, $actor, $buildingId): bool {

                if ($who !== $actor || $action !== 'read') {
                    return false;
                }

                if ($type === 'building') {
                    if ($context !== (string)$buildingId) {
                        return false;
                    }

                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_buildings pb
                           JOIN office_project_memberships m
                             ON m.project_id=pb.project_id
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                           JOIN office_buildings b
                             ON b.id=pb.building_id AND b.active=1
                          WHERE pb.building_id=?
                            AND m.operator_id=?
                            AND m.permission IN ('read','manage')
                          LIMIT 1"
                    );

                    $q->execute([$buildingId,$actor]);

                    return $q->fetchColumn() !== false;
                }

                if ($type === 'project') {
                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_memberships m
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                          WHERE m.project_id=?
                            AND m.operator_id=?
                            AND m.permission IN ('read','manage')
                          LIMIT 1"
                    );

                    $q->execute([$context,$actor]);

                    return $q->fetchColumn() !== false;
                }

                return false;
            }
        );

        $root = (string)getenv(
            'OFFICE_DOCUMENT_STORAGE_ROOT'
        );

        if (realpath($root)
            !== '/srv/brebo/private/office-test-documents') {
            throw new RuntimeException(
                'Test document storage unavailable'
            );
        }

        $reader = new \Brebo\Office\Process\OfficeCl204KozijnPhotoRead(
            $db,
            new \Brebo\Office\Documents\OfficePrivateFileStorage(
                $root
            ),
            $gate
        );

        $photo = $reader->resolve(
            $actor,
            (int)$buildingId,
            $opnameId,
            $documentId
        );

        header('Content-Type: '.$photo['mime_type']);
        header('Content-Length: '.$photo['size']);
        header('Content-Disposition: inline');
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Cross-Origin-Resource-Policy: same-origin');

        readfile($photo['path']);
        exit;

    } catch (Throwable $e) {
        http_response_code(404);
        exit('Foto niet beschikbaar.');
    }
}

// CL-204 photo evidence: existing authenticated building route.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && ($_POST['building_action'] ?? '') === 'cl204_photo_upload') {

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if (!$detail || !$cl204CsrfReady
        || !is_string($_POST['csrf_token'] ?? null)
        || !hash_equals($cl204Csrf, $_POST['csrf_token'])
        || !hash_equals(
            'https://' . $host,
            (string)($_SERVER['HTTP_ORIGIN'] ?? '')
        )) {
        http_response_code(403);
        echo json_encode(['ok'=>false]);
        exit;
    }

    try {
        $formId = filter_var(
            $_POST['form_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $revision = filter_var(
            $_POST['revision'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>['min_range'=>1]]
        );

        $position = $_POST['position'] ?? null;
        $category = $_POST['category'] ?? null;

        if (!is_int($formId)
            || !is_int($revision)
            || !is_string($position)
            || !is_string($category)
            || !is_array($_FILES['photo'] ?? null)) {
            throw new InvalidArgumentException(
                'Ongeldige foto-invoer'
            );
        }

        $src = dirname(__DIR__) . '/src/';

        foreach ([
            'Documents/OfficePrivateFileStorage.php',
            'Documents/OfficeDocumentRegistry.php',
            'Documents/OfficeDocumentAccessGate.php',
            'Process/OfficeCl204KozijnPhotoEvidence.php',
            'Process/OfficeCl204KozijnPhotoStorage.php'
        ] as $file) {
            require_once $src . $file;
        }

        $actor = (string)$operator->operatorId;

        $gate = new \Brebo\Office\Documents\OfficeDocumentAccessGate(
            static function(
                string $who,
                string $type,
                string $context,
                string $action
            ) use ($db, $actor, $buildingId): bool {

                if ($who !== $actor
                    || !in_array($action, ['upload','link'], true)) {
                    return false;
                }

                if ($type === 'building') {
                    if ($context !== (string)$buildingId) {
                        return false;
                    }

                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_buildings pb
                           JOIN office_project_memberships m
                             ON m.project_id=pb.project_id
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                           JOIN office_buildings b
                             ON b.id=pb.building_id AND b.active=1
                          WHERE pb.building_id=?
                            AND m.operator_id=?
                            AND m.permission='manage'
                          LIMIT 1"
                    );

                    $q->execute([$buildingId, $actor]);

                    return $q->fetchColumn() !== false;
                }

                if ($type === 'project') {
                    $q = $db->prepare(
                        "SELECT 1
                           FROM office_project_buildings pb
                           JOIN office_project_memberships m
                             ON m.project_id=pb.project_id
                           JOIN office_operator_accounts a
                             ON a.id=m.operator_id AND a.active=1
                          WHERE pb.building_id=?
                            AND pb.project_id=?
                            AND m.operator_id=?
                            AND m.permission='manage'
                          LIMIT 1"
                    );

                    $q->execute([
                        $buildingId, $context, $actor
                    ]);

                    return $q->fetchColumn() !== false;
                }

                return false;
            }
        );

        $storageRoot = (string)getenv(
            'OFFICE_DOCUMENT_STORAGE_ROOT'
        );

        if (realpath($storageRoot)
            !== '/srv/brebo/private/office-test-documents') {
            throw new RuntimeException(
                'Test document storage unavailable'
            );
        }

        $service = new \Brebo\Office\Process\OfficeCl204KozijnPhotoStorage(
            $db,
            new \Brebo\Office\Documents\OfficePrivateFileStorage(
                $storageRoot
            ),
            new \Brebo\Office\Documents\OfficeDocumentRegistry(
                $db
            ),
            $gate
        );

        $documentId = $service->storeForRevision(
            $actor,
            (int)$buildingId,
            $formId,
            $revision,
            $position,
            $category,
            $_FILES['photo']
        );

        echo json_encode([
            'ok'=>true,
            'document_id'=>$documentId,
            'revision'=>$revision + 1
        ]);

    } catch (InvalidArgumentException | DomainException $e) {
        http_response_code(422);
        echo json_encode([
            'ok'=>false,
            'message'=>'Controleer foto, positie en revisie.'
        ]);

    } catch (Throwable $e) {
        error_log(
            'CL204 photo upload failed: ' . get_class($e)
        );

        http_response_code(409);
        echo json_encode([
            'ok'=>false,
            'message'=>'Foto niet opgeslagen. Ververs de opname.'
        ]);
    }

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && !in_array($_POST['building_action']??null,['create','search_pdok'],true)) {
  if (!$detail || !$cl204CsrfReady || !is_string($_POST['csrf_token'] ?? null)
    || !hash_equals($cl204Csrf, $_POST['csrf_token'])) {
    http_response_code(403);
    exit('Opname opslaan niet toegestaan.');
  }
  try {
    require_once dirname(__DIR__) . '/src/Process/OfficeCl204BuildingDraftService.php';
    $formId = filter_var($_POST['form_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $revision = filter_var($_POST['revision'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (isset($_POST['form_id']) && !is_int($formId)) throw new InvalidArgumentException('Ongeldig opname-ID');
    if (isset($_POST['form_id']) && !is_int($revision)) throw new InvalidArgumentException('Ongeldige revisie');
    if (!isset($_POST['form_id']) && isset($_POST['revision'])) throw new InvalidArgumentException('Onverwachte revisie');
    $reason = $_POST['reason'] ?? '';
    if (!is_string($reason)) throw new InvalidArgumentException('Ongeldige reden');
    $saved = (new \Brebo\Office\Process\OfficeCl204BuildingDraftService($db))->save(
      (int)$buildingId, (int)$operator->operatorId, $_POST, $reason,
      is_int($formId) ? $formId : null, is_int($revision) ? $revision : null
    );
    header('Location: /office-test/gebouwen?id=' . (int)$buildingId . '&tab=opnames&opname_id=' . (int)$saved['id'], true, 303);
    exit;
  } catch (InvalidArgumentException | RuntimeException $saveError) {
    http_response_code(422);
    exit('Opname niet opgeslagen: ' . htmlspecialchars($saveError->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
  } catch (Throwable $saveError) {
    error_log('CL-204 save failure: ' . $saveError->getCode());
    http_response_code(503);
    exit('Opname tijdelijk niet beschikbaar.');
  }
}
// PDOK persistence readiness is advisory only; never block the building page.
$pdokStorageReady = false;
$pdokStorageMissing = [];
if ($detail) {
  try {
    require_once dirname(__DIR__) . '/src/Buildings/OfficeBuildingPdokLocationRepository.php';
    $pdokStorageFields = (new \Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository($db))->readiness();
    $pdokStorageMissing = array_keys(array_filter($pdokStorageFields, static fn(bool $ready): bool => !$ready));
    $pdokStorageReady = $pdokStorageMissing === [];
  } catch (Throwable $pdokReadinessError) {
    error_log('Office buildings: PDOK storage readiness unavailable');
    $pdokStorageMissing = ['schema-inspectie'];
  }
}
// Read-only address search is isolated from building persistence and authorization.
// A Belgian address must never be shown as an unrelated Dutch BAG location.
require_once dirname(__DIR__) . '/src/Buildings/OfficeBuildingAddressSearch.php';
$pdokResults = [];
$pdokNotice = '';
$pdokQuery = '';
$addressRequestedCountry = is_string($_GET['address_country'] ?? null) && in_array($_GET['address_country'], ['nl', 'be'], true)
  ? $_GET['address_country'] : '';
$addressSource = $detail && $selectedBuilding!==null ? \Brebo\Office\Buildings\OfficeBuildingMapCards::sourceForPostalCode($selectedBuilding['postal_code']??null) : 'nl';
if ($detail && isset($_GET['pdok_q']) && is_string($_GET['pdok_q'])) {
  $pdokQuery = trim($_GET['pdok_q']);
  $addressSource = \Brebo\Office\Buildings\OfficeBuildingAddressSearch::source($pdokQuery, $addressRequestedCountry);
  if (strlen($pdokQuery) < 3 || strlen($pdokQuery) > 160) {
    $pdokNotice = 'Vul een adres in van 3 tot 160 tekens.';
  } elseif ($addressSource === 'be') {
    try {
      $pdokResults = \Brebo\Office\Buildings\OfficeBuildingAddressSearch::flemishResults($pdokQuery);
      if ($pdokResults === []) $pdokNotice = 'Geen officieel Belgisch huisnummeradres gevonden dat bij de zoekopdracht past.';
    } catch (Throwable $addressError) {
      error_log('Office buildings: Flemish address lookup unavailable');
      $pdokNotice = 'Het Vlaamse Adressenregister is tijdelijk niet bereikbaar. De gebouwgegevens blijven beschikbaar.';
    }
  } else {
    try {
      $url = 'https://api.pdok.nl/bzk/locatieserver/search/v3_1/free?' . http_build_query([
        'q' => $pdokQuery, 'rows' => 10, 'fq' => 'bron:BAG',
        'fl' => 'id,weergavenaam,type,centroide_ll,postcode,woonplaatsnaam,nummeraanduiding_id',
      ]);
      $context = stream_context_create(['http' => [
        'timeout' => 5, 'header' => "Accept: application/json\r\nUser-Agent: BREBO-Office/1.0\r\n",
      ]]);
      $json = @file_get_contents($url, false, $context);
      if ($json === false || strlen($json) > 200000) {
        throw new RuntimeException('pdok_response_unavailable');
      }
      $payload = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
      foreach (($payload['response']['docs'] ?? []) as $doc) {
        if (!is_array($doc) || !preg_match('/^POINT\s*\(\s*(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s*\)$/i', (string)($doc['centroide_ll'] ?? ''), $m)) {
          continue;
        }
        $lon = (float)$m[1];
        $lat = (float)$m[2];
        if ($lat < 50 || $lat > 54 || $lon < 3 || $lon > 8) continue;
        $pdokResults[] = ['source'=>'nl', 'id' => (string)($doc['id'] ?? ''), 'bag_id'=>(($doc['type']??null)==='adres' && is_string($doc['nummeraanduiding_id']??null) && preg_match('/^[0-9]{16}$/D',$doc['nummeraanduiding_id']))?$doc['nummeraanduiding_id']:'', 'label' => (string)($doc['weergavenaam'] ?? ''), 'lat' => $lat, 'lon' => $lon];
      }
      if ($pdokResults === []) $pdokNotice = 'Geen bruikbare BAG-locatie gevonden.';
    } catch (Throwable $pdokError) {
      error_log('Office buildings PDOK lookup unavailable');
      $pdokNotice = 'PDOK is tijdelijk niet bereikbaar. De gebouwgegevens blijven beschikbaar.';
    }
  }
}
$h = static fn(mixed $value): string => htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Gebouwen · BREBO Office</title><link rel="stylesheet" href="/office-test/assets/office-buildings.css"><script src="/office-test/assets/office-building-header-map.js" defer></script><script src="/office-test/assets/office-building-model.js" defer></script></head><body class="office-buildings"><main' . ($detail ? ' class="office-building-dossier"' : '') . '><h1>' . ($detail ? $h($selectedBuilding['building_name']) : 'Gebouwen') . '</h1><p>' . ($detail ? '<a href="/office-test/gebouwen">← Terug naar gebouwen</a>' : 'Gebouwen waarvoor je toegangsrechten hebt.') . '</p>';
if ($detail) {
  // The building is already authorized above. Every linked project still needs its own ACL.
  $linkedProjects = null;
  try {
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingProjectCandidates.php';
    require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
    $projectAccess = new \Brebo\Office\Project\OfficeNativeProjectAccess($db);
    $candidates = (new \Brebo\Office\Buildings\OfficeBuildingProjectCandidates($db))->forBuilding(
      (string)$buildingId,
      static fn(string $id): bool => $selectedBuilding !== null && (string)$selectedBuilding['id'] === $id,
      static fn(string $id): bool => $projectAccess->canRead($operator->operatorId, (int)$id),
      100
    );
    $linkedProjects = [];
    if ($candidates !== []) {
      $projectIds = array_column($candidates, 'project_id');
      $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
      $projectQuery = $db->prepare("SELECT DISTINCT p.id,p.code,p.title,p.status FROM office_projects p
        INNER JOIN office_project_memberships m ON m.project_id=p.id
        INNER JOIN office_operator_accounts a ON a.id=m.operator_id AND a.active=1
        WHERE m.operator_id=? AND m.permission IN ('read','manage') AND p.id IN ($placeholders)
        ORDER BY p.code,p.title,p.id");
      $projectQuery->execute([$operator->operatorId, ...$projectIds]);
      $linkedProjects = $projectQuery->fetchAll(PDO::FETCH_ASSOC);
    }
  } catch (Throwable $projectError) {
    error_log('Office building linked projects unavailable: '.get_class($projectError));
    $linkedProjects = null;
  }
  $dossierSections = ['overzicht'=>'Overzicht','gebouwkaart'=>'Kaart en zones','gebouwgegevens'=>'Gebouwgegevens','projecten'=>'Projecten'];
  if ($dwellingEnabled) $dossierSections['woningen']='Woningen en ruimten';
  if ($elementsEnabled) $dossierSections['building-elements']='Bouwdelen';
  if ($modelCanRead) $dossierSections['gebouwmodel']='3D-gebouwmodel';
  if (getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED') === 'enabled') $dossierSections['opnames']='Opnames';
  $dossierSections['locatie']='Locatie / adres';
  if ($editToken!=='' && getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')==='enabled') $dossierSections['historie']='Historie';
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDossierTabs.php';
  $activeTab = \Brebo\Office\Buildings\OfficeBuildingDossierTabs::select($dossierSections,$_GET);
  $tabUrl = static fn(string $tab): string => '/office-test/gebouwen?id='.(int)$buildingId.'&tab='.$tab;
  echo '<nav class="office-dossier-nav office-building-tabs" aria-label="Gebouwendossier">';
  foreach ($dossierSections as $tab=>$label) echo '<a href="'.$h($tabUrl($tab)).'"'.($activeTab===$tab?' aria-current="page"':'').'>'.$h($label).'</a>';
  echo '</nav>';
  if (in_array($activeTab,['overzicht','gebouwkaart'],true)) echo \Brebo\Office\Buildings\OfficeBuildingHeaderMap::render((int)$buildingId,$headerLocation,$headerZones,$headerZoneToken,is_string($_GET['zone_edit']??null)?$_GET['zone_edit']:null);
  echo '<div class="office-building-dossier-grid'.($activeTab==='overzicht'?'':' office-building-dossier-single').'">';
  if (in_array($activeTab,['overzicht','gebouwgegevens'],true)) echo '<section id="gebouwgegevens"><h2>Gebouwgegevens</h2><dl><dt>Gebouw</dt><dd>' . $h($selectedBuilding['building_name']) . '</dd><dt>Adres</dt><dd>' . $h(trim(implode(' ', array_filter([$selectedBuilding['street_address'] ?? '', $selectedBuilding['postal_code'] ?? '', $selectedBuilding['city'] ?? ''])))) . '</dd><dt>Gekoppelde projecten</dt><dd><a href="'.$h($tabUrl('projecten')).'">' . (int)$selectedBuilding['project_count'] . ' toegankelijk</a></dd><dt>Actieve zones</dt><dd>' . ($selectedBuilding['active_zone_count'] === null ? 'Niet beschikbaar' : (int)$selectedBuilding['active_zone_count']) . '</dd></dl></section>';
  if (in_array($activeTab,['overzicht','projecten'],true)) {
  echo '<section id="projecten"><h2>Projecten bij dit gebouw</h2>';
  if ($linkedProjects === null) {
    echo '<p role="status">Gekoppelde projecten zijn tijdelijk niet beschikbaar.</p>';
  } elseif ($linkedProjects === []) {
    echo '<p>Er zijn geen gekoppelde projecten waarvoor je toegang hebt.</p>';
  } else {
    echo '<p>Open het project voor de opdracht, werkvoorbereiding, planning en uitvoering.</p><div class="office-building-projects"><table><thead><tr><th scope="col">Project</th><th scope="col">Status</th><th scope="col">Gebouw in project</th></tr></thead><tbody>';
    require_once dirname(__DIR__).'/src/Project/OfficeProjectPageStructure.php';
    foreach ($linkedProjects as $linkedProject) {
      $projectUrl = '/office-test/projecten/detail?id='.(int)$linkedProject['id'];
      $projectName = trim((string)$linkedProject['code'].' · '.(string)$linkedProject['title'], ' ·');
      $projectStatus = (string)($linkedProject['status'] ?? '');
      echo '<tr><td><a href="'.$h($projectUrl).'">'.$h($projectName !== '' ? $projectName : 'Project '.(int)$linkedProject['id']).'</a></td><td>'.$h(\Brebo\Office\Project\OfficeProjectPageStructure::statusLabel($projectStatus)).'</td><td><a href="'.$h($projectUrl.'&tab=gebouwen').'">Gebouwen openen</a></td></tr>';
    }
    echo '</tbody></table></div>';
  }
  echo '</section>';
  }
  if ($activeTab==='overzicht') {
    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingWorkbenches.php';
    $workbenches=null;
    try {
      $workbenches=\Brebo\Office\Buildings\OfficeBuildingWorkbenches::forBuilding($db,(int)$operator->operatorId,(int)$buildingId);
    } catch (Throwable $workbenchError) {
      // An unavailable specialist must not prevent access to the building or projects.
      error_log('Office building workbenches unavailable: '.get_class($workbenchError));
    }
    echo \Brebo\Office\Buildings\OfficeBuildingWorkbenches::render($workbenches);
  }
   if ($activeTab==='gebouwgegevens' && $editToken!=='') {
     require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingUpdateService.php';
     echo '<section class="office-building-edit"><details open><summary>Gebouwgegevens wijzigen</summary><form method="post"><input type="hidden" name="building_action" value="update"><input type="hidden" name="csrf_token" value="'.$h($editToken).'"><input type="hidden" name="revision" value="'.$h(\Brebo\Office\Buildings\OfficeBuildingUpdateService::revision($selectedBuilding)).'">';
     foreach (['building_name'=>'Gebouwnaam','street_address'=>'Straat en huisnummer','postal_code'=>'Postcode','city'=>'Plaats'] as $key=>$label) echo '<p><label>'.$h($label).' <input name="building['.$key.']" value="'.$h($selectedBuilding[$key]??'').'"></label></p>';
     echo '<button type="submit">Wijzigingen opslaan</button></form></details></section>';
   }
  if ($activeTab==='woningen' && $dwellingEnabled) {
    echo '<section id="woningen"><h2>Woningen</h2>';
    try {
      require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRepository.php';
      $dwellings=(new \Brebo\Office\Buildings\OfficeBuildingDwellingRepository($db))->listing((int)$operator->operatorId,(int)$buildingId);
      echo '<table><thead><tr><th>Woningcode</th><th>Huisnummer</th><th>Verdieping</th><th>Woningtype</th><th>Status</th></tr></thead><tbody>';
      foreach ($dwellings as $d) echo '<tr><td>'.$h($d['dwelling_code']).'</td><td>'.$h($d['house_number']).'</td><td>'.$h($d['floor_label']).'</td><td>'.$h($d['housing_type_name']).'</td><td>'.($d['active']?'Actief':'Inactief').'</td></tr>';
      echo '</tbody></table>';
      if (!$dwellings) echo '<p>Geen woningen geregistreerd.</p>';
      $q=$db->prepare('SELECT id,code,name FROM office_housing_types WHERE building_id=? ORDER BY name,id');
      $q->execute([$buildingId]);
      $options='<option value="">Geen woningtype</option>';
      foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) $options.='<option value="'.(int)$t['id'].'">'.$h($t['code'].' · '.$t['name']).'</option>';
      echo '<details><summary>Woning toevoegen</summary><form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="create_dwelling"><input type="hidden" name="csrf_token" value="'.$h($dwellingToken).'"><p><label>Woningcode <input name="dwelling_code" maxlength="100" required></label></p><p><label>Huisnummer <input name="house_number" maxlength="40" required></label></p><p><label>Verdieping <input name="floor_label" maxlength="80"></label></p><p><label>Woningtype <select name="housing_type_id">'.$options.'</select></label></p><button>Opslaan</button></form></details>';
      echo '<details><summary>Woningen importeren (CSV)</summary><p>UTF-8 CSV met puntkomma, maximaal 1000 woningen en 250 kB. Gebruik bestaande woningtypecodes. Bestaande woningcodes worden niet overschreven.</p><pre>woningcode;huisnummer;verdieping;woningtype&#10;W001;12;Begane grond;A&#10;W002;14;1;B</pre><form method="post" enctype="multipart/form-data" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="import_dwellings"><input type="hidden" name="csrf_token" value="'.$h($dwellingToken).'"><label>CSV-bestand <input type="file" name="dwelling_csv" accept=".csv,text/csv" required></label><button>Woningen importeren</button></form></details>';
      foreach ($dwellings as $d) {
        $editOptions='<option value="">Geen woningtype</option>';
        $q->execute([$buildingId]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $t) $editOptions.='<option value="'.(int)$t['id'].'"'.((int)$d['housing_type_id']===(int)$t['id']?' selected':'').'>'.$h($t['code'].' · '.$t['name']).'</option>';
        echo '<details><summary>Woning '.$h($d['dwelling_code']).' bewerken</summary><form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="update_dwelling"><input type="hidden" name="csrf_token" value="'.$h($dwellingToken).'"><input type="hidden" name="dwelling_id" value="'.(int)$d['id'].'"><input type="hidden" name="revision" value="'.$h(\Brebo\Office\Buildings\OfficeBuildingDwellingRepository::revision($d)).'">';
        foreach (['dwelling_code'=>'Woningcode','house_number'=>'Huisnummer','floor_label'=>'Verdieping'] as $key=>$label) echo '<p><label>'.$h($label).' <input name="'.$key.'" value="'.$h($d[$key]).'"></label></p>';
        echo '<p><label>Woningtype <select name="housing_type_id">'.$editOptions.'</select></label></p><button>Wijzigingen opslaan</button></form></details>';
      }
      if ($roomEnabled) {
        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRoomRepository.php';
        $roomRepo=new \Brebo\Office\Buildings\OfficeBuildingDwellingRoomRepository($db);
        foreach ($dwellings as $d) {
          echo '<details id="woning-'.(int)$d['id'].'"><summary>Ruimten woning '.$h($d['dwelling_code']).'</summary>';
          try {
            $rooms=$roomRepo->listing((int)$operator->operatorId,(int)$buildingId,(int)$d['id']);
            if (!$rooms) echo '<p>Geen ruimten geregistreerd.</p>';
            foreach ([...$rooms,[]] as $room) {
              if (!$d['active']) {if ($room) echo '<p>'.$h($room['room_name']).'</p>';continue;}
              echo '<form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="save_dwelling_room"><input type="hidden" name="csrf_token" value="'.$h($dwellingToken).'"><input type="hidden" name="dwelling_id" value="'.(int)$d['id'].'">';
              if ($room) echo '<input type="hidden" name="room_id" value="'.(int)$room['id'].'"><input type="hidden" name="revision" value="'.$h(\Brebo\Office\Buildings\OfficeBuildingDwellingRoomRepository::revision($room)).'">';
              foreach (['room_code'=>'Ruimtecode','room_name'=>'Ruimtenaam','floor_label'=>'Verdieping'] as $key=>$label) echo '<label>'.$h($label).' <input name="'.$key.'" value="'.$h($room[$key]??'').'"'.($key==='floor_label'?'':' required').'></label> ';
              echo '<button>'.($room?'Wijzigen':'Ruimte toevoegen').'</button></form>';
            }
          } catch (Throwable $e) {echo '<p>Ruimten tijdelijk niet beschikbaar.</p>';}
          echo '</details>';
        }
      }
    } catch (Throwable $e) {echo '<p>Woningregister tijdelijk niet beschikbaar.</p>';}
    echo '</section>';
  }
  if($activeTab==='building-elements' && $elementsEnabled){
    echo '<section id="building-elements"><h2>Bouwdelen</h2>';
    try{
      require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementRepository.php';
      $elements=(new \Brebo\Office\Project\OfficeBuildingElementRepository($db))->forBuilding((int)$buildingId);
      echo '<table><thead><tr><th>Groep</th><th>Code</th><th>Omschrijving</th><th>Hoeveelheid</th><th>Scope</th></tr></thead><tbody>';
      foreach($elements as $element)echo '<tr><td>'.$h($element['classification_code']).'</td><td>'.$h($element['element_code']).'</td><td>'.$h($element['description']).'</td><td>'.$h($element['quantity']).' '.$h($element['unit']).'</td><td>'.($element['housing_type_id']===null?'Gebouwtotaal':'Woningtype #'.(int)$element['housing_type_id']).'</td></tr>';
      echo '</tbody></table>';
      if($elements===[])echo '<p>Geen bouwdelen geregistreerd.</p>';
      $housingOptions='<option value="">Gebouwtotaal</option>';
      $housingQuery=$db->prepare('SELECT id,code,name FROM office_housing_types WHERE building_id=? ORDER BY name,id');
      $housingQuery->execute([$buildingId]);
      foreach($housingQuery->fetchAll(PDO::FETCH_ASSOC) as $housing)$housingOptions.='<option value="'.(int)$housing['id'].'">'.$h($housing['code'].' · '.$housing['name']).'</option>';
      if($elementCsrf!=='')echo '<details><summary>Bouwdeel toevoegen</summary><form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="action" value="create_building_element"><input type="hidden" name="csrf_token" value="'.$h($elementCsrf).'"><p><label>Groep <input name="classification" pattern="[0-9]{2}" maxlength="2" required></label> <label>Code <input name="code" maxlength="100" required></label></p><p><label>Omschrijving <input name="description" maxlength="255" required></label></p><p><label>Scope <select name="housing_type_id">'.$housingOptions.'</select></label></p><p><label>Eenheid <input name="unit" maxlength="30" required></label> <label>Hoeveelheid voor gekozen scope <input name="quantity" type="number" min="0" step="0.0001" required></label></p><button>Opslaan</button></form></details>';
    }catch(Throwable $e){echo '<p>Bouwdelen tijdelijk niet beschikbaar.</p>';}
    echo '</section>';
  }
  if ($activeTab==='gebouwmodel' && $modelCanRead) {
    try {
      require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingModelView.php';
      $snapshot=$modelReady?$modelService->latest((int)$buildingId):['revision'=>0,'model'=>\Brebo\Office\Buildings\OfficeBuildingModel::blank()];
      echo \Brebo\Office\Buildings\OfficeBuildingModelView::render((int)$buildingId,$snapshot,$modelService->elements((int)$buildingId),$modelCanManage,$modelReady,$modelToken);
    } catch(Throwable $e) {echo '<section><p role="status">Gebouwmodel tijdelijk niet beschikbaar.</p></section>';}
  }
  if ($activeTab==='historie' && $editToken!=='' && getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')==='enabled') {
    echo '<section id="historie"><details open><summary>Gebouwhistorie</summary>';
    try {
      $q=$db->prepare("SELECT e.event_type,e.before_json,e.after_json,e.created_at,a.username FROM office_building_audit_events e LEFT JOIN office_operator_accounts a ON a.id=e.operator_id WHERE e.building_id=? AND e.context_type='register' ORDER BY e.id DESC LIMIT 100");
      $q->execute([$buildingId]);
      $events=$q->fetchAll(PDO::FETCH_ASSOC);
      echo '<p>Laatste 100 registraties en wijzigingen.</p><table><thead><tr><th>Wanneer</th><th>Wie</th><th>Wat</th><th>Wijziging</th></tr></thead><tbody>';
      foreach ($events as $event) {
        $before=json_decode((string)$event['before_json'],true)?:[];
        $after=json_decode((string)$event['after_json'],true)?:[];
        $changes=[];
        foreach (['building_name'=>'Gebouwnaam','street_address'=>'Adres','postal_code'=>'Postcode','city'=>'Plaats'] as $key=>$label) {
          if (($before[$key]??null)!==($after[$key]??null)) $changes[]=$label.': '.($before[$key]??'—').' → '.($after[$key]??'—');
        }
        echo '<tr><td>'.$h($event['created_at']).'</td><td>'.$h($event['username']??'Onbekende medewerker').'</td><td>'.$h(['created'=>'Geregistreerd','updated'=>'Gewijzigd'][$event['event_type']]??$event['event_type']).'</td><td>'.$h(implode('; ',$changes)).'</td></tr>';
      }
      if (!$events) echo '<tr><td colspan="4">Geen geregistreerde historie.</td></tr>';
      echo '</tbody></table>';
    } catch (Throwable $e) {echo '<p>Historie tijdelijk niet beschikbaar.</p>';}
    echo '</details></section>';
  }
  // CL-204 register remains readable; authorized concept drafts may be revised.
  // Never interpret missing schema or inaccessible data as an empty confirmed register.
  if ($activeTab==='opnames' && getenv('OFFICE_TEST_CL204_OPNAMES_READ_ENABLED') === 'enabled') {
    echo '<section id="opnames" class="office-building-opnames"><h2>Opnames</h2><p>CL-204 Projectopname. Inspecties blijven een afzonderlijk onderdeel.</p>';
    $selectedOpname = null;
    $cl204RegisterReady = false;
    try {
      require_once dirname(__DIR__) . '/src/Process/OfficeProcessFormRepository.php';
      $opnames = (new \Brebo\Office\Process\OfficeProcessFormRepository($db))->listBuildingOpnames((int)$buildingId);
      $selectedOpname = $requestedCl204Opname ?? null;
      $cl204RegisterReady = true;
      if ($opnames === []) {
        echo '<p>Voor dit gebouw zijn nog geen CL-204-opnames geregistreerd.</p>';
      } else {
        echo '<table><thead><tr><th>Opname</th><th>Formulierstatus</th><th>Revisie</th><th>Bijgewerkt</th></tr></thead><tbody>';
        foreach ($opnames as $opname) {
          echo '<tr><td><a href="/office-test/gebouwen?id=' . (int)$buildingId . '&amp;tab=opnames&amp;opname_id=' . (int)$opname['id'] . '">CL-204 #' . (int)$opname['id'] . '</a></td><td>' . $h($opname['status']) . '</td><td>' . (int)$opname['revision'] . '</td><td>' . $h($opname['updated_at']) . '</td></tr>';
        }
        echo '</tbody></table>';
      }
    } catch (PDOException $opnameError) {
      error_log('Office building CL-204 opnames unavailable: ' . $opnameError->getCode());
      echo '<p role="status">Opnames zijn tijdelijk niet beschikbaar; opslag of toegang moet nog worden gecontroleerd.</p>';
    }
    if ($cl204RegisterReady && $selectedOpname !== null) {
      echo '<section class="office-cl204-readonly"><h3>Opname CL-204 #' . (int)$selectedOpname['id'] . '</h3><p>Status: ' . $h($selectedOpname['status']) . ' · Revisie ' . (int)$selectedOpname['revision'] . '</p>';
      if ($cl204CsrfReady && $selectedOpname['status'] === 'concept') {
        echo '<p><a href="#cl204-editor">Bewerken / nieuwe revisie</a></p>';
      }
      require_once dirname(__DIR__) . '/src/Process/OfficeCl204Projectopname.php';
      $controlData = is_array($selectedOpname['data']['controls'] ?? null) ? $selectedOpname['data']['controls'] : [];
      echo '<table><thead><tr><th>Controle</th><th>Stand</th></tr></thead><tbody>';
      foreach (\Brebo\Office\Process\OfficeCl204Projectopname::controls() as $controlKey => $definition) {
        echo '<tr><td>' . $h($definition['label']) . '</td><td>' . $h($controlData[$controlKey]['status'] ?? 'Niet vastgelegd') . '</td></tr>';
      }
      echo '</tbody></table><h4>Disciplines</h4><p>' . $h(implode(', ', array_filter($selectedOpname['data']['disciplines'] ?? [], 'is_string'))) . '</p></section>';
      // History is read-only and scoped to this authorized building and opname.
      try {
        $history = (new \Brebo\Office\Process\OfficeProcessFormRepository($db))->listBuildingOpnameHistory((int)$buildingId, (int)$selectedOpname['id']);
        echo '<details class="office-cl204-history"><summary>Revisiehistorie (' . count($history) . ' gebeurtenissen)</summary>';
        $previousSnapshot = null;
        foreach ($history as $event) {
          $snapshot = json_decode((string)$event['snapshot_json'], true);
          $currentData = is_array($snapshot) ? (isset($snapshot['data']) && is_array($snapshot['data']) ? $snapshot['data'] : $snapshot) : [];
          echo '<article><h4>Revisie ' . (int)$event['revision'] . ' · ' . $h($event['event_type']) . '</h4>';
          echo '<p>Datum: ' . $h($event['created_at']) . ' · Medewerker: ' . $h($event['actor_operator_id']) . '</p>';
          echo '<p>Reden: ' . $h($event['reason']) . '</p>';
          if ($previousSnapshot !== null && in_array($event['event_type'], ['revised','created'], true)) {
            $before = is_array($previousSnapshot['controls'] ?? null) ? $previousSnapshot['controls'] : [];
            $after = is_array($currentData['controls'] ?? null) ? $currentData['controls'] : [];
            $changes = [];
            foreach (\Brebo\Office\Process\OfficeCl204Projectopname::controls() as $key => $definition) {
              $old = (string)($before[$key]['status'] ?? 'onbekend');
              $new = (string)($after[$key]['status'] ?? 'onbekend');
              if ($old !== $new) $changes[] = $h($definition['label']) . ': ' . $h($old) . ' → ' . $h($new);
            }
            $oldDisciplines = $previousSnapshot['disciplines'] ?? [];
            $newDisciplines = $currentData['disciplines'] ?? [];
            if ($oldDisciplines !== $newDisciplines) $changes[] = 'Disciplines gewijzigd';
            echo $changes === [] ? '<p>Geen wijzigingen in controle-statussen of disciplines.</p>' : '<ul><li>' . implode('</li><li>', $changes) . '</li></ul>';
          }
          $previousSnapshot = $currentData;
          echo '</article>';
        }
        echo '</details>';
      } catch (\PDOException $historyError) {
        error_log('CL-204 history unavailable: ' . $historyError->getCode());
        echo '<p role="status">Revisiehistorie tijdelijk niet beschikbaar.</p>';
      }
    }

    if ($cl204RegisterReady
        && $cl204CanManage
        && $selectedOpname !== null) {

      require_once dirname(__DIR__)
        . '/src/Process/OfficeCl204KozijnPhotoGallery.php';


      $kozijnPdfUrl = '/office-test/gebouwen?'
        . http_build_query([
          'id'=>(int)$buildingId,
          'opname_id'=>(int)$selectedOpname['id'],
          'revision'=>(int)$selectedOpname['revision'],
          'cl204_pdf'=>1
        ]);

      if (isset($selectedOpname['data']['kozijnopname'])) {
        echo '<p><a class="office-kozijn-pdf-download" href="'
          . $h($kozijnPdfUrl)
          . '">BREBO PDF downloaden</a></p>';

        if ($cl204CsrfReady) {
          echo '<form method="post" action="/office-test/gebouwen?id='
            . (int)$buildingId . '">';

          echo '<input type="hidden" name="building_action"'
            . ' value="cl204_pdf_register">';

          echo '<input type="hidden" name="csrf_token" value="'
            . $h($cl204Csrf) . '">';

          echo '<input type="hidden" name="form_id" value="'
            . (int)$selectedOpname['id'] . '">';

          echo '<input type="hidden" name="revision" value="'
            . (int)$selectedOpname['revision'] . '">';

          echo '<button type="submit">'
            . 'PDF opslaan in Documenten</button></form>';
        }

        if (($_GET['kozijn_pdf_saved'] ?? '') === '1') {
          echo '<p>PDF-registratie afgerond. '
            . 'Controleer het document in Documenten.</p>';
        }

      }

      echo \Brebo\Office\Process\OfficeCl204KozijnPhotoGallery::render(
        $selectedOpname['data'],
        (int)$buildingId,
        (int)$selectedOpname['id']
      );
    }

    if (
        $cl204RegisterReady
        && $cl204CanManage
        && $selectedOpname !== null
        && isset($selectedOpname['data']['kozijnopname'])
        && getenv('OFFICE_TEST_MEASURE_KOZIJN_API_ENABLED') === 'enabled'
    ) {
        $measureMobileUrl = '/office-test/measure/kozijnopname?'
            . http_build_query([
                'building_id' => (int)$buildingId,
                'opname_id' => (int)$selectedOpname['id'],
            ]);
        echo '<p><a href="'
            . htmlspecialchars($measureMobileUrl, ENT_QUOTES, 'UTF-8')
            . '">Openen in Measure</a></p>';
    }

    if ($cl204RegisterReady && $cl204CsrfReady) {
      require_once dirname(__DIR__) . '/src/Process/OfficeCl204FormView.php';
      $draft = $selectedOpname !== null && $selectedOpname['status'] === 'concept' ? $selectedOpname['data'] : [];
      if ($selectedOpname === null || $selectedOpname['status'] === 'concept') {
        echo '<div id="cl204-editor" class="office-cl204-editor"><h3>' . ($selectedOpname !== null ? 'Conceptopname bewerken' : 'Nieuwe projectopname') . '</h3><p>' . ($selectedOpname !== null ? 'Wijzigingen worden als nieuwe revisie opgeslagen. Vermeld de reden van wijziging.' : 'Leg de opname vast als concept.') . '</p>';
        echo '<form method="post" action="/office-test/gebouwen?id=' . (int)$buildingId . '">';
        echo '<input type="hidden" name="csrf_token" value="' . $h($cl204Csrf) . '">';
        if ($selectedOpname !== null) {
          echo '<input type="hidden" name="form_id" value="' . (int)$selectedOpname['id'] . '">';
          echo '<input type="hidden" name="revision" value="' . (int)$selectedOpname['revision'] . '">';
        }
        echo \Brebo\Office\Process\OfficeCl204FormView::render($draft);

        if ($selectedOpname !== null) {
          echo '<script src="/office-test/assets/office-kozijnphoto.js" defer></script>';
        }

        echo '<label for="cl204_reason">' . ($selectedOpname !== null ? 'Reden van wijziging' : 'Reden van vastlegging') . '</label><input id="cl204_reason" name="reason" maxlength="500" required>';
        echo '<button type="submit">' . ($selectedOpname !== null ? 'Revisie opslaan' : 'Conceptopname opslaan') . '</button></form></div>';
      }
    } else {
      echo '<p>Opname wijzigen is nog niet geactiveerd.</p>';
    }
    echo '</section>';
  }
  if ($activeTab==='locatie') {
    echo '<section id="locatie"><h2>Adreslocatie en luchtfoto</h2><p>Zoek een adres via de Nederlandse BAG of het Vlaamse Adressenregister. Selecteer het juiste adres en sla de locatie op in dit gebouwendossier.</p>';
    if ($addressSource==='nl') {
      if ($pdokStorageReady) {
        echo '<p role="status">BAG-opslagvelden beschikbaar.</p>';
      } else {
        echo '<p role="status">BAG-opslag niet beschikbaar: ' . $h(implode(', ', $pdokStorageMissing)) . '.</p>';
      }
      if ($bagToken==='') echo '<p role="status">BAG koppelen is niet vrijgegeven: controleer schrijfrechten en activering. De kaart blijft beschikbaar.</p>';
    } else {
      echo '<p role="status">Belgische huisnummeradressen komen uit Digitaal Vlaanderen. Het geselecteerde adres kan worden opgeslagen zonder een Nederlandse BAG-koppeling.</p>';
      if ($bagToken==='') echo '<p role="status">Adreslocatie opslaan is niet vrijgegeven: controleer schrijfrechten en activering. De kaart blijft beschikbaar.</p>';
    }
    echo '<form method="get" action="/office-test/gebouwen"><input type="hidden" name="id" value="' . (int)$buildingId . '"><input type="hidden" name="tab" value="locatie">'
      . '<label for="address-country">Land</label> <select id="address-country" name="address_country">'
      . '<option value=""'.($addressRequestedCountry===''?' selected':'').'>Automatisch op basis van adres</option>'
      . '<option value="nl"'.($addressRequestedCountry==='nl'?' selected':'').'>Nederland (BAG)</option>'
      . '<option value="be"'.($addressRequestedCountry==='be'?' selected':'').'>België (Adressenregister)</option>'
      . '</select> <label for="pdok-q">Adres zoeken</label> <input id="pdok-q" name="pdok_q" maxlength="160" required value="'
      . $h($pdokQuery !== '' ? $pdokQuery : trim(implode(' ', array_filter([$selectedBuilding['street_address'] ?? '', $selectedBuilding['postal_code'] ?? '', $selectedBuilding['city'] ?? '']))))
      . '" class="office-building-address-input"> <button type="submit">Adres zoeken</button></form>';
    if ($pdokNotice !== '') echo '<p role="status">' . $h($pdokNotice) . '</p>';
    // Never auto-select result zero: fuzzy address matches can be geographically unrelated.
    $selectedIndex = filter_input(INPUT_GET, 'pdok_choice', FILTER_VALIDATE_INT);
    if (!is_int($selectedIndex) || !array_key_exists($selectedIndex, $pdokResults)) $selectedIndex = null;
    foreach ($pdokResults as $index => $result) {
      echo '<p><strong>' . $h($result['label']) . '</strong> — ' . $h($result['lat']) . ', ' . $h($result['lon']);
      if ($index === $selectedIndex) {
        echo ' <strong>(geselecteerd voor kaart)</strong>';
      } else {
        $choiceUrl = '/office-test/gebouwen?' . http_build_query([
          'id' => $buildingId, 'tab'=>'locatie', 'pdok_q' => $pdokQuery,
          'address_country' => $addressRequestedCountry, 'pdok_choice' => $index,
        ]);
        echo ' <a href="' . $h($choiceUrl) . '">Toon op kaart</a>';
      }
      echo '</p>';
    }
    if ($bagRow!==null && !empty($bagRow['bag_id'])) echo '<p>Gekoppeld BAG-adres: '.$h($bagRow['bag_id']).' · geverifieerd '.$h($bagRow['bag_verified_at']).'</p>';
    $location = null;
    if ($selectedIndex !== null) {
      $location = $pdokResults[$selectedIndex];
    } elseif ($pdokQuery === '' && $bagRow !== null
      && is_numeric($bagRow['latitude']) && is_numeric($bagRow['longitude'])) {
      $storedSource = !empty($bagRow['bag_id']) ? 'nl' : \Brebo\Office\Buildings\OfficeBuildingMapCards::sourceForPostalCode($bagRow['postal_code']);
      if ($storedSource==='be' || !empty($bagRow['bag_id'])) {
        $location = ['source'=>$storedSource, 'bag_id'=>$bagRow['bag_id'], 'lat'=>$bagRow['latitude'], 'lon'=>$bagRow['longitude'], 'stored'=>true];
        if ($storedSource==='be') echo '<p role="status"><strong>Opgeslagen adreslocatie:</strong> '.$h(trim($bagRow['street_address'].', '.$bagRow['postal_code'].' '.$bagRow['city'])).'</p>';
      }
    }
    if ($location !== null) {
      if (($location['source']??'')==='nl' && $selectedIndex !== null
        && $bagToken!=='' && preg_match('/^[0-9]{16}$/D', $location['bag_id']??'')) {
        echo '<form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="link_bag"><input type="hidden" name="csrf_token" value="'.$h($bagToken).'"><input type="hidden" name="revision" value="'.$h(\Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository::revision($bagRow)).'"><input type="hidden" name="bag_id" value="'.$h($location['bag_id']).'"><button type="submit">BAG-adres koppelen</button></form>';
      } elseif (($location['source']??'')==='nl' && $selectedIndex!==null && $bagToken!=='') {
        echo '<p role="status">Kies een officieel BAG-adres met huisnummer om te koppelen.</p>';
      }
      if (($location['source']??'')==='be') {
        if ($selectedIndex!==null && $bagToken!=='') {
          $revision=\Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository::revision($bagRow);
          $selection=\Brebo\Office\Buildings\OfficeBuildingAddressSearch::flemishSelectionKey($location);
          echo '<form method="post" action="/office-test/gebouwen?id='.(int)$buildingId.'"><input type="hidden" name="building_action" value="link_flemish_address"><input type="hidden" name="csrf_token" value="'.$h($bagToken).'"><input type="hidden" name="revision" value="'.$h($revision).'"><input type="hidden" name="flemish_query" value="'.$h($pdokQuery).'"><input type="hidden" name="flemish_selection" value="'.$h($selection).'">';
          echo '<p>Opslaan vervangt de geregistreerde adresgegevens en coördinaten van dit gebouw. Een eventuele oude Nederlandse BAG-koppeling vervalt. Bestaande zones worden niet verplaatst.</p><button type="submit">Adreslocatie opslaan</button></form>';
        }
        $mapUrl = !empty($location['stored'])
          ? \Brebo\Office\Buildings\OfficeBuildingMapCards::mapUrl($location['lat'],$location['lon'],'be',900,520,90,52)
          : \Brebo\Office\Buildings\OfficeBuildingAddressSearch::flemishMapUrl($location);
        if ($mapUrl!==null) echo '<figure class="office-building-map"><img src="'.$h($mapUrl).'" alt="Officiële Vlaamse luchtfoto bij het adres"><figcaption>Luchtfoto: © Digitaal Vlaanderen. '.(!empty($location['stored'])?'Opgeslagen gebouwlocatie.':'Voorvertoning van het geselecteerde adres.').'</figcaption></figure>';
      } else {
        $lat = (float)$location['lat']; $lon = (float)$location['lon'];
        $r = 6378137.0; $x = $r * deg2rad($lon); $y = $r * log(tan(M_PI / 4 + deg2rad($lat) / 2));
        $bbox = implode(',', [$x - 90, $y - 52, $x + 90, $y + 52]);
        $mapUrl = 'https://service.pdok.nl/hwh/luchtfotorgb/wms/v1_0?' . http_build_query([
          'service' => 'WMS', 'version' => '1.3.0', 'request' => 'GetMap',
          'layers' => 'Actueel_orthoHR', 'styles' => '', 'crs' => 'EPSG:3857',
          'bbox' => $bbox, 'width' => 900, 'height' => 520,
          'format' => 'image/jpeg', 'transparent' => 'false',
        ]);
        echo '<figure class="office-building-map"><img src="' . $h($mapUrl) . '" alt="PDOK-luchtfoto bij het geselecteerde BAG-adres"><figcaption>PDOK-luchtfoto bij de bewust gekozen locatie.</figcaption></figure>';
      }
    } elseif ($pdokResults !== []) {
      echo '<p role="status">Selecteer eerst een adres met ‘Toon op kaart’. Er is nog geen locatie gekozen of gekoppeld.</p>';
    }
    echo '</section>';
  }
  echo '</div></main></body></html>';
  exit;
}
if ($canCreate) {
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
  echo '<section><details'.($registerError!=='' || $newBuilding!==[]?' open':'').'><summary>+ Nieuw gebouw</summary>';
  if ($registerError!=='') echo '<p role="alert">'.$h($registerError).'</p>';
  echo '<form method="post" action="/office-test/gebouwen"><input type="hidden" name="csrf_token" value="'.$h($registerToken).'">'.\Brebo\Office\Buildings\OfficeBuildingCreateForm::render($newBuilding).'</form></details></section>';
}
echo '<section>';
if ($buildings === []) {
  echo '<p>Geen toegankelijke gebouwen gevonden.</p>';
} else {
  require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingMapCards.php';
  echo \Brebo\Office\Buildings\OfficeBuildingMapCards::render($buildings);
}
echo '</section></main></body></html>';
