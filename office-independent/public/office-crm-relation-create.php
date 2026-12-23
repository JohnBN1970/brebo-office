<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method=$_SERVER['REQUEST_METHOD']??'GET';
if (!in_array($method,['GET','POST'],true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED')!=='enabled' || getenv('OFFICE_CRM_AUTH_MODE')!=='session_only' || getenv('OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED')!=='enabled') { http_response_code(503); exit('Relatiebeheer niet beschikbaar.'); }
$host=$_SERVER['HTTP_HOST']??'';
if (!is_string(getenv('OFFICE_PUBLIC_HOST')) || !hash_equals(getenv('OFFICE_PUBLIC_HOST'),$host) || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') { http_response_code(403); exit; }
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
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
    $active=$db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if (!$active->fetchColumn()) { http_response_code(403); exit('Geen CRM-toegang.'); }
} catch (Throwable $e) { http_response_code(503); exit('Relatiebeheer tijdelijk niet beschikbaar.'); }
if (getenv('OFFICE_CRM_RELATIONS_WRITE_ENABLED')!=='enabled') { http_response_code(403); exit('Relaties invoeren is niet ingeschakeld.'); }
if (session_status()!==PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_FORM');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_create_csrf'])) $_SESSION['crm_create_csrf']=bin2hex(random_bytes(32));
$errors=[];
$typeService=null; $typeOptions=[]; $typeCode='';
if (getenv('OFFICE_CRM_RELATION_TYPES_SCHEMA_VERIFIED')==='enabled') {
    require_once dirname(__DIR__).'/src/Crm/OfficeCrmRelationTypes.php';
    $typeService=new \Brebo\Office\Crm\OfficeCrmRelationTypes($db);
    $typeOptions=$typeService->options();
}
$values=['relation_kind'=>'company','display_name'=>'','legal_name'=>'','chamber_of_commerce'=>'','vat_number'=>'','email'=>'','phone'=>'','street'=>'','postal_code'=>'','city'=>'','country_code'=>'NL','given_name'=>'','family_name'=>'','contact_email'=>'','contact_phone'=>'','job_title'=>''];
$roles=['supplier'];
$selected=[];
$mailMessageId=null;$mailRecognition=null;
$mailInput=$method==='POST'?($_POST['mail_message_id']??null):($_GET['mail_message_id']??null);
if($mailInput!==null){
    $mailMessageId=filter_var($mailInput,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if(!is_int($mailMessageId)){http_response_code(400);exit('Ongeldige e-mailbron.');}
    try{
        require_once dirname(__DIR__).'/src/Crm/OfficeCrmMailRelationCandidates.php';
        $mailRecognizer=new \Brebo\Office\Crm\OfficeCrmMailRelationCandidates($db);
        $mailRecognition=$mailRecognizer->forMessages([$mailMessageId],(string)$operator->operatorId,static fn(string $id):bool=>true)[$mailMessageId]??null;
        if($mailRecognition===null){http_response_code(403);exit('Zakelijke e-mailbron niet beschikbaar of niet toegestaan.');}
        if(!$mailRecognition['may_create']){
            header('Location: /office-test/email?inspect_mail='.$mailMessageId.'#mailbord',true,303);exit;
        }
        if($method==='GET'){
            $values['display_name']=$mailRecognition['name'];$values['email']=$mailRecognition['address'];$values['country_code']='';
        }
    }catch(Throwable $e){http_response_code(503);exit('E-mailherkenning tijdelijk niet beschikbaar.');}
}
if ($method==='POST') {
    if (!hash_equals((string)$_SESSION['crm_create_csrf'],(string)($_POST['csrf']??''))) { http_response_code(403); exit('Ongeldige formulierbeveiliging.'); }
    if($mailMessageId!==null){
        if(!is_string($_POST['mail_source_hash']??null)||!hash_equals($mailRecognition['source_hash'],$_POST['mail_source_hash'])||($_POST['confirm_mail_identity']??'')!=='1')
            $errors[]='Controleer en bevestig de oorspronkelijke e-mailidentiteit.';
    }
    foreach ($values as $key=>$default) {
        $v=$_POST[$key]??'';
        if (!is_string($v)) { $errors[]='Ongeldige invoer.'; continue; }
        $values[$key]=trim($v);
    }
    $inputRoles=$_POST['roles']??[];
    if (!is_array($inputRoles) || array_diff($inputRoles,$roles)) $errors[]='Ongeldige relatierol.';
    else $selected=array_values(array_unique($inputRoles));
    if (!in_array($values['relation_kind'],['company','person'],true)) $errors[]='Ongeldig relatietype.';
    if ($values['display_name']==='') $errors[]='Naam is verplicht.';
    foreach (['display_name'=>255,'legal_name'=>255,'chamber_of_commerce'=>32,'vat_number'=>48,'email'=>254,'phone'=>48,'street'=>255,'postal_code'=>32,'city'=>128,'country_code'=>2,'given_name'=>128,'family_name'=>128,'contact_email'=>254,'contact_phone'=>48,'job_title'=>128] as $field=>$max) {
        if (mb_strlen($values[$field],'UTF-8')>$max) $errors[]='Veld '.$field.' is te lang.';
    }
    foreach (['email','contact_email'] as $field) if ($values[$field]!=='' && !filter_var($values[$field],FILTER_VALIDATE_EMAIL)) $errors[]='Ongeldig e-mailadres.';
    if (($mailMessageId===null||$values['country_code']!=='')&&!preg_match('/^[A-Z]{2}$/D',$values['country_code'])) $errors[]='Landcode moet twee hoofdletters bevatten.';
    if($mailMessageId!==null&&strtolower($values['email'])!==$mailRecognition['address']&&strtolower($values['contact_email'])!==$mailRecognition['address'])
        $errors[]='Bewaar het bevestigde afzenderadres bij de relatie of contactpersoon, zodat volgende e-mails worden herkend.';
    $hasContact=$values['given_name']!=='' || $values['family_name']!=='' || $values['contact_email']!=='' || $values['contact_phone']!=='';
    if ($hasContact && ($values['given_name']==='' || $values['family_name']==='')) $errors[]='Voor- en achternaam van contactpersoon zijn verplicht.';
    if (!$errors) {
        try {
            $db->beginTransaction();
            if($mailMessageId!==null){
                // Recheck the authorized original and possible existing relations at the write boundary.
                $fresh=$mailRecognizer->forMessages([$mailMessageId],(string)$operator->operatorId,static fn(string $id):bool=>true)[$mailMessageId]??null;
                if($fresh===null||!$fresh['may_create']||!hash_equals($fresh['source_hash'],$_POST['mail_source_hash']))
                    throw new DomainException('Mogelijke bestaande relatie of gewijzigde e-mailbron.');
                $email=strtolower(trim($values['email']));$name=mb_strtolower(trim($values['display_name']));
                $duplicate=$db->prepare("SELECT r.id FROM office_crm_relations r WHERE LOWER(TRIM(r.display_name))=?
                    OR LOWER(TRIM(COALESCE(r.legal_name,'')))=?
                    OR (?<>'' AND (LOWER(TRIM(COALESCE(r.email,'')))=? OR LOWER(TRIM(COALESCE(r.invoice_email,'')))=?
                    OR LOWER(TRIM(COALESCE(r.offer_email,'')))=? OR EXISTS(SELECT 1 FROM office_crm_relation_contacts l JOIN office_crm_contact_people p ON p.id=l.contact_id
                        WHERE l.relation_id=r.id AND LOWER(TRIM(COALESCE(p.email,'')))=?))) LIMIT 1 FOR UPDATE");
                $duplicate->execute([$name,$name,$email,$email,$email,$email,$email]);
                if($duplicate->fetchColumn()!==false)throw new DomainException('Deze relatie bestaat mogelijk al.');
            }
            require_once dirname(__DIR__).'/src/Crm/OfficeCrmRelationWriter.php';
            $id=(new \Brebo\Office\Crm\OfficeCrmRelationWriter($db))->create($values,$selected);
            if ($typeService!==null) $typeService->save($id,(string)($_POST['relation_type']??''));
            if ($hasContact) {
                $stmt=$db->prepare('INSERT INTO office_crm_contact_people (given_name,family_name,email,phone) VALUES (?,?,?,?)');
                $stmt->execute([$values['given_name'],$values['family_name'],$values['contact_email']?:null,$values['contact_phone']?:null]);
                $contactId=(int)$db->lastInsertId();
                $stmt=$db->prepare('INSERT INTO office_crm_relation_contacts (relation_id,contact_id,job_title,is_primary) VALUES (?,?,?,1)');
                $stmt->execute([$id,$contactId,$values['job_title']?:null]);
            }
            $db->commit();
            $_SESSION['crm_create_csrf']=bin2hex(random_bytes(32));
            header('Location: '.($mailMessageId!==null?'/office-test/email?inspect_mail='.$mailMessageId.'#mailbord':'/office-test/crm/relaties?created=1'),true,303); exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            $errors[]=$mailMessageId!==null&&$e instanceof DomainException?'Relatie niet opgeslagen: controleer bestaande CRM-relaties en de e-mailbron.':'Opslaan mislukt. Controleer de invoer of probeer later opnieuw.';
        }
    }
}
// Preserve the selected classification when another field fails validation.
if ($method==='POST' && is_string($_POST['relation_type']??null)) $typeCode=$_POST['relation_type'];
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Nieuwe relatie · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-form-page"><main><p><a href="/office-test/crm/relaties">← Terug naar relaties</a></p><h1>Nieuwe relatie</h1><p class="office-form-intro">Leg vast met wie het werk wordt uitgevoerd. Vul eerst de naam en contactgegevens in; bedrijfsgegevens en een contactpersoon kunnen later worden aangevuld. Velden met * zijn verplicht.</p>';
if ($errors) {
    echo '<div class="office-form-errors" role="alert"><p>Controleer de volgende gegevens:</p><ul>';
    foreach ($errors as $error) echo '<li>'.$h($error).'</li>';
    echo '</ul></div>';
}
$input=static function(string $key,string $label,int $max,string $type='text',string $autocomplete='') use ($h,$values,$mailMessageId): string {
    $required=$key==='display_name'||($key==='country_code'&&$mailMessageId===null);
    return '<label>'.$h($label).($required?' *':'').'<input type="'.$type.'" name="'.$key.'" maxlength="'.$max.'" value="'.$h($values[$key]).'"'.($autocomplete!==''?' autocomplete="'.$autocomplete.'"':'').($required?' required':'').'>'.($key==='country_code'?'<small class="office-form-hint">Twee hoofdletters, bijvoorbeeld NL of BE.</small>':'').'</label>';
};
echo '<section class="office-record-card"><form class="office-dossier-form office-record-form" method="post" action="/office-test/crm/relaties/nieuw"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_create_csrf']).'">';
if($mailMessageId!==null){
    echo '<input type="hidden" name="mail_message_id" value="'.$h($mailMessageId).'"><input type="hidden" name="mail_source_hash" value="'.$h($mailRecognition['source_hash']).'">';
    echo '<fieldset><legend>Herkomst: zakelijke e-mail</legend><p>'.$h($mailRecognition['address']).($mailRecognition['forwarded']?' (oorspronkelijke afzender uit doorgestuurde tekst; onbevestigd)':'').'. Controleer naam, registratievorm en e-mailadres. Onbekende gegevens blijven leeg.</p><label><input type="checkbox" name="confirm_mail_identity" value="1" required> Ik heb de afzender en mogelijke bestaande relaties gecontroleerd.</label><a href="/office-test/email?inspect_mail='.$h($mailMessageId).'#mailbord">Terug naar bericht</a></fieldset>';
}
echo '<fieldset><legend>Relatie</legend><div class="office-form-grid"><label>Registratievorm<select name="relation_kind">';
foreach (['company'=>'Bedrijf / organisatie','person'=>'Particulier'] as $key=>$label) echo '<option value="'.$key.'"'.($values['relation_kind']===$key?' selected':'').'>'.$label.'</option>';
echo '</select></label>'.$input('display_name','Relatienaam',255,'text','section-relation organization');
if ($typeService!==null) {
    echo '<label>Relatietype<select name="relation_type"><option value="">Niet ingevuld</option>';
    foreach ($typeOptions as $code=>$label) echo '<option value="'.$h($code).'"'.($code===$typeCode?' selected':'').'>'.$h($label).'</option>';
    echo '</select></label>';
}
echo '</div></fieldset><fieldset><legend>Contactgegevens</legend><div class="office-form-grid">'.$input('email','Algemeen e-mailadres',254,'email','section-relation email').$input('phone','Telefoon',48,'tel','section-relation tel').'</div></fieldset>';
echo '<fieldset><legend>Adres</legend><div class="office-form-grid">'.$input('street','Straat en huisnummer',255,'text','section-relation street-address').$input('postal_code','Postcode',32,'text','section-relation postal-code').$input('city','Plaats',128,'text','section-relation address-level2').$input('country_code','Landcode',2,'text','section-relation country').'</div></fieldset>';
echo '<fieldset><legend>Bedrijfsgegevens</legend><p class="office-form-hint">Aanvullende gegevens voor een bedrijf of organisatie, indien van toepassing.</p><div class="office-form-grid">'.$input('legal_name','Statutaire naam',255).$input('chamber_of_commerce','KvK-nummer',32).$input('vat_number','Btw-nummer',48).'</div></fieldset>';
echo '<fieldset><legend>Primaire contactpersoon (optioneel)</legend><p class="office-form-hint">Laat dit onderdeel leeg als er nog geen contactpersoon bekend is. Vul bij een contactpersoon zowel de voornaam als de achternaam in.</p><div class="office-form-grid">'.$input('given_name','Voornaam',128,'text','section-contact given-name').$input('family_name','Achternaam',128,'text','section-contact family-name').$input('job_title','Functie',128,'text','section-contact organization-title').$input('contact_email','E-mailadres contactpersoon',254,'email','section-contact email').$input('contact_phone','Telefoon contactpersoon',48,'tel','section-contact tel').'</div></fieldset>';
echo '<fieldset><legend>Leveranciersrol</legend><p class="office-form-hint">Een relatie kan naast klant of geïnteresseerde ook leverancier zijn.</p><label><input type="checkbox" name="roles[]" value="supplier"'.(in_array('supplier',$selected,true)?' checked':'').'> Deze relatie is leverancier</label></fieldset>';
echo '<div class="office-form-actions"><button type="submit">Relatie opslaan</button><a href="/office-test/crm/relaties">Annuleren</a></div></form></section></main></body></html>';
