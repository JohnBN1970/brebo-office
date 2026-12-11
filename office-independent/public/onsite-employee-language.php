<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteEmployeeLanguageClient as LanguageClient;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$reply=static function(int $code,array $body):never{http_response_code($code);echo json_encode($body,JSON_THROW_ON_ERROR);exit;};
require_once dirname(__DIR__).'/src/Inzet/OnSiteProjectReportRuntime.php';
require_once dirname(__DIR__).'/src/Inzet/OnSiteEmployeeLanguageClient.php';
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){header('Allow: POST');$reply(405,['ok'=>false,'error'=>'method_not_allowed']);}
if(!Runtime::enabled()||!LanguageClient::enabled())$reply(503,['ok'=>false,'error'=>'employee_language_disabled']);
if(!Runtime::correctHost())$reply(403,['ok'=>false,'error'=>'invalid_origin']);
$authorization=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if(!is_string($authorization)||!preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$authorization,$match))
    $reply(401,['ok'=>false,'error'=>'device_not_linked']);
if($_GET!==[]||strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json')
    $reply(400,['ok'=>false,'error'=>'invalid_request']);
$id=static function(mixed $v):string{
    if((!is_string($v)&&!is_int($v))||!preg_match('/^[1-9][0-9]{0,18}$/D',(string)$v)||(string)(int)$v!==(string)$v)
        throw new InvalidArgumentException('invalid_id');
    return (string)$v;
};
try{
    $db=Runtime::connect();
    foreach(['OnSiteDeviceTokenRepository','OnSiteWorkPackageRepository','OnSiteBootstrapRepository'] as $name)
        require_once dirname(__DIR__).'/src/Inzet/'.$name.'.php';
    $person=(new \Brebo\Office\Inzet\OnSiteDeviceTokenRepository($db))->resolveEmployee($match[1]);
    if($person===null)$reply(401,['ok'=>false,'error'=>'device_not_linked']);
    if((int)($_SERVER['CONTENT_LENGTH']??0)>1300000)$reply(413,['ok'=>false,'error'=>'body_too_large']);
    $body=file_get_contents('php://input',false,null,0,1300001);
    if(!is_string($body)||strlen($body)>1300000)$reply(413,['ok'=>false,'error'=>'body_too_large']);
    try{$input=json_decode($body,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('invalid_json');}
    if(!is_array($input)||($input['contract']??null)!=='onsite-employee-language-v1'||($input['processing_consent']??null)!==true)
        throw new InvalidArgumentException('invalid_contract_or_consent');
    $project=$id($input['project_id']??null);
    $query=$db->prepare('SELECT 1 FROM office_inzet_project_team WHERE project_id=? AND person_id=?');
    $query->execute([$project,$person]);
    if($query->fetchColumn()===false)$reply(403,['ok'=>false,'error'=>'project_not_assigned']);
    $client=new LanguageClient();
    if(($input['action']??null)==='report_speech'){
        if(count($input)!==5||!is_string($input['audio_base64']??null))throw new InvalidArgumentException('invalid_audio_request');
        $result=$client->speech($input['audio_base64']);
    }elseif(($input['action']??null)==='instruction'){
        if(count($input)!==6)throw new InvalidArgumentException('invalid_instruction_request');
        $node=$id($input['wbs_node_id']??null);$revision=$id($input['release_revision']??null);
        $packages=(new \Brebo\Office\Inzet\OnSiteWorkPackageRepository($db))->forDevice($match[1]);$selected=null;
        foreach($packages as $package)if($package['project_id']===$project&&$package['wbs_node_id']===$node&&(string)$package['release_revision']===$revision)$selected=$package;
        if($selected===null)$reply(403,['ok'=>false,'error'=>'package_not_assigned']);
        $workspace=(new \Brebo\Office\Inzet\OnSiteBootstrapRepository($db))->workspace($person,getenv('OFFICE_TEST_PERSONNEL_DETAILS_SCHEMA_VERIFIED')==='enabled');
        $result=$client->translate($selected['instructions'],null,$workspace['employee']['language']);
    }else throw new InvalidArgumentException('invalid_action');
    // Re-check device and assignment before exposing the result of external processing.
    if((new \Brebo\Office\Inzet\OnSiteDeviceTokenRepository($db))->resolveEmployee($match[1])!==$person)
        $reply(401,['ok'=>false,'error'=>'device_not_linked']);
    $query->execute([$project,$person]);
    if($query->fetchColumn()===false)$reply(403,['ok'=>false,'error'=>'project_not_assigned']);
    if(($input['action']??null)==='instruction'){
        $current=false;
        foreach((new \Brebo\Office\Inzet\OnSiteWorkPackageRepository($db))->forDevice($match[1]) as $package)
            if($package['project_id']===$project&&$package['wbs_node_id']===$node&&(string)$package['release_revision']===$revision)$current=true;
        if(!$current)$reply(403,['ok'=>false,'error'=>'package_not_assigned']);
    }
    $reply(200,['ok'=>true,'contract'=>'onsite-employee-language-v1','result'=>$result]);
}catch(InvalidArgumentException $e){$reply(422,['ok'=>false,'error'=>'invalid_language_request']);}
catch(Throwable $e){error_log('OnSite language request failed: '.$e::class);$reply(503,['ok'=>false,'error'=>'employee_language_unavailable']);}
