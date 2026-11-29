<?php
declare(strict_types=1);
// Office-test only: organization financial display settings.
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (!in_array($_SERVER['REQUEST_METHOD']??'',['GET','POST'],true)) {http_response_code(405);exit;}
require_once dirname(__DIR__).'/src/Intake/OfficeMount.php';
if (!\Brebo\Office\Intake\OfficeMount::isTest()
    || getenv('OFFICE_CRM_RELATION_TYPES_SCHEMA_VERIFIED')!=='enabled') {http_response_code(404);exit;}
$secret=getenv('OFFICE_TEST_CRM_RELATION_TYPES_CSRF_KEY');
if (!is_string($secret)||strlen($secret)<32) {http_response_code(503);exit('Beheerconfiguratie ontbreekt.');}
foreach (['WebsiteCrmOperatorContext.php','WebsiteCrmOperatorSessionProviderInterface.php',
    'WebsiteOfficeCrmSessionRepository.php','WebsiteOfficeCrmCookieSessionProvider.php'] as $file) {
    require_once dirname(__DIR__).'/src/Intake/'.$file;
}
require_once dirname(__DIR__).'/src/Approval/OfficeTestSiteAdministratorAccess.php';
require_once dirname(__DIR__).'/src/Crm/OfficeCrmRelationTypes.php';
$h=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
try {
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');
    if (!is_string($dsn)||$dsn==='')throw new RuntimeException('Database unavailable');
    $db=new PDO($dsn,getenv('OFFICE_INTAKE_DB_USER')?:'',getenv('OFFICE_INTAKE_DB_PASSWORD')?:'',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('Wrong database');
    $sessions=new \Brebo\Office\Intake\WebsiteOfficeCrmCookieSessionProvider(
        new \Brebo\Office\Intake\WebsiteOfficeCrmSessionRepository($db),$_COOKIE,time());
    $operator=$sessions->currentOperator();
    if ($operator===null){http_response_code(401);exit('Aanmelden vereist.');}
    if (!(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))
        ->isAuthorized((string)$operator->operatorId,true)){http_response_code(403);exit('Alleen sitebeheerder.');}
    $settings=new \Brebo\Office\Crm\OfficeCrmRelationTypes($db);
    $rows=$settings->catalog();
    $csrf=hash_hmac('sha256','crm-relation-types:'.$operator->sessionId,$secret);
    if (($_SERVER['REQUEST_METHOD']??'')==='POST') {
        if (!is_string($_POST['csrf']??null)||!hash_equals($csrf,$_POST['csrf'])) {http_response_code(403);exit;}
        foreach (['code','label','sort_order','action'] as $field) if (!is_string($_POST[$field]??null)) {http_response_code(400);exit;}
        $order=filter_var($_POST['sort_order'],FILTER_VALIDATE_INT);
        if ($order===false||!in_array($_POST['action'],['create','update'],true)) {http_response_code(400);exit;}
        $db->beginTransaction();
        if (!(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($db))->isAuthorized((string)$operator->operatorId,true)) throw new DomainException('Alleen sitebeheerder.');
        $settings->configure($_POST['code'],$_POST['label'],$order,($_POST['active']??'')==='1',$_POST['action']==='create');
        $db->commit();
        header('Location: /office-test/instellingen/organisatie/relatietypen?opgeslagen=1',true,303);exit;
    }
} catch (Throwable $e) {
    if (isset($db)&&$db->inTransaction()) $db->rollBack();
    http_response_code(503);exit('Relatietypen niet beschikbaar of wijziging geweigerd.');
}
echo '<!doctype html><html lang="nl"><meta charset="utf-8"><title>Relatietypen</title><style>body{font:16px system-ui;max-width:1000px;margin:2rem auto;padding:1rem}form{display:flex;gap:1rem;flex-wrap:wrap;margin:1rem 0}input,button{font:inherit;padding:.4rem}</style><main><a href="/office-test/instellingen">Instellingen</a><h1>Relatietypen</h1><p>Deactiveren behoudt bestaande koppelingen.</p>';
foreach ([...$rows,['code'=>'','label'=>'','sort_order'=>100,'active'=>1]] as $row) {
    $new=$row['code']==='';
    echo '<form method="post"><input type="hidden" name="csrf" value="'.$h($csrf).'"><input type="hidden" name="action" value="'.($new?'create':'update').'"><label>Code <input name="code" required maxlength="32" value="'.$h($row['code']).'"'.($new?'':' readonly').'></label><label>Naam <input name="label" required maxlength="100" value="'.$h($row['label']).'"></label><label>Volgorde <input type="number" name="sort_order" min="0" max="10000" required value="'.$h($row['sort_order']).'"></label><label><input type="checkbox" name="active" value="1"'.($row['active']?' checked':'').'> Actief</label><button>'.($new?'Toevoegen':'Opslaan').'</button></form>';
}
echo '</main></html>';
