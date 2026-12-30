<?php
declare(strict_types=1);
/**
 * Test-only Office Inzet hours decision POST endpoint. No production mount.
 * Writes are disabled unless every independent release gate is enabled.
 */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
require_once dirname(__DIR__) . '/src/Intake/OfficeMount.php';
if (!\Brebo\Office\Intake\OfficeMount::isTest()
  || getenv('OFFICE_NATIVE_PROJECTS_ENABLED') !== 'enabled'
  || getenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED') !== 'enabled'
  || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_ENABLED') !== 'enabled'
  || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_SCHEMA_VERIFIED') !== 'enabled'
  || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_APPROVAL_ENABLED') !== 'enabled') {
  http_response_code(503);
  exit('Beoordeling van handmatige uren niet beschikbaar.');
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
  require_once dirname(__DIR__).'/src/Inzet/OfficeInzetSessionCsrf.php';
  require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursReviewAction.php';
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
  if (!\Brebo\Office\Inzet\OfficeInzetSessionCsrf::verify(
      $_POST['csrf_token'] ?? null,
      $operator->sessionId,
      $secret
  )) {
      http_response_code(403);
      exit('Ongeldig formuliertoken.');
  }

  $week=$_POST['week'] ?? '';
  if (!is_string($week) || !preg_match('/^\d{4}-W(?:0[1-9]|[1-4]\d|5[0-3])$/D',$week)) {
      throw new InvalidArgumentException('Ongeldige week');
  }
  $service=new \Brebo\Office\Inzet\OfficeManualHoursApprovalService($db);
  \Brebo\Office\Inzet\OfficeManualHoursReviewAction::apply($service,$operator->operatorId,$_POST);
  header('Location: /office-test/projecten?'.http_build_query(['view'=>'inzet','tab'=>'controle','week'=>$week]).'#manual-hours',true,303);
  exit;
} catch (InvalidArgumentException|DomainException $e) {
  http_response_code(422);
  exit('Beoordeling niet opgeslagen. Controleer het vierogenprincipe, projectrechten, revisie, uren, overwerkvrijgave en kostentarief. Geen financiële boeking uitgevoerd.');
} catch (Throwable $e) {
  error_log('[Office manual hours review] '.get_class($e));
  http_response_code(503);
  exit('Beoordeling tijdelijk niet beschikbaar.');
}
