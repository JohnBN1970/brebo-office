<?php
declare(strict_types=1);
/** Test-only, signed Platform-to-Office gateway. No browser CORS or Office session. */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");

$fail=static function(int $status,string $code): never {
    http_response_code($status);echo json_encode(['error'=>$code],JSON_THROW_ON_ERROR);exit;
};
if (getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_DEAL_CUSTOMER_INTAKE_ENABLED')!=='enabled'
    ||getenv('OFFICE_DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED')!=='enabled'
    ||getenv('OFFICE_CRM_DEAL_INTAKE_SCHEMA_VERIFIED')!=='enabled'
    ||getenv('OFFICE_CRM_DEAL_CATEGORIES_SCHEMA_VERIFIED')!=='enabled'
    ||($_SERVER['REQUEST_METHOD']??'')!=='POST'||empty($_SERVER['HTTPS'])||$_SERVER['HTTPS']==='off'
    ||($_SERVER['QUERY_STRING']??'')!==''
    ||isset($_SERVER['HTTP_ORIGIN'])||isset($_SERVER['HTTP_COOKIE'])) $fail(404,'not_found');
$host=getenv('OFFICE_PUBLIC_HOST');
if (!is_string($host)||$host===''
    ||in_array(strtolower($host),['office.brebobv.nl','www.office.brebobv.nl'],true)
    ||!hash_equals($host,(string)($_SERVER['HTTP_HOST']??''))) $fail(404,'not_found');
if (strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]))!=='application/json') $fail(415,'invalid_content_type');
$secret=getenv('OFFICE_DEAL_CUSTOMER_PORTAL_SECRET');
if (!is_string($secret)||strlen($secret)<32) $fail(503,'customer_intake_unavailable');
$raw=file_get_contents('php://input',false,null,0,65537);
if (!is_string($raw)||$raw===''||strlen($raw)>65536||(int)($_SERVER['CONTENT_LENGTH']??0)>65536) $fail(413,'invalid_payload_size');
$timestamp=$_SERVER['HTTP_X_OFFICE_INTAKE_TIMESTAMP']??'';
$nonce=$_SERVER['HTTP_X_OFFICE_INTAKE_NONCE']??'';
$signature=$_SERVER['HTTP_X_OFFICE_INTAKE_SIGNATURE']??'';
if (!is_string($timestamp)||!is_string($nonce)||!is_string($signature)) $fail(401,'unauthorized');
$src=dirname(__DIR__).'/src';
require_once $src.'/Intake/OfficeIntakeReceiverEnvironment.php';
$dsn=getenv('OFFICE_INTAKE_PDO_DSN');$user=getenv('OFFICE_INTAKE_DB_USER');$password=getenv('OFFICE_INTAKE_DB_PASSWORD');
$database=\Brebo\Office\Intake\OfficeIntakeReceiverEnvironment::databaseName(is_string($dsn)?$dsn:'',is_string($user)?$user:'',$host,getenv('OFFICE_VPS_TEST_ROUTER_ENABLED')==='enabled');
if ($database===null||!is_string($password)||$password==='') $fail(503,'customer_intake_unavailable');
require_once $src.'/Crm/OfficeDealCustomerIntakeGateway.php';
try {
    $db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!==$database) $fail(503,'customer_intake_unavailable');
    $result=(new \Brebo\Office\Crm\OfficeDealCustomerIntakeGateway($db,$secret))->handle($raw,$timestamp,$nonce,$signature,time());
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
} catch (DomainException $e) {
    // Whitelist a conflict response; never return token, email, SQL or other exception text.
    if ($e->getMessage()==='customer_draft_conflict') $fail(409,'customer_draft_conflict');
    $fail(403,'customer_intake_not_available');
} catch (JsonException $e) {
    $fail(422,'invalid_customer_request');
} catch (Throwable $e) {
    error_log('office_deal_customer_intake_api_failed');
    $fail(503,'customer_intake_unavailable');
}
