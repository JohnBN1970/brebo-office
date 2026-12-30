<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled' || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only' || getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')!=='enabled') { http_response_code(503); exit('CRM niet beschikbaar.'); }
$host=$_SERVER['HTTP_HOST']??'';
$allowed=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed)||$allowed===''||!hash_equals($allowed,(string)$host)||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
try {
 foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php','WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) require_once dirname(__DIR__).'/src/Intake/'.$file;
 $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
 $operator=$provider->currentOperator();

    // CC_CRM_REMAINING_ROUTE_GUARD
    if (getenv('OFFICE_BASE_PATH') === '/office-test'
        && $operator !== null) {
        try {
            require_once dirname(__DIR__)
                .'/src/Crm/OfficeCrmScope.php';

            $routeScope = new
                \Brebo\Office\Crm\OfficeCrmScope($db);

            $routeActor = (int)$operator->operatorId;

            if (!$routeScope->allows(
                $routeActor, 'read_all'
            )) {
                http_response_code(403);
                exit('Geen toegang tot dit CRM-onderdeel.');
            }

            if (!$routeScope->allows(
                $routeActor, 'edit'
            ) || !$operator->canEditCrm) {
                http_response_code(403);
                exit('Geen CRM-bewerkrecht.');
            }

        } catch (\Throwable $e) {
            http_response_code(503);
            exit('CRM-autorisatie niet beschikbaar.');
        }
    }

 if ($operator===null) { header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'),true,302); exit; }
 $stmt=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');$stmt->execute([$operator->operatorId]);
 if (!$stmt->fetchColumn()) { http_response_code(403); exit('Geen CRM-toegang.'); }
} catch(Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
if (getenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED')!=='enabled') { http_response_code(403); exit('Relatiebeheer is alleen-lezen.'); }
if (session_status()!==PHP_SESSION_ACTIVE) {
 session_name('BREBO_CRM_FORM');
 session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
 if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_manage_csrf'])) $_SESSION['crm_manage_csrf']=bin2hex(random_bytes(32));
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$rawId=($method==='POST'?($_POST['id']??null):($_GET['id']??null));
if (!is_string($rawId)||!preg_match('/^[1-9][0-9]{0,18}$/D',$rawId)) { http_response_code(400); exit('Ongeldig relatienummer.'); }
$id=filter_var($rawId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!is_int($id)) { http_response_code(400); exit('Ongeldig relatienummer.'); }
$stmt=$db->prepare('SELECT * FROM office_crm_relations WHERE id=? LIMIT 1');$stmt->execute([$id]);$relation=$stmt->fetch(PDO::FETCH_ASSOC);
if (!$relation) { http_response_code(404); exit('Relatie niet gevonden.'); }
require_once dirname(__DIR__).'/src/Crm/OfficeCrmPrintIdentity.php';
$identity=\Brebo\Office\Crm\OfficeCrmPrintIdentity::open($db);
$errors=[];
$typeService=null; $typeOptions=[]; $typeCode='';
if (getenv('OFFICE_CRM_RELATION_TYPES_SCHEMA_VERIFIED')==='enabled') {
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmRelationTypes.php';
    $typeService=new \Brebo\Office\Crm\OfficeCrmRelationTypes($db);
    $typeOptions=$typeService->options();
    $currentType=$typeService->current($id);
    if ($currentType!==null) { $typeCode=$currentType['code']; $typeOptions[$typeCode]=$currentType['label']; }
}
$fields=['display_name'=>255,'legal_name'=>255,'chamber_of_commerce'=>32,'vat_number'=>48,'email'=>254,'invoice_email'=>254,'offer_email'=>254,'billing_street'=>255,'billing_postal_code'=>32,'billing_city'=>128,'billing_country_code'=>2,'phone'=>48,'street'=>255,'postal_code'=>32,'city'=>128,'country_code'=>2];
$labels=['display_name'=>'Relatienaam','legal_name'=>'Statutaire naam','chamber_of_commerce'=>'KvK-nummer','vat_number'=>'Btw-nummer','email'=>'Algemene e-mail','invoice_email'=>'Factuur e-mail','offer_email'=>'Offerte e-mail','billing_street'=>'Factuuradres: straat en huisnummer','billing_postal_code'=>'Factuuradres: postcode','billing_city'=>'Factuuradres: plaats','billing_country_code'=>'Factuuradres: landcode','phone'=>'Telefoon','street'=>'Straat en huisnummer','postal_code'=>'Postcode','city'=>'Plaats','country_code'=>'Landcode'];
$roles=['supplier'=>'Leverancier'];
$stmt=$db->prepare('SELECT role_code FROM office_crm_relation_roles WHERE relation_id=?');$stmt->execute([$id]);$selected=$stmt->fetchAll(PDO::FETCH_COLUMN);
if ($method==='POST') {
 $token=$_POST['csrf']??'';
 if (!is_string($token)||!hash_equals((string)$_SESSION['crm_manage_csrf'],$token)) { http_response_code(403); exit('Ongeldige formulierbeveiliging.'); }
 $action=$_POST['action']??'';
 if (in_array($action,['issuer','clear_logo','logo'],true)) {
  if (!$identity || !$identity->admin((int)$operator->operatorId)) { http_response_code(403); exit('Geen beheerrecht.'); }
  try {
   $identity->change((int)$operator->operatorId,$id,$action,$_FILES['logo']??[]);
   $_SESSION['crm_manage_csrf']=bin2hex(random_bytes(32));
   header('Location: /office-test/crm/relaties/detail?id='.$id,true,303);exit;
  } catch(Throwable $e) {
   http_response_code(422);
   exit('Wijziging mislukt. Controleer de actieve organisatie, de privéopslag en het logo (PNG of JPG tot 75 kB en 2400 × 1200 pixels).');
  }
 }
 if (!is_string($action)||!in_array($action,['save','archive','restore','delete'],true)) { http_response_code(400); exit('Ongeldige actie.'); }
 if ($action==='save') {
  foreach ($fields as $key=>$max) {
   $value=$_POST[$key]??'';
   if (!is_string($value)||mb_strlen(trim($value),'UTF-8')>$max) { $errors[]='Ongeldige invoer bij '.$labels[$key]; continue; }
   $relation[$key]=trim($value);
  }
  $kind=$_POST['relation_kind']??'';
  if (!is_string($kind)||!in_array($kind,['company','person'],true)) $errors[]='Ongeldig relatietype.';
  else $relation['relation_kind']=$kind;
  $active=$_POST['active']??null;
  if ($active!==null&&$active!=='1') $errors[]='Ongeldige status.';
  $relation['status']=$active==='1'?'active':'inactive';
  $postedRoles=$_POST['roles']??[];
  if (!is_array($postedRoles)||array_filter($postedRoles,static fn($v)=>!is_string($v))||array_diff($postedRoles,array_keys($roles))) $errors[]='Ongeldige rollen.';
  else $selected=array_values(array_unique($postedRoles));
  if (($relation['display_name']??'')==='') $errors[]='Relatienaam is verplicht.';
  foreach(['email','invoice_email','offer_email'] as $emailField)if(($relation[$emailField]??'')!==''&&(!filter_var($relation[$emailField],FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$relation[$emailField])))$errors[]='Ongeldig e-mailadres bij '.$labels[$emailField];
  $relation['billing_country_code']=strtoupper((string)($relation['billing_country_code']??''));
  if($relation['billing_country_code']!==''&&!preg_match('/^[A-Z]{2}$/D',$relation['billing_country_code']))$errors[]='Factuuradres: landcode moet twee hoofdletters zijn.';
  $relation['country_code']=strtoupper((string)($relation['country_code']??''));
  if (!preg_match('/^[A-Z]{2}$/D',(string)$relation['country_code'])) $errors[]='Landcode moet twee hoofdletters zijn.';
  if ($relation['status']==='archived') $errors[]='Gearchiveerde relatie eerst herstellen.';
 }
 if ($action==='delete'&&($_POST['confirm_delete']??'')!=='DELETE') $errors[]='Bevestig verwijderen met DELETE.';
 if (!$errors) {
  try {
   $db->beginTransaction();
   $lock=$db->prepare('SELECT status,relation_kind FROM office_crm_relations WHERE id=? FOR UPDATE');$lock->execute([$id]);$lockedRelation=$lock->fetch(PDO::FETCH_ASSOC);$current=$lockedRelation['status']??false;
   if ($current===false) throw new RuntimeException('Relatie bestaat niet meer.');
   if ($action==='save') {
    if ($current==='archived') throw new RuntimeException('Herstel de relatie eerst.');
    $cols=array_merge(['relation_kind'],array_keys($fields),['status']);
    $updates=implode(',',array_map(static fn($c)=>$c.'=?',$cols));
    $stmt=$db->prepare('UPDATE office_crm_relations SET '.$updates.' WHERE id=?');
    $stmt->execute([...array_map(static fn($c)=>$relation[$c]!==''?$relation[$c]:null,$cols),$id]);
    $db->prepare('DELETE FROM office_crm_relation_roles WHERE relation_id=? AND role_code=\'supplier\'')->execute([$id]);
    $insert=$db->prepare('INSERT INTO office_crm_relation_roles(relation_id,role_code) VALUES(?,?)');
    foreach ($selected as $role) $insert->execute([$id,$role]);
    if ($typeService!==null) $typeService->save($id,(string)($_POST['relation_type']??$typeCode));
    } elseif ($action==='archive') {
    // Private customers require verified completion and payment evidence.
    // Until the authoritative lifecycle service is connected, fail closed.
    $customer=$db->prepare("SELECT 1 FROM office_crm_relation_roles WHERE relation_id=? AND role_code='customer' LIMIT 1");
    $customer->execute([$id]);
    if ($lockedRelation['relation_kind']==='person' && $customer->fetchColumn()) {
     throw new RuntimeException('Particuliere klant kan pas worden gearchiveerd na controle van projectafronding en volledige betaling.');
    }
    $db->prepare("UPDATE office_crm_relations SET status='archived' WHERE id=?")->execute([$id]);
   } elseif ($action==='restore') {
    $db->prepare("UPDATE office_crm_relations SET status='inactive' WHERE id=? AND status='archived'")->execute([$id]);
   } else {
    // Fail closed: physical deletion only when NO other table references this relation.
    $deps=$db->prepare("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='office_crm_relations' AND REFERENCED_COLUMN_NAME='id'");
    $deps->execute();
    foreach ($deps->fetchAll(PDO::FETCH_ASSOC) as $dep) {
     $table=(string)$dep['TABLE_NAME'];$column=(string)$dep['COLUMN_NAME'];
     if (!preg_match('/^[a-zA-Z0-9_]+$/D',$table)||!preg_match('/^[a-zA-Z0-9_]+$/D',$column)) throw new RuntimeException('Verwijderen geblokkeerd.');
     $check=$db->prepare('SELECT 1 FROM `'.$table.'` WHERE `'.$column.'`=? LIMIT 1');$check->execute([$id]);
     if ($check->fetchColumn()) throw new RuntimeException('Deze relatie heeft gekoppelde gegevens. Archiveer de relatie in plaats van verwijderen.');
    }
    // No hard delete while integrations may reference relation IDs without foreign keys.
    throw new RuntimeException('Definitief verwijderen is geblokkeerd totdat alle externe koppelingen gecontroleerd kunnen worden. Gebruik Archiveren.');
   }
   $db->commit();
   $_SESSION['crm_manage_csrf']=bin2hex(random_bytes(32));
   header('Location: /office-test/crm/relaties?status=all&updated=1',true,303);exit;
  } catch(Throwable $e) {
   if ($db->inTransaction()) $db->rollBack();
   $errors[]=$e instanceof RuntimeException?$e->getMessage():'Wijziging niet opgeslagen.';
  }
 }
}
// Keep the submitted classification visible after a validation error.
if ($method==='POST' && ($_POST['action']??'')==='save' && is_string($_POST['relation_type']??null)) $typeCode=$_POST['relation_type'];
header('Content-Type: text/html; charset=utf-8');
$statusLabel=['active'=>'Actief','inactive'=>'Inactief','archived'=>'Gearchiveerd'][$relation['status']]??$relation['status'];
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Relatie bewerken · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-form-page"><main><p><a href="/office-test/crm/relaties/detail?id='.$id.'">← Terug naar relatiedossier</a></p><h1>Relatie bewerken</h1><p class="office-form-intro">'.$h($relation['display_name']).' · '.$h($statusLabel).'. Velden met * zijn verplicht.</p>';
if ($errors) {
    echo '<div class="office-form-errors" role="alert"><p>De wijziging is niet opgeslagen:</p><ul>';
    foreach ($errors as $error) echo '<li>'.$h($error).'</li>';
    echo '</ul></div>';
}
if ($relation['status']==='active' && $relation['relation_kind']==='company' && getenv('OFFICE_BASE_PATH')==='/office-test') {
    if (!$identity) echo '<p>Privéopslag voor CRM-logo’s is niet beschikbaar.</p>';
    elseif ($identity->admin((int)$operator->operatorId)) {
        $logo=$identity->logo($id);
        $own=$identity->issuerId()===$id;
        echo '<details class="office-form-optional"><summary>Logo en afzender voor calculaties'.($own?' · Eigen organisatie':'').'</summary>';
        echo '<form method="post" enctype="multipart/form-data" class="office-record-form"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_manage_csrf']).'">';
        if ($logo!=='') echo '<p><img width="150" alt="Relatielogo" src="'.$h($logo).'"></p><button name="action" value="clear_logo">Logo verwijderen</button>';
        echo '<label>Relatielogo (PNG of JPG tot 75 kB en 2400 × 1200 pixels)<input type="file" name="logo" accept="image/png,image/jpeg"></label><button name="action" value="logo">Logo opslaan</button>';
        if (!$own) echo '<p>Deze keuze vervangt de afzender voor alle BouwCalc-uitdraaien in Office-test.</p><button name="action" value="issuer">Als eigen organisatie instellen</button>';
        echo '</form></details>';
    }
}
$renderFields=static function(array $keys) use ($h,$fields,$labels,$relation): string {
    $html='';
    $autocomplete=['email'=>'section-relation email','phone'=>'section-relation tel','street'=>'section-relation street-address','postal_code'=>'section-relation postal-code','city'=>'section-relation address-level2','country_code'=>'section-relation country','billing_street'=>'section-billing street-address','billing_postal_code'=>'section-billing postal-code','billing_city'=>'section-billing address-level2','billing_country_code'=>'section-billing country'];
    foreach ($keys as $key) {
        $type=in_array($key,['email','invoice_email','offer_email'],true)?'email':($key==='phone'?'tel':'text');
        $required=in_array($key,['display_name','country_code'],true);
        $html.='<label>'.$h($labels[$key]).($required?' *':'').'<input type="'.$type.'" name="'.$key.'" maxlength="'.$fields[$key].'" value="'.$h($relation[$key]??'').'"'.(isset($autocomplete[$key])?' autocomplete="'.$autocomplete[$key].'"':'').($required?' required':'').'>';
        if (in_array($key,['country_code','billing_country_code'],true)) $html.='<small class="office-form-hint">Twee letters, bijvoorbeeld NL of BE.</small>';
        $html.='</label>';
    }
    return $html;
};
if ($relation['status']!=='archived') {
    echo '<section class="office-record-card"><form class="office-dossier-form office-record-form" method="post"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_manage_csrf']).'"><input type="hidden" name="action" value="save"><fieldset><legend>Relatie</legend><div class="office-form-grid"><label>Registratievorm<select name="relation_kind">';
    foreach (['company'=>'Bedrijf / organisatie','person'=>'Particulier'] as $value=>$label) echo '<option value="'.$value.'"'.($relation['relation_kind']===$value?' selected':'').'>'.$label.'</option>';
    echo '</select></label>'.$renderFields(['display_name']);
    if ($typeService!==null) {
        echo '<label>Relatietype<select name="relation_type"><option value="">Niet ingevuld</option>';
        foreach ($typeOptions as $code=>$label) echo '<option value="'.$h($code).'"'.($code===$typeCode?' selected':'').'>'.$h($label).'</option>';
        echo '</select></label>';
    }
    echo '</div></fieldset><fieldset><legend>Contactgegevens</legend><div class="office-form-grid">'.$renderFields(['email','phone']).'</div></fieldset>';
    echo '<fieldset><legend>Adres</legend><div class="office-form-grid">'.$renderFields(['street','postal_code','city','country_code']).'</div></fieldset>';
    echo '<fieldset><legend>Bedrijfsgegevens</legend><p class="office-form-hint">Aanvullende gegevens voor een bedrijf of organisatie, indien van toepassing.</p><div class="office-form-grid">'.$renderFields(['legal_name','chamber_of_commerce','vat_number']).'</div></fieldset>';
    echo '<fieldset><legend>Facturatie en offertes</legend><p class="office-form-hint">Leg hier de e-mailadressen voor facturen en offertes vast. Vul een afwijkend factuuradres volledig in, inclusief landcode.</p><div class="office-form-grid">'.$renderFields(['invoice_email','offer_email','billing_street','billing_postal_code','billing_city','billing_country_code']).'</div></fieldset>';
    echo '<fieldset><legend>Rol en status</legend><div class="office-form-grid"><label><input type="checkbox" name="active" value="1"'.($relation['status']==='active'?' checked':'').'> Actieve relatie</label>';
    foreach ($roles as $key=>$label) echo '<label><input type="checkbox" name="roles[]" value="'.$key.'"'.(in_array($key,$selected,true)?' checked':'').'> '.$h($label).'</label>';
    echo '</div></fieldset><div class="office-form-actions"><button type="submit">Wijzigingen opslaan</button><a href="/office-test/crm/relaties/detail?id='.$id.'">Annuleren</a></div></form></section>';
}
$managementAction=$method==='POST'?($_POST['action']??''):($_GET['action']??'');
echo '<details class="office-record-card office-form-optional"'.($relation['status']==='archived'||in_array($managementAction,['archive','restore','delete'],true)?' open':'').'><summary>Archiveren en herstellen</summary>';
foreach (['archive'=>'Archiveren','restore'=>'Herstellen'] as $action=>$label) {
    if (($action==='archive'&&$relation['status']==='archived')||($action==='restore'&&$relation['status']!=='archived')) continue;
    echo '<form class="office-record-form" method="post"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_manage_csrf']).'"><input type="hidden" name="action" value="'.$action.'"><div class="office-form-actions"><button type="submit">'.$label.'</button></div></form>';
}
echo '<details class="office-form-optional"'.($managementAction==='delete'?' open':'').'><summary>Verwijderen controleren</summary><p class="office-form-hint">Definitief verwijderen is beveiligd tegen verlies van gekoppelde gegevens.</p><form class="office-record-form" method="post"><input type="hidden" name="id" value="'.$id.'"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_manage_csrf']).'"><input type="hidden" name="action" value="delete"><label>Typ DELETE om verwijdering te controleren<input name="confirm_delete" autocomplete="off"></label><div class="office-form-actions"><button class="danger" type="submit">Verwijderen controleren</button></div></form></details></details></main></body></html>';
