<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); http_response_code(405); exit; }
if (getenv('OFFICE_TEST_CRM_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only'
    || getenv('OFFICE_CRM_SESSION_MODE') !== 'enabled'
    || getenv('OFFICE_LOGIN_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(503); exit('Leadregistratie niet beschikbaar.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, (string)$host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') { http_response_code(403); exit; }
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
              'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();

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

    if ($operator === null) {
        header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302); exit;
    }
    $active = $db->prepare('SELECT 1 FROM office_operator_accounts WHERE id=? AND active=1 LIMIT 1');
    $active->execute([$operator->operatorId]);
    if (!$active->fetchColumn()) { http_response_code(403); exit('Geen CRM-toegang.'); }
    $buildingReady=getenv('OFFICE_BASE_PATH')==='/office-test' && getenv('OFFICE_CRM_LEAD_BUILDINGS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled';
    $buildings=[]; $canCreateBuilding=false;
    if ($buildingReady) {
        $p=$db->prepare('SELECT can_edit_crm FROM office_operator_accounts WHERE id=? AND active=1');
        $p->execute([$operator->operatorId]);
        $buildingReady=(int)$p->fetchColumn()===1;
    }
    if ($buildingReady) {
        $q=$db->prepare("SELECT b.id,b.building_name FROM office_buildings b WHERE b.active=1 AND (EXISTS (SELECT 1 FROM office_building_register_grants g WHERE g.building_id=b.id AND g.operator_id=?) OR EXISTS (SELECT 1 FROM office_project_buildings pb JOIN office_project_memberships m ON m.project_id=pb.project_id WHERE pb.building_id=b.id AND m.operator_id=? AND m.permission IN ('read','manage'))) ORDER BY b.building_name,b.id");
        $q->execute([$operator->operatorId,$operator->operatorId]);
        $buildings=$q->fetchAll(PDO::FETCH_ASSOC);
        $canCreateBuilding=getenv('OFFICE_BUILDING_CREATE_ENABLED')==='enabled';
        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateService.php';
        require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingCreateForm.php';
    }
    $sources = $db->query('SELECT id,code,label FROM office_crm_lead_sources WHERE active=1 ORDER BY label')
        ->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_LEAD_FORM');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit('Formuliersessie niet beschikbaar.'); }
}
if (!isset($_SESSION['crm_lead_csrf'])) $_SESSION['crm_lead_csrf'] = bin2hex(random_bytes(32));
$h = static fn(mixed $v): string => htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$error = ''; $buildingIds=[]; $newBuilding=[];
$values = ['source_id'=>'','title'=>'','source_detail'=>'','campaign'=>'','contact_name'=>'','contact_email'=>'','description'=>''];
if ($method === 'GET') {
    $campaignPrefill = $_GET['campagne'] ?? '';
    $sourcePrefill = $_GET['bron'] ?? '';
    if (!is_string($campaignPrefill) || !mb_check_encoding($campaignPrefill,'UTF-8')
        || mb_strlen($campaignPrefill,'UTF-8') > 255 || preg_match('/[\x00-\x1F\x7F]/',$campaignPrefill)
        || !is_string($sourcePrefill) || strlen($sourcePrefill) > 64
        || ($sourcePrefill !== '' && !preg_match('/^[a-z0-9_-]+$/D',$sourcePrefill))) {
        http_response_code(400); exit('Ongeldige campagne of bron.');
    }
    $values['campaign'] = $campaignPrefill;
    if ($sourcePrefill !== '') {
        foreach ($sources as $source) {
            if ($source['code'] === $sourcePrefill) $values['source_id'] = (string)$source['id'];
        }
        if ($values['source_id'] === '') { http_response_code(400); exit('Kies een actieve herkomstbron.'); }
    }
}
if ($method === 'POST') {
    if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') !== 'enabled') {
        http_response_code(403); exit('Leadregistratie schrijven niet ingeschakeld.');
    }
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['crm_lead_csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    foreach ($values as $key => $_) $values[$key] = is_string($_POST[$key] ?? null) ? ($key === 'campaign' ? $_POST[$key] : trim($_POST[$key])) : '';
    $sourceId = filter_var($values['source_id'], FILTER_VALIDATE_INT) ?: 0;
    $validSource = false;
    foreach ($sources as $source) if ((int)$source['id'] === $sourceId) $validSource = true;
    $raw=$_POST['building_ids']??[];
    $validBuildings=is_array($raw);
    $allowedIds=array_map('intval',array_column($buildings,'id'));
    foreach (is_array($raw)?$raw:[] as $v) {
        $id=is_scalar($v)?filter_var($v,FILTER_VALIDATE_INT):false;
        if (!$buildingReady || $id===false || !in_array($id,$allowedIds,true)) {$validBuildings=false;continue;}
        $buildingIds[]=$id;
    }
    $buildingIds=array_values(array_unique($buildingIds));
    if (in_array(($_POST['building_action']??null),['create','search_pdok'],true)) {
        if (!$canCreateBuilding) {http_response_code(403);exit;}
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
            if ($newBuilding['pdok_results']===[]) $error='Geen BAG-adressen gevonden.';
        } catch (Throwable $e) {$error='PDOK zoeken mislukt. Controleer het adres of probeer opnieuw.';}
    } else
        if (!$validBuildings) $error='Kies geldige gebouwen.';
        else try {
            $id=(new \Brebo\Office\Buildings\OfficeBuildingCreateService($db))->createForOperator($newBuilding,(int)$operator->operatorId,static fn():bool=>$canCreateBuilding);
            $buildings[]=['id'=>$id,'building_name'=>trim($newBuilding['building_name'])];
            $buildingIds[]=(int)$id;
            $newBuilding=[];
            $_SESSION['crm_lead_csrf']=bin2hex(random_bytes(32));
        } catch (DomainException $e) {$error=$e->getMessage()==='building_address_candidate_exists'?'Dit adres bestaat mogelijk al.':'Ongeldige gebouwgegevens.';}
        catch (Throwable $e) {$error='Gebouw aanmaken mislukt.';}
    } elseif (!$validBuildings) {$error='Kies geldige gebouwen.';}
    elseif (!$validSource || $values['title'] === '' || mb_strlen($values['title'],'UTF-8') > 255
        || mb_strlen($values['source_detail'],'UTF-8') > 255
        || !mb_check_encoding($values['campaign'],'UTF-8') || mb_strlen($values['campaign'],'UTF-8') > 255
        || preg_match('/[\x00-\x1F\x7F]/',$values['campaign'])
        || mb_strlen($values['contact_name'],'UTF-8') > 255
        || mb_strlen($values['description'],'UTF-8') > 10000
        || ($values['contact_email'] !== '' && (!filter_var($values['contact_email'],FILTER_VALIDATE_EMAIL)
            || strlen($values['contact_email']) > 254))) {
        $error = 'Controleer de verplichte bron, titel en overige invoervelden.';
    } else {
        try {
            // Match only an exact CRM email. Ambiguous identities require manual review.
            $matches = [];
            if ($values['contact_email'] !== '') {
                $match = $db->prepare("SELECT id,display_name FROM office_crm_relations
                    WHERE status='active' AND LOWER(email)=LOWER(?) LIMIT 2");
                $match->execute([$values['contact_email']]);
                $matches = $match->fetchAll(PDO::FETCH_ASSOC);
            }
            if (count($matches) > 1) {
                $error = 'Meerdere relaties gevonden. Controleer de klant handmatig via Relaties.';
            } elseif (count($matches) === 1) {
                $error = 'Bestaande relatie gevonden: '.$matches[0]['display_name'].'. Maak hiervoor rechtstreeks een deal aan via Relaties.';
            }
            if ($error !== '') {
                // Existing customer must not be recorded as a new lead.
                throw new \DomainException($error);
            }
            $db->beginTransaction();
            $insert = $db->prepare("INSERT INTO office_crm_leads
                (source_id,title,source_detail,campaign,contact_name,contact_email,description,stage,status)
                VALUES (?,?,?,?,?,?,?,'new','active')");
            $insert->execute([$sourceId,$values['title'],$values['source_detail'] ?: null,
                $values['campaign'] === '' ? null : $values['campaign'],$values['contact_name'] ?: null,
                $values['contact_email'] ?: null,$values['description'] ?: null]);
            $leadId = (int)$db->lastInsertId();
            if ($buildingIds!==[]) {
                $link=$db->prepare('INSERT INTO office_crm_lead_buildings (lead_id,building_id) VALUES (?,?)');
                if (getenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED')==='enabled' && getenv('OFFICE_BASE_PATH')==='/office-test') {
                    if (getenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED')!=='enabled') throw new DomainException('building_audit_unavailable');
                    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAudit.php';
                    $audit=new \Brebo\Office\Buildings\OfficeBuildingAudit($db);
                }
                foreach ($buildingIds as $buildingId) {
                    $link->execute([$leadId,$buildingId]);
                    if (isset($audit)) $audit->record((int)$buildingId,(int)$operator->operatorId,'linked','lead',(int)$leadId,['linked'=>false],['linked'=>true]);
                }
            }
            $event = $db->prepare("INSERT INTO office_crm_lead_events (lead_id,actor_operator_id,event_type,new_stage)
                VALUES (?,?,'created','new')");
            $event->execute([$leadId,(string)$operator->operatorId]);
            $db->commit();
            $_SESSION['crm_lead_csrf'] = bin2hex(random_bytes(32));
            header('Location: /office-test/crm/aanvragen/detail?id='.$leadId, true, 303); exit;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            if (!$e instanceof \DomainException) $error = 'Lead opslaan mislukt.';
        }
    }
}
header('Content-Type: text/html; charset=utf-8');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Nieuwe lead · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-form-page"><main><p><a href="/office-test/crm/aanvragen">← Terug naar leads</a></p><h1>Nieuwe lead</h1><p class="office-form-intro">Beschrijf de aanvraag, leg de contactpersoon vast en koppel het gebouw zodra dit bekend is. Velden met * zijn verplicht.</p>';
if ($error !== '') echo '<div class="office-form-errors" role="alert">'.$h($error).'</div>';
echo '<section class="office-record-card"><form class="office-dossier-form office-record-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['crm_lead_csrf']).'"><fieldset><legend>Aanvraag</legend><div class="office-form-grid"><label class="office-form-wide">Onderwerp van de aanvraag *<input name="title" maxlength="255" required value="'.$h($values['title']).'"></label><label class="office-form-wide">Omschrijving<textarea name="description" rows="5" maxlength="10000">'.$h($values['description']).'</textarea></label></div></fieldset>';
echo '<fieldset><legend>Contactpersoon</legend><div class="office-form-grid"><label>Naam contactpersoon<input name="contact_name" autocomplete="name" maxlength="255" value="'.$h($values['contact_name']).'"></label><label>E-mailadres<input type="email" name="contact_email" autocomplete="email" maxlength="254" value="'.$h($values['contact_email']).'"></label></div></fieldset>';
if ($buildingReady) {
    echo '<fieldset><legend>Gebouwen</legend><p class="office-form-hint">Koppel bestaande gebouwen aan de aanvraag. Deze koppeling wordt bij het omzetten naar een Deal overgenomen.</p>';
    if ($buildings) {
        echo '<label>Bestaande gebouwen<select name="building_ids[]" multiple size="5" aria-describedby="lead-building-help">';
        foreach ($buildings as $b) echo '<option value="'.(int)$b['id'].'"'.(in_array((int)$b['id'],$buildingIds,true)?' selected':'').'>'.$h($b['building_name']).'</option>';
        echo '</select></label><p class="office-form-hint" id="lead-building-help">Meerdere gebouwen selecteren: houd Ctrl (Windows) of Cmd (Mac) ingedrukt.</p>';
    } else echo '<p class="office-form-hint">Er zijn nog geen toegankelijke gebouwen om te kiezen.</p>';
    if ($canCreateBuilding) echo '<details class="office-form-optional"'.($newBuilding!==[]?' open':'').'><summary>Nieuw gebouw toevoegen</summary>'.\Brebo\Office\Buildings\OfficeBuildingCreateForm::render($newBuilding).'</details>';
    echo '</fieldset>';
}
echo '<fieldset><legend>Herkomst</legend><div class="office-form-grid"><label>Herkomstbron *<select name="source_id" required><option value="">Kies een bron</option>';
foreach ($sources as $source) echo '<option value="'.(int)$source['id'].'"'.((string)$source['id'] === $values['source_id'] ? ' selected' : '').'>'.$h($source['label']).'</option>';
echo '</select></label><label>Specificatie bron<input name="source_detail" maxlength="255" value="'.$h($values['source_detail']).'"></label><label>Campagne (optioneel)<input name="campaign" maxlength="255" value="'.$h($values['campaign']).'"></label></div></fieldset><div class="office-form-actions">';
if (getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') === 'enabled') echo '<button type="submit">Lead registreren</button>';
else echo '<p>Registratie is nog niet vrijgegeven.</p>';
echo '<a href="/office-test/crm/aanvragen">Annuleren</a></div></form></section></main></body></html>';
