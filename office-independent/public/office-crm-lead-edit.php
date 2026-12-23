<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_BASE_PATH')!=='/office-test' || getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled'
    || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only' || getenv('OFFICE_CRM_SESSION_MODE')!=='enabled'
    || getenv('OFFICE_LOGIN_ENABLED')!=='enabled' || getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED')!=='enabled') {
    http_response_code(503); exit('Leadbeheer niet beschikbaar.');
}
$host=$_SERVER['HTTP_HOST']??'';$allowed=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed)||$allowed===''||!hash_equals($allowed,(string)$host)||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
try {
 foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
 $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
 $operator=$provider->currentOperator();
 if ($operator===null) { header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302); exit; }
 $stmt=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');$stmt->execute([$operator->operatorId]);
 if (!$stmt->fetchColumn()) { http_response_code(403); exit('Geen CRM-toegang.'); }
 $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if (!is_int($id)) { http_response_code(400); exit('Ongeldig leadnummer.'); }

 require_once dirname(__DIR__).'/src/Crm/OfficeCrmScope.php';
 $crmScope = new \Brebo\Office\Crm\OfficeCrmScope($db);
 $crmActor = (int)$operator->operatorId;

 if (!$crmScope->canReadLead($crmActor,$id)) {
     http_response_code(404);
     exit('Lead niet gevonden.');
 }

 if (!$operator->canEditCrm
     || !$crmScope->canEditLead($crmActor,$id)) {
     http_response_code(403);
     exit('Geen schrijfrecht voor deze lead.');
 }
 $stmt=$db->prepare('SELECT id,title,source_detail,campaign,contact_name,contact_email,description,owner_operator_id,relation_id,updated_at,converted_opportunity_id,status FROM office_crm_leads WHERE id=?');
 $stmt->execute([$id]);$lead=$stmt->fetch(PDO::FETCH_ASSOC);
 if (!$lead) { http_response_code(404); exit('Lead niet gevonden.'); }
} catch(Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED')!=='enabled') { http_response_code(403); exit('Leadbewerking niet vrijgegeven.'); }
$owners=$db->query("SELECT id,username FROM office_operator_accounts WHERE active=1 ORDER BY username,id")->fetchAll(PDO::FETCH_ASSOC);
$relations=$db->query("SELECT id,display_name FROM office_crm_relations WHERE status='active' ORDER BY display_name LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
if ($lead['status']!=='active'||$lead['converted_opportunity_id']!==null) { http_response_code(409); exit('Deze lead is niet bewerkbaar.'); }
if (session_status()!==PHP_SESSION_ACTIVE) {
 session_name('BREBO_CRM_LEAD_EDIT');
 session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
 if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_lead_edit_csrf'])) $_SESSION['crm_lead_edit_csrf']=bin2hex(random_bytes(32));
$h=static fn(mixed $v):string=>htmlspecialchars((string)($v??''),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$fields=['title'=>255,'source_detail'=>255,'campaign'=>255,'contact_name'=>255,'contact_email'=>254,'description'=>10000];
$labels=['title'=>'Aanvraag','source_detail'=>'Specificatie bron','campaign'=>'Campagne','contact_name'=>'Contactpersoon','contact_email'=>'E-mailadres','description'=>'Omschrijving'];
$error='';
if ($method==='POST') {
 if (!is_string($_POST['csrf']??null)||!hash_equals((string)$_SESSION['crm_lead_edit_csrf'],$_POST['csrf'])) { http_response_code(403); exit('Ongeldige formulierbeveiliging.'); }
 $values=[];
 foreach ($fields as $key=>$max) {
  if (!is_string($_POST[$key]??null)) { $error='Ongeldige invoer.';break; }
  $value=$key==='campaign'?$_POST[$key]:trim($_POST[$key]);
  if (mb_strlen($value,'UTF-8')>$max || ($key==='campaign' && (!mb_check_encoding($value,'UTF-8') || preg_match('/[\x00-\x1F\x7F]/',$value)))) { $error='Ongeldige invoer.';break; }
  $values[$key]=$value;
 }
 if (!$error && ($values['title']===''||($values['contact_email']!==''&&!filter_var($values['contact_email'],FILTER_VALIDATE_EMAIL)))) $error='Controleer titel en e-mailadres.';
 $reason=trim(is_string($_POST['reason']??null)?$_POST['reason']:'');
 if (!$error && ($reason===''||mb_strlen($reason)>500)) $error='Geef een wijzigingsreden op (maximaal 500 tekens).';
 $relationRaw=$_POST['relation_id']??'';
 $relationId=$relationRaw===''?null:filter_var($relationRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if (!$error && $relationRaw!=='' && !is_int($relationId)) $error='Ongeldige relatie.';
 if (!$error && $relationId!==null) {
  $check=$db->prepare("SELECT 1 FROM office_crm_relations WHERE id=? AND status='active'");$check->execute([$relationId]);
  if (!$check->fetchColumn()) $error='Relatie niet beschikbaar.';
 }
 $ownerRaw=$_POST['owner_operator_id']??'';
 $ownerId=$ownerRaw===''?null:filter_var($ownerRaw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
 if (!$error && $ownerRaw!=='' && !is_int($ownerId)) $error='Ongeldige verantwoordelijke.';
 if (!$error && $ownerId!==null) {
  $check=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1');$check->execute([$ownerId]);
  if (!$check->fetchColumn()) $error='Verantwoordelijke is niet actief.';
 }
 $expected=$_POST['expected_updated_at']??null;
 if (!$error && (!is_string($expected)||!hash_equals((string)$lead['updated_at'],$expected))) { http_response_code(409); exit('De lead is intussen gewijzigd. Ververs de pagina.'); }
 if (!$error) {
  try {
   $db->beginTransaction();
   $stmt=$db->prepare('SELECT * FROM office_crm_leads WHERE id=? FOR UPDATE');$stmt->execute([$id]);$current=$stmt->fetch(PDO::FETCH_ASSOC);
   if (!$current||$current['status']!=='active'||$current['converted_opportunity_id']!==null||!hash_equals((string)$current['updated_at'],$expected)) throw new RuntimeException('De lead is intussen gewijzigd.');
   $changed=[];
   foreach ($fields as $key=>$_) if ((string)($current[$key]??'')!==$values[$key]) $changed[$key]=['old'=>$current[$key],'new'=>$values[$key]];
   if (($current['relation_id']===null?null:(int)$current['relation_id'])!==$relationId) $changed['relation_id']=['old'=>$current['relation_id'],'new'=>$relationId];
   if (($current['owner_operator_id']===null?null:(string)$current['owner_operator_id'])!==($ownerId===null?null:(string)$ownerId)) $changed['owner_operator_id']=['old'=>$current['owner_operator_id'],'new'=>$ownerId];
   if (!$crmScope->canEditLead($crmActor,$id)) {
       throw new RuntimeException('Geen schrijfrecht.');
   }

   if (isset($changed['owner_operator_id'])
       && !$crmScope->allows($crmActor,'assign')) {
       throw new RuntimeException('Geen toewijzingsrecht.');
   }

   if ($changed) {
    $sets=implode(',',array_map(static fn($key)=>$key.'=?',array_keys($fields)));
    $stmt=$db->prepare('UPDATE office_crm_leads SET '.$sets.',relation_id=?,owner_operator_id=?,updated_at=NOW() WHERE id=?');
    $stmt->execute([...array_map(static fn($key)=>$values[$key]!==''?$values[$key]:null,array_keys($fields)),$relationId,$ownerId,$id]);
    $note=json_encode(['reason'=>$reason,'changes'=>$changed],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $stmt=$db->prepare("INSERT INTO office_crm_lead_events (lead_id,actor_operator_id,event_type,note) VALUES (?,?,'edited',?)");
    $stmt->execute([$id,(string)$operator->operatorId,$note]);
   }
   $db->commit();$_SESSION['crm_lead_edit_csrf']=bin2hex(random_bytes(32));
   header('Location: /office-test/crm/aanvragen/detail?id='.$id,true,303);exit;
  } catch(Throwable $e) { if ($db->inTransaction()) $db->rollBack();$error='Wijziging niet opgeslagen. Ververs de lead en probeer opnieuw.'; }
 }
 foreach ($fields as $key=>$_) if (isset($values[$key])) $lead[$key]=$values[$key];
 if (isset($relationRaw)) $lead['relation_id']=$relationId;
 $lead['owner_operator_id']=$ownerId;
}
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Lead bewerken · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-form-page"><main><p><a href="/office-test/crm/aanvragen/detail?id='.$id.'">← Terug naar leaddossier</a></p><h1>Lead bewerken</h1><p class="office-form-intro">Werk de aanvraag en opvolging bij. Geef bij het opslaan aan wat er is gewijzigd. Velden met * zijn verplicht.</p>';
if ($error!=='') echo '<div class="office-form-errors" role="alert">'.$h($error).'</div>';
echo '<section class="office-record-card"><form class="office-dossier-form office-record-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_lead_edit_csrf']).'"><input type="hidden" name="expected_updated_at" value="'.$h($lead['updated_at']).'"><fieldset><legend>Aanvraag</legend><div class="office-form-grid"><label class="office-form-wide">Onderwerp van de aanvraag *<input name="title" maxlength="255" required value="'.$h($lead['title']).'"></label><label class="office-form-wide">Omschrijving<textarea name="description" rows="5" maxlength="10000">'.$h($lead['description']).'</textarea></label></div></fieldset>';
echo '<fieldset><legend>Contactpersoon</legend><div class="office-form-grid"><label>Naam contactpersoon<input name="contact_name" autocomplete="name" maxlength="255" value="'.$h($lead['contact_name']).'"></label><label>E-mailadres<input type="email" name="contact_email" autocomplete="email" maxlength="254" value="'.$h($lead['contact_email']).'"></label></div></fieldset>';
echo '<fieldset><legend>Relatie en opvolging</legend><div class="office-form-grid"><label>Gekoppelde relatie<select name="relation_id"><option value="">Nog geen relatie gekoppeld</option>';
foreach ($relations as $relation) echo '<option value="'.(int)$relation['id'].'"'.((int)($lead['relation_id']??0)===(int)$relation['id']?' selected':'').'>'.$h($relation['display_name']).'</option>';
echo '</select></label><label>Verantwoordelijke voor opvolging<select name="owner_operator_id"><option value="">Niet toegewezen</option>';
foreach ($owners as $owner) echo '<option value="'.(int)$owner['id'].'"'.((string)($lead['owner_operator_id']??'')===(string)$owner['id']?' selected':'').'>'.$h($owner['username']).'</option>';
echo '</select></label></div></fieldset><fieldset><legend>Herkomst</legend><div class="office-form-grid"><label>Specificatie bron<input name="source_detail" maxlength="255" value="'.$h($lead['source_detail']).'"></label><label>Campagne (optioneel)<input name="campaign" maxlength="255" value="'.$h($lead['campaign']).'"></label></div></fieldset>';
echo '<fieldset><legend>Wijziging vastleggen</legend><label>Reden van wijziging *<input name="reason" maxlength="500" required value="'.$h($reason??'').'"><small class="office-form-hint">Deze toelichting wordt samen met de wijziging in de historie bewaard.</small></label></fieldset><div class="office-form-actions"><button type="submit">Wijzigingen opslaan</button><a href="/office-test/crm/aanvragen/detail?id='.$id.'">Annuleren</a></div></form></section></main></body></html>';
