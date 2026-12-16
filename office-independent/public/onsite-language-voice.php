<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteAutomaticLanguage;
use Brebo\Office\Inzet\OnSiteLanguageVoiceBridge as Bridge;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$reply=static function(int $code,array $body): never {
    http_response_code($code);echo json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);exit;
};
require_once dirname(__DIR__).'/src/Inzet/OnSiteLanguageVoiceBridge.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteAutomaticLanguage.php';
// Fail closed before consuming any request body from a non-loopback source.
if(($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!Runtime::correctHost()
    ||($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['REQUEST_URI']??'')!==Bridge::PATH)
    $reply(404,['status'=>'unavailable']);
if(!OnSiteAutomaticLanguage::enabled())$reply(503,['status'=>'unavailable']);
if(strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json'
    ||(int)($_SERVER['CONTENT_LENGTH']??0)>512)$reply(400,['status'=>'invalid_request']);
$body=file_get_contents('php://input',false,null,0,513);
if(!is_string($body)||!Bridge::authenticated($body,$_SERVER))$reply(401,['status'=>'unauthorized']);
try{$input=Bridge::input($body);}catch(Throwable){$reply(400,['status'=>'invalid_request']);}
try{
    $db=Runtime::connect();
    $reports=Runtime::reports($db);
    if($input['action']==='check')$reply(200,['contract'=>Bridge::CONTRACT,'status'=>'ready']);
    $audio=(new OnSiteAutomaticLanguage($db))->voiceForWorker((int)$input['job_id'],$input['lock_owner'],$reports);
    if($audio===null)$reply(403,['contract'=>Bridge::CONTRACT,'status'=>'denied']);
    $reply(200,['contract'=>Bridge::CONTRACT,'status'=>'ok','audio_base64'=>$audio]);
}catch(DomainException){
    $reply(403,['contract'=>Bridge::CONTRACT,'status'=>'denied']);
}catch(Throwable){
    // No original, IDs, secrets, or paths in logs.
    error_log('OnSite voice worker bridge unavailable');
    $reply(503,['status'=>'unavailable']);
}
