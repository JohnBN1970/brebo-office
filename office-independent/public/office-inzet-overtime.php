<?php
declare(strict_types=1);
/** Test-only overwork POST; the existing Office session and project ACL remain leading. */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
require_once dirname(__DIR__) . '/src/Intake/OfficeMount.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeAction.php';
if (!\Brebo\Office\Intake\OfficeMount::isTest()||!\Brebo\Office\Inzet\OfficeInzetOvertimeAction::enabled()) {
  http_response_code(503);exit('Overwerkvrijgave niet beschikbaar.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  header('Allow: POST');
  http_response_code(405);
  exit('Alleen POST toegestaan.');
}
$host = $_SERVER['HTTP_HOST'] ?? '';
$allowed = getenv('OFFICE_PUBLIC_HOST');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (!is_string($host) || !is_string($allowed) || $allowed === ''
  || !hash_equals($allowed,$host)
  || empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off'
  || !is_string($origin) || !hash_equals('https://' . $host,$origin)) {
  http_response_code(403);
  exit('Herkomst niet toegestaan.');
}
try {
  foreach ([
    'WebsiteCrmOperatorContext.php',
    'WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php',
    'WebsiteOfficeCrmCookieSessionProvider.php',
  ] as $file) require_once dirname(__DIR__) . '/src/Intake/' . $file;
  require_once dirname(__DIR__).'/src/Inzet/OfficeInzetOvertimeAction.php';
  $secret = getenv('OFFICE_TEST_INZET_CSRF_SECRET');
  if (!is_string($secret) || strlen($secret) < 32) throw new RuntimeException('Shift CSRF configuration missing');
  $db = new PDO(
    getenv('OFFICE_INTAKE_PDO_DSN') ?: '',
    getenv('OFFICE_INTAKE_DB_USER') ?: '',
    getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]
  );
  $provider = new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
    new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()
  );
  $operator = $provider->currentOperator();
  if ($operator === null) {
    http_response_code(401);
    exit('Meld je opnieuw aan.');
  }
  $result=\Brebo\Office\Inzet\OfficeInzetOvertimeAction::handle('POST',$operator->operatorId,$operator->sessionId,$secret,$_POST);
  header('Location: /office-test/projecten?'.http_build_query(['view'=>'inzet','tab'=>'planning','year'=>$result['year'],'week'=>$result['week'],'overtime_project'=>$result['project'],'overtime_day'=>$result['date']]).'#overwerk',true,303);
  exit;
} catch (DomainException|InvalidArgumentException|RuntimeException $e) {
  http_response_code(422);
  exit('Overwerk niet opgeslagen. Controleer projectrechten, medewerker, tijden, reden en revisie. Ververs de planning.');
} catch (Throwable $e) {
  http_response_code(503);
  exit('Overwerkvrijgave tijdelijk niet beschikbaar.');
}
