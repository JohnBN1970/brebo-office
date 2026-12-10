<?php
declare(strict_types=1);

// VPS Office-test only. All queries are device-scoped; no employee ID accepted.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
$respond=static function(int $status,array $body): never {
    http_response_code($status);
    echo json_encode($body,JSON_THROW_ON_ERROR);
    exit;
};
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {
    header('Allow: GET, POST'); $respond(405,['ok'=>false,'error'=>'method_not_allowed']);
}
if (getenv('OFFICE_BASE_PATH')!=='/office-test' ||
    getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_ENABLED')!=='enabled' ||
    getenv('OFFICE_ONSITE_SCHEMA_VERIFIED')!=='enabled' ||
    getenv('OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED')!=='enabled') {
    $respond(503,['ok'=>false,'error'=>'work_packages_not_enabled']);
}
if (getenv('OFFICE_PUBLIC_HOST')!=='office-test.brebobv.nl' ||
    ($_SERVER['HTTP_HOST']??'')!=='office-test.brebobv.nl' || ($_SERVER['HTTPS']??'')!=='on') {
    $respond(403,['ok'=>false,'error'=>'invalid_origin']);
}
$header=$_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'';
if (!is_string($header) || !preg_match('/^Bearer ([A-Za-z0-9._~+\/-]{32,512})$/D',$header,$match)) {
    $respond(401,['ok'=>false,'error'=>'device_not_linked']);
}
$id=static function(mixed $value): int {
    if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,18}$/D',(string)$value)
        || (string)(int)$value!==(string)$value) throw new InvalidArgumentException('invalid_id');
    return (int)$value;
};
try {
    foreach (['OnSiteDeviceTokenRepository','OnSiteWorkPackageRepository'] as $name) {
        require_once dirname(__DIR__).'/src/Inzet/'.$name.'.php';
    }
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn,'mysql:')) throw new RuntimeException('database_unavailable');
    $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') throw new RuntimeException('invalid_database_scope');
    $repo=new \Brebo\Office\Inzet\OnSiteWorkPackageRepository($db);
    if ($method==='GET') {
        if ($_GET===[]) {
            $packages=$repo->forDevice($match[1]);
            $json=json_encode(['ok'=>true,'contract'=>'onsite-work-packages-v1','packages'=>$packages],JSON_THROW_ON_ERROR);
            if (strlen($json)>900000) $respond(413,['ok'=>false,'error'=>'package_list_too_large']);
            echo $json; exit;
        }
        if (count($_GET)!==4 || !isset($_GET['project_id'],$_GET['wbs_node_id'],$_GET['release_revision'],$_GET['document_id'])) {
            throw new InvalidArgumentException('invalid_document_query');
        }
        $file=$repo->authorizedDocument($match[1],$id($_GET['project_id']),$id($_GET['wbs_node_id']),
            $id($_GET['release_revision']),$id($_GET['document_id']));
        require_once dirname(__DIR__).'/src/Documents/OfficePrivateFileStorage.php';
        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage((string)getenv('OFFICE_DOCUMENT_STORAGE_ROOT'));
        $path=$storage->authorizedPath($file['storage_key']);
        header('Content-Type: application/octet-stream');
        header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($file['original_filename']));
        header('Content-Length: '.filesize($path));
        readfile($path); exit;
    }
    if ($_GET!==[] || strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''),2)[0]))!=='application/json') {
        throw new InvalidArgumentException('invalid_content_type');
    }
    $body=file_get_contents('php://input',false,null,0,4097);
    if (!is_string($body) || strlen($body)>4096) $respond(413,['ok'=>false,'error'=>'body_too_large']);
    try { $input=json_decode($body,true,16,JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new InvalidArgumentException('invalid_json'); }
    if (!is_array($input) || count($input)!==4 || ($input['action']??null)!=='acknowledge'
        || !isset($input['project_id'],$input['wbs_node_id'],$input['release_revision'])) {
        throw new InvalidArgumentException('invalid_acknowledgement');
    }
    $repo->acknowledge($match[1],$id($input['project_id']),$id($input['wbs_node_id']),$id($input['release_revision']));
    $respond(200,['ok'=>true,'acknowledged'=>true]);
} catch (InvalidArgumentException $e) {
    $respond(400,['ok'=>false,'error'=>'invalid_request']);
} catch (DomainException $e) {
    $respond($e->getMessage()==='device_not_linked'?401:404,['ok'=>false,'error'=>$e->getMessage()==='device_not_linked'?'device_not_linked':'package_not_found']);
} catch (Throwable $e) {
    error_log('OnSite work package failed: '.$e::class);
    $respond(503,['ok'=>false,'error'=>'work_packages_unavailable']);
}
