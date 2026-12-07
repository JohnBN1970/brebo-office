<?php
declare(strict_types=1);
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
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
    $db = new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '', getenv('OFFICE_INTAKE_DB_USER') ?: '',
        getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db), $_COOKIE, time());
    $operator = $provider->currentOperator();
    if ($operator === null) {
        header('Location: '.\Brebo\Office\Intake\OfficeMount::route('inloggen'), true, 302); exit;
    }
    $operator->requireCrmEdit();
} catch (\DomainException $e) { http_response_code(403); exit('Geen CRM-bewerkrecht.'); }
catch (\Throwable $e) { http_response_code(503); exit('CRM tijdelijk niet beschikbaar.'); }
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('BREBO_CRM_INTAKE_LINK');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/office-test/crm','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) { http_response_code(503); exit; }
}
if (!isset($_SESSION['intake_lead_link_csrf'])) $_SESSION['intake_lead_link_csrf']=bin2hex(random_bytes(32));
$error='';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['intake_lead_link_csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Ongeldige formulierbeveiliging.');
    }
    $intakeId=filter_var($_POST['intake_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $leadId=filter_var($_POST['lead_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!is_int($intakeId) || !is_int($leadId) || ($_POST['identity_verified'] ?? '') !== 'yes') {
        http_response_code(400); $error='Controleer de intake, lead en identiteit.';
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
echo '<!doctype html><html lang="nl"><head><meta charset="utf-8"><title>Intake koppelen aan lead</title><style>body{font:16px system-ui,sans-serif;background:#f4f6f9;color:#19293a}main{max-width:640px;margin:32px auto;padding:24px;background:white;border-radius:12px}label{display:block;margin:16px 0}input{padding:10px}button{padding:12px 20px}</style></head><body><main><h1>Intake koppelen aan bestaande lead</h1><p>Controleer handmatig dat de intake en de lead bij dezelfde klant horen. Er wordt geen nieuwe lead aangemaakt.</p>';
if ($error !== '') echo '<p role="alert">'.$h($error).'</p>';
echo '<form method="post"><input type="hidden" name="csrf" value="'.$h($_SESSION['intake_lead_link_csrf']).'"><label>Intakenummer <input type="number" min="1" name="intake_id" required></label><label>Leadnummer <input type="number" min="1" name="lead_id" required></label><label><input type="checkbox" name="identity_verified" value="yes" required> Ik heb de identiteit en klantrelatie gecontroleerd.</label><button type="submit">Gecontroleerd koppelen</button></form></main></body></html>';
