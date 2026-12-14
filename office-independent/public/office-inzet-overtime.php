<?php
declare(strict_types=1);
/** Test-only CompanyControl overtime authorization. Not mounted in production. */
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';
if (!\Brebo\Office\Intake\OfficeMount::isTest()
    || getenv('OFFICE_TEST_INZET_OVERTIME_ENABLED')!=='enabled'
    || getenv('OFFICE_TEST_INZET_OVERTIME_SCHEMA_VERIFIED')!=='enabled'
    || getenv('OFFICE_TEST_INZET_OVERTIME_WRITE_ENABLED')!=='enabled') {
    http_response_code(503);exit('Overwerkvrijgave niet beschikbaar.');
}
if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
    header('Allow: POST');http_response_code(405);exit('Alleen POST toegestaan.');
}
$host=$_SERVER['HTTP_HOST']??'';
$allowed=getenv('OFFICE_PUBLIC_HOST');
$origin=$_SERVER['HTTP_ORIGIN']??'';
if (!is_string($host)||!is_string($allowed)||$allowed===''||!hash_equals($allowed,$host)
    ||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'
    ||!is_string($origin)||!hash_equals('https://'.$host,$origin)) {
    http_response_code(403);exit('Herkomst niet toegestaan.');
}
try {
    foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
        'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file)
        require_once dirname(__DIR__).'/src/Intake/'.$file;
    foreach (['OfficeInzetShiftCsrf.php','OfficeInzetSessionCsrf.php',
        'OfficeInzetOvertimeGrantCommand.php'] as $file)
        require_once dirname(__DIR__).'/src/Inzet/'.$file;
    $secret=getenv('OFFICE_TEST_INZET_CSRF_SECRET');
    if (!is_string($secret)||strlen($secret)<32)throw new RuntimeException('CSRF not configured');
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN')?:'',getenv('OFFICE_INTAKE_DB_USER')?:'',
        getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $provider=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$provider->currentOperator();
    if ($operator===null){http_response_code(401);exit('Meld je opnieuw aan.');}
    $expected=\Brebo\Office\Inzet\OfficeInzetSessionCsrf::token($operator->sessionId,$secret);
    if (!\Brebo\Office\Inzet\OfficeInzetShiftCsrf::verify($_POST['csrf_token']??null,$expected))
        throw new RuntimeException('Invalid CSRF');
    $project=filter_var($_POST['project_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!is_int($project))throw new RuntimeException('Invalid project');
    $command=new \Brebo\Office\Inzet\OfficeInzetOvertimeGrantCommand($db);
    if (($_POST['operation']??'grant')==='revoke') {
        $id=filter_var($_POST['grant_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!is_int($id))throw new RuntimeException('Invalid grant');
        $command->revoke((string)$operator->operatorId,$id);
    } elseif (($_POST['operation']??'grant')==='grant') {
        $person=$_POST['person_id']??'team';
        if ($person!=='team') {
            $person=filter_var($person,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!is_int($person))throw new RuntimeException('Invalid employee');
        }
        $command->grant((string)$operator->operatorId,$project,
            (string)($_POST['work_date']??''),(string)($_POST['allowed_until']??''),
            (string)($_POST['reason']??''),$person==='team'?null:$person);
    } else throw new RuntimeException('Invalid operation');
    header('Location: /office-test/projecten?view=inzet&tab=planning&overtime_saved=1',true,303);
    exit;
} catch (InvalidArgumentException|RuntimeException $e) {
    http_response_code(422);exit('Overwerkvrijgave niet verwerkt. Controleer invoer en bevoegdheid.');
} catch (Throwable $e) {
    http_response_code(503);exit('Overwerkvrijgave tijdelijk niet beschikbaar.');
}
