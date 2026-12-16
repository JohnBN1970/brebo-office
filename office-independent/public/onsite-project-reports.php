<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteProjectReportRuntime as Runtime;
use Brebo\Office\Inzet\OnSiteProjectReports;
use Brebo\Office\Inzet\OnSiteOfficeMessages;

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
$mailbox=($_GET['mailbox']??null)==='1';
if(!$mailbox&&$_GET!==[])$reply(400,['ok'=>false,'error'=>'invalid_query']);
if($mailbox){
    require_once dirname(__DIR__).'/src/Inzet/OnSiteOfficeMessages.php';
    if(!OnSiteOfficeMessages::enabled())$reply(503,['ok'=>false,'error'=>'office_messages_not_enabled']);
}
try {
    $db=Runtime::connect();
    $repo=Runtime::reports($db);
    // Cheap auth check before consuming/decoding a potentially large request;
    // submit() rechecks and locks authorization inside its transaction.
    if((new \Brebo\Office\Inzet\OnSiteDeviceTokenRepository($db))->resolveEmployee($match[1])===null)
        $reply(401,['ok'=>false,'error'=>'device_not_linked']);
    if($mailbox){
        $messages=Runtime::messages($db);
        if($method==='GET'){
            if(count($_GET)===1){
                $rows=$messages->forDevice($match[1]);
                $json=json_encode(['ok'=>true,'contract'=>OnSiteOfficeMessages::CONTRACT,'messages'=>$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                if(strlen($json)>900000){
                    // An additive translation must not cause an otherwise valid original list to fail.
                    foreach($rows as &$row)unset($row['automatic_translation']);unset($row);
                    $json=json_encode(['ok'=>true,'contract'=>OnSiteOfficeMessages::CONTRACT,'messages'=>$rows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
                }
                if(strlen($json)>900000)$reply(413,['ok'=>false,'error'=>'message_list_too_large']);
                echo $json;exit;
            }
            if(count($_GET)!==3||!is_string($_GET['message_id']??null)||!isset($_GET['document_id']))
                throw new InvalidArgumentException('invalid_message_query');
            $file=$messages->authorizedAttachment($match[1],$_GET['message_id'],OnSiteOfficeMessages::id($_GET['document_id']));
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($file['filename']));
            header('Content-Length: '.filesize($file['path']));
            readfile($file['path']);exit;
        }
        if(count($_GET)!==1||strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json')
            throw new InvalidArgumentException('invalid_message_request');
        $raw=file_get_contents('php://input',false,null,0,8193);
        if(!is_string($raw)||strlen($raw)>8192)$reply(413,['ok'=>false,'error'=>'body_too_large']);
        try{$receipt=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){throw new InvalidArgumentException('invalid_json');}
        if(!is_array($receipt)||count($receipt)!==3||($receipt['contract']??null)!==OnSiteOfficeMessages::CONTRACT
            ||!is_array($receipt['message_ids']??null)||!is_string($receipt['action']??null))
            throw new InvalidArgumentException('invalid_receipt');
        $ack=$messages->acknowledge($match[1],$receipt['message_ids'],$receipt['action']);
        $reply(200,['ok'=>true,'contract'=>OnSiteOfficeMessages::CONTRACT,'action'=>$receipt['action'],'message_ids'=>$ack]);
    }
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
    // Log only known internal codes; never log exception text, credentials, payloads or paths.
    $safeCodes=['project_reports_not_available','database_unavailable','invalid_database_scope',
        'private_storage_root_unavailable','storage_must_be_outside_webroot','office_messages_not_enabled',
        'photo_processing_unavailable','photo_allocation_failed','photo_resize_failed','photo_encode_failed',
        'document_temp_failed','document_write_failed','hash_failed','unsafe_storage_target',
        'temporary_file_failed','open_failed','copy_failed','integrity_check_failed','storage_commit_failed',
        'unsafe_storage_lock','storage_lock_failed','stored_original_integrity_failed',
        'storage_directory_creation_failed','unsafe_storage_directory','original_metadata_conflict','original_unavailable'];
    $code=$e instanceof RuntimeException && in_array($e->getMessage(),$safeCodes,true)
        ? $e->getMessage() : 'unclassified';
    error_log('OnSite project report failure: '.$e::class.' code='.$code);
    $reply(503,['ok'=>false,'error'=>'reports_unavailable']);
}
