<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET','POST'], true)) {
    header('Allow: GET, POST'); http_response_code(405); exit;
}
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_TEST_CRM_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only'
    || getenv('OFFICE_CRM_SESSION_MODE') !== 'enabled'
    || getenv('OFFICE_LOGIN_ENABLED') !== 'enabled'
    || getenv('OFFICE_CRM_LEADS_SCHEMA_VERIFIED') !== 'enabled'
    || getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') !== 'enabled'
    || getenv('OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED') !== 'enabled') {
    http_response_code(503); exit('Intake-leadkoppeling niet vrijgegeven.');
}
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$allowed = getenv('OFFICE_PUBLIC_HOST');
if (!is_string($allowed) || $allowed === '' || !hash_equals($allowed, $host)
    || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403); exit;
}
try {
    foreach (['OfficeMount.php','WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    }
    require_once dirname(__DIR__).'/src/Crm/OfficeVerifiedIntakeLeadLink.php';
    require_once dirname(__DIR__).'/src/Crm/OfficeAuthorizedIntakeLeadLink.php';
    require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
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
    $operator->requireCrmEdit();
} catch (\DomainException $e) { http_response_code(403); exit('Geen CRM-bewerkrecht.'); }
catch (\Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
$contextIds = ['intake_id'=>null,'lead_id'=>null];
foreach ($contextIds as $key => $_) {
    if (!array_key_exists($key,$_GET)) continue;
    $value = $_GET[$key];
    if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,17}$/D',$value)) {
        http_response_code(400); exit('Ongeldig intake- of leadnummer.');
    }
    $contextIds[$key] = (int)$value;
}
$contextLead = null;
$contextIntake = null;
try {
    if ($contextIds['lead_id'] !== null) {
        $candidate = $db->prepare("SELECT id,title FROM office_crm_leads WHERE id=? AND status='active' AND converted_opportunity_id IS NULL");
        $candidate->execute([$contextIds['lead_id']]);
        $contextLead = $candidate->fetch(PDO::FETCH_ASSOC);
        if (!$contextLead) { http_response_code(404); exit('Actieve lead niet gevonden.'); }
    }
    if ($contextIds['intake_id'] !== null) {
        $candidate = $db->prepare('SELECT id,source,source_request_id FROM office_intake_requests WHERE id=?');
        $candidate->execute([$contextIds['intake_id']]);
        $contextIntake = $candidate->fetch(PDO::FETCH_ASSOC);
        if (!$contextIntake) { http_response_code(404); exit('Bronaanvraag niet gevonden.'); }
    }
} catch (Throwable $e) { http_response_code(503); exit('Intakegegevens tijdelijk niet beschikbaar.'); }
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_INTAKE_LINK');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit; }
}
if (!isset($_SESSION['intake_lead_link_csrf'])) $_SESSION['intake_lead_link_csrf']=bin2hex(random_bytes(32));
$error='';
$values = [
    'intake_id'=>$contextIds['intake_id'] === null ? '' : (string)$contextIds['intake_id'],
    'lead_id'=>$contextIds['lead_id'] === null ? '' : (string)$contextIds['lead_id'],
];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['intake_lead_link_csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    foreach ($values as $key => $_) $values[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
    $intakeId=filter_var($values['intake_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $leadId=filter_var($values['lead_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!is_int($intakeId) || !is_int($leadId) || ($_POST['identity_verified'] ?? '') !== 'yes'
        || ($contextIds['lead_id'] !== null && $contextIds['lead_id'] !== $leadId)
        || ($contextIds['intake_id'] !== null && $contextIds['intake_id'] !== $intakeId)) {
        http_response_code(400); $error='Controleer de intake, lead en identiteit.';
        foreach ($contextIds as $key => $contextId) if ($contextId !== null) $values[$key] = (string)$contextId;
    } else {
        try {
            (new \Brebo\Office\Crm\OfficeAuthorizedIntakeLeadLink($db))->link($operator,$intakeId,$leadId,true);
            $_SESSION['intake_lead_link_csrf']=bin2hex(random_bytes(32));
            header('Location: /office-test/crm/aanvragen/detail?id='.$leadId, true, 303); exit;
        } catch (\DomainException $e) {
            http_response_code(409); $error='Koppeling geweigerd: controleer rechten, relatie en bestaande koppelingen.';
        } catch (\Throwable $e) {
            http_response_code(503); $error='Koppeling tijdelijk niet beschikbaar.';
        }
    }
}
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
header('Content-Type: text/html; charset=utf-8');
$returnUrl = '/office-test/crm/aanvragen'.($contextLead ? '/detail?id='.(int)$contextLead['id'] : '');
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Intake koppelen aan lead · CompanyControl</title><link rel="stylesheet" href="/office-test/assets/office-forms.css"></head><body class="office-form-page"><main><p><a href="'.$h($returnUrl).'">← '.($contextLead ? 'Terug naar lead' : 'Terug naar leads').'</a>';
if (\Brebo\Office\Marketing\OfficeMarketingAvailability::enabled()) echo ' · <a href="/office-test/marketing">Marketingresultaten</a>';
echo '</p><h1>Intake koppelen aan bestaande lead</h1><p class="office-form-intro">Controleer de bronaanvraag en de bijbehorende lead voordat je ze koppelt.</p>';
if ($error !== '') echo '<p class="office-form-errors" role="alert">'.$h($error).'</p>';
echo '<section class="office-record-card"><form class="office-dossier-form office-record-form" method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['intake_lead_link_csrf']).'"><fieldset><legend>Bronaanvraag en lead</legend><div class="office-form-grid"><label>Intakenummer *<input type="number" min="1" name="intake_id" value="'.$h($values['intake_id']).'"'.($contextIds['intake_id'] !== null ? ' readonly' : '').' required>';
if ($contextIntake) echo '<span class="office-form-hint">'.$h($contextIntake['source']).' · '.$h($contextIntake['source_request_id']).'</span>';
echo '</label><label>Leadnummer *<input type="number" min="1" name="lead_id" value="'.$h($values['lead_id']).'"'.($contextIds['lead_id'] !== null ? ' readonly' : '').' required>';
if ($contextLead) echo '<span class="office-form-hint">'.$h($contextLead['title']).'</span>';
echo '</label></div></fieldset><label><input type="checkbox" name="identity_verified" value="yes" required> Ik heb de identiteit en klantrelatie gecontroleerd.</label><div class="office-form-actions"><button type="submit">Gecontroleerd koppelen</button><a href="'.$h($returnUrl).'">Annuleren</a></div></form></section></main></body></html>';
