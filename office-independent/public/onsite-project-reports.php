<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteProjectReports;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$reply=static function(int $code,array $body): never {http_response_code($code);echo json_encode($body,JSON_THROW_ON_ERROR);exit;};
$method=$_SERVER['REQUEST_METHOD']??'';
if(!in_array($method,['GET','POST'],true)){header('Allow: GET, POST');$reply(405,['ok'=>false,'error'=>'method_not_allowed']);}
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
if(!Runtime::enabled())$reply(503,['ok'=>false,'error'=>'reports_not_enabled']);
if(!Runtime::correctHost())$reply(403,['ok'=>false,'error'=>'invalid_origin']);
$authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(!is_string($authorization)||!preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$authorization,$match))
    $reply(401,['ok'=>false,'error'=>'device_not_linked']);
if($_GET!==[])$reply(400,['ok'=>false,'error'=>'invalid_query']);
try {
    $db=Runtime::connect();
    $repo=Runtime::reports($db);
    // Cheap auth check before consuming/decoding a potentially large request;
    // submit() rechecks and locks authorization inside its transaction.
    if((new \Brebo\Office\Inzet\OnSiteDeviceTokenRepository($db))->resolveEmployee($match[1])===null)
        $reply(401,['ok'=>false,'error'=>'device_not_linked']);
    if($method==='GET')$reply(200,['ok'=>true,'contract'=>'onsite-project-report-v1','receipts'=>$repo->forDevice($match[1])]);
    if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json')
        $reply(415,['ok'=>false,'error'=>'invalid_content_type']);
    $limit=OnSiteProjectReports::MAX_BODY_BYTES;
    if((int)($_SERVER['CONTENT_LENGTH']??0)>$limit)$reply(413,['ok'=>false,'error'=>'body_too_large']);
    $body=file_get_contents('php://input',false,null,0,$limit+1);
    if(!is_string($body)||strlen($body)>$limit)$reply(413,['ok'=>false,'error'=>'body_too_large']);
    try{$input=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('invalid_json');}
    if(!is_array($input))throw new InvalidArgumentException('invalid_report');
    $receipt=$repo->submit($match[1],$input);
    $reply($receipt['duplicate']?200:201,['ok'=>true,'contract'=>'onsite-project-report-v1','receipt'=>$receipt]);
}catch(InvalidArgumentException $e){
    $reply(422,['ok'=>false,'error'=>'invalid_report']);
}catch(DomainException $e){
    $code=$e->getMessage();
    $status=match($code){'device_not_linked'=>401,'event_conflict'=>409,'report_rate_limit'=>429,default=>403};
    $reply($status,['ok'=>false,'error'=>$code]);
}catch(Throwable $e){
    error_log('OnSite project report failure: '.$e::class);
    $reply(503,['ok'=>false,'error'=>'reports_unavailable']);
}
