<?php
declare(strict_types=1);
/**
 * Test-only Office Inzet shift POST endpoint. No production mount.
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
  || getenv('OFFICE_TEST_INZET_MANUAL_HOURS_WRITE_ENABLED') !== 'enabled') {
  http_response_code(503);
  exit('Handmatige urenregistratie niet beschikbaar.');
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
  require_once dirname(__DIR__).'/src/Inzet/OfficeManualHoursService.php';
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

  foreach (['work_date','start_time','end_time','reason'] as $field) {
      if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
          throw new InvalidArgumentException('Ongeldige invoer');
      }
  }

  $project = filter_var($_POST['project_id'] ?? null,
      FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $person = filter_var($_POST['person_id'] ?? null,
      FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $pause = filter_var($_POST['pause_minutes'] ?? null,
      FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1439]]);

  if (!is_int($project) || !is_int($person) || !is_int($pause)) {
      throw new InvalidArgumentException('Ongeldige urenregistratie');
  }

  $service = new \Brebo\Office\Inzet\OfficeManualHoursService($db);

  $id = $service->create(
      $operator->operatorId,
      $project,
      $person,
      $_POST['work_date'],
      $_POST['start_time'],
      $_POST['end_time'],
      $pause,
      $_POST['reason']
  );

  header('Location: /office-test/projecten?view=inzet&tab=controle&manual_saved='.$id,true,303);
  exit;
} catch (InvalidArgumentException|RuntimeException|DomainException $e) {
  http_response_code(422);
  exit('Uren niet opgeslagen. Controleer de medewerker, tijden en projectrechten.');
} catch (Throwable $e) {
  http_response_code(503);
  exit('Handmatige urenregistratie tijdelijk niet beschikbaar.');
}
