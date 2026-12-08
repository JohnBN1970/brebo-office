<?php
declare(strict_types=1);
use Brebo\Office\Documents\{OfficeAiKnowledgeAccess,OfficeAiKnowledgeStore,OfficeAiKnowledgeView,OfficeAiKnowledgeHandler};
use Brebo\Office\Intake\{WebsiteOfficeCrmCookieSessionProvider,WebsiteOfficeCrmSessionRepository};

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
if (getenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED') !== 'enabled'
    || getenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED') !== 'enabled'
    || getenv('OFFICE_BASE_PATH') !== '/office-test'
    || ($_SERVER['HTTPS'] ?? '') !== 'on'
    || ($_SERVER['HTTP_HOST'] ?? '') !== 'office-test.brebobv.nl') {
    http_response_code(404); exit;
}
$method=$_SERVER['REQUEST_METHOD']??'';
if (!in_array($method,['GET','POST'],true)) {
    header('Allow: GET, POST'); http_response_code(405); exit;
}
try {
    $src=dirname(__DIR__).'/src/';
    foreach (['OfficeMount','WebsiteCrmOperatorContext','WebsiteCrmOperatorSessionProviderInterface','WebsiteOfficeCrmSessionRepository','WebsiteOfficeCrmCookieSessionProvider'] as $name) {
        require_once $src.'Intake/'.$name.'.php';
    }
    require_once $src.'Project/OfficeNativeProjectAccess.php';
    foreach (['OfficeAiKnowledgeAccess','OfficeAiKnowledgeStore','OfficeAiKnowledgeView','OfficeAiKnowledgeHandler'] as $name) {
        require_once $src.'Documents/'.$name.'.php';
    }
    $db=new PDO(getenv('OFFICE_INTAKE_PDO_DSN') ?: '',getenv('OFFICE_INTAKE_DB_USER') ?: '',getenv('OFFICE_INTAKE_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $operator=(new WebsiteOfficeCrmCookieSessionProvider(new WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time()))->currentOperator();
    if (!$operator) {http_response_code(401);exit;}
    $actor=(string)$operator->operatorId;
    $project=$_GET['project_id']??'';
    $domain=$_GET['domain']??'calculation';
    $status=$_GET['status']??'all';
    $id=$_GET['knowledge_id']??'';
    if (!is_string($project)||!preg_match('/^[1-9][0-9]*$/D',$project)
        || !is_string($domain)||!isset(OfficeAiKnowledgeView::DOMAINS[$domain])
        || !is_string($status)||!in_array($status,['all','draft','approved','withdrawn'],true)
        || !is_string($id)||($id!==''&&!preg_match('/^[a-f0-9]{32}$/D',$id))) {
        http_response_code(400);exit;
    }
    $access=new OfficeAiKnowledgeAccess($db);
    if (!$access($actor,'project',$project,'read')) {http_response_code(403);exit;}
    $store=new OfficeAiKnowledgeStore($db,Closure::fromCallable($access));
    $csrf=$_COOKIE['office_knowledge_csrf']??'';
    if ($method==='POST') {
        [$code,$result]=(new OfficeAiKnowledgeHandler($store))->handle($actor,$project,$_POST,is_string($csrf)?$csrf:'');
        if ($code===200) {
            header('Location: /office-test/beheer/ai-kennis?'.http_build_query(['project_id'=>$project,'domain'=>$domain,'knowledge_id'=>$result['knowledge_id']]),true,303);
            exit;
        }
        http_response_code($code);
        header('Content-Type: application/json');
        echo json_encode($result,JSON_THROW_ON_ERROR);exit;
    }
    if (!is_string($csrf)||!preg_match('/^[a-f0-9]{64}$/D',$csrf)) {
        $csrf=bin2hex(random_bytes(32));
        setcookie('office_knowledge_csrf',$csrf,['path'=>'/office-test/beheer/ai-kennis','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    }
    $permissions=[];
    foreach (['create','review','withdraw'] as $action) $permissions[$action]=$access($actor,'project',$project,$action);
    $history=$id===''?[]:$store->history($actor,'project',$project,$id);
    if ($id!=='' && !$history) {http_response_code(404);exit;}
    if ($history && $history[0]['domain_code']!==$domain) {http_response_code(400);exit;}
    if ($history && $history[0]['authored_by']===$actor) $permissions['review']=false;
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!doctype html><html lang="nl"><meta charset="utf-8"><title>AI &amp; Kennismodel</title><body>';
    echo OfficeAiKnowledgeView::render($store->catalogue($actor,'project',$project,$domain),$domain,$project,$status);
    echo OfficeAiKnowledgeView::forms($domain,$csrf,$permissions,$history);
    echo '</body></html>';
} catch (Throwable $e) {
    http_response_code(503);
    echo 'Kennismodel tijdelijk niet beschikbaar.';
}
