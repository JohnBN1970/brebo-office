<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeSandboxOverview.php';
require_once $root.'/src/Intake/OfficeMount.php';
require_once $root.'/src/Intake/OfficeBrand.php';
require_once $root.'/src/Intake/WebsiteOfficeLoginFormRenderer.php';
use Brebo\Office\Approval\OfficeSandboxOverview as Overview;
use Brebo\Office\Intake\OfficeMount;
use Brebo\Office\Intake\OfficeBrand;
use Brebo\Office\Intake\WebsiteOfficeLoginFormRenderer;
function check(bool $ok,string $label): void {if(!$ok) throw new RuntimeException($label);}
$catalog=['CRM'=>['a'=>'Lead','b'=>'Deal'],'Finance'=>['a'=>'Factuur'],'MJOP'=>['a'=>'Plan'],'Calculatie'=>['a'=>'Kosten'],'Inzet'=>['a'=>'Uren']];
$rows=['CRM'=>['a'=>['status'=>'passed']],'Finance'=>['a'=>['status'=>'failed']],'MJOP'=>['a'=>['status'=>'retest']],'Calculatie'=>['a'=>['status'=>'passed']]];
$data=Overview::summarize($catalog,static fn($m,$t)=>$rows[$m][$t]??null);
check($data['total']===6&&$data['totals']===['passed'=>2,'pending'=>2,'failed'=>1,'retest'=>1],'actual recorded counts');
foreach (['CRM'=>'Beoordeling gestart','Finance'=>'Aandacht vereist','MJOP'=>'Opnieuw beoordelen','Calculatie'=>'Functioneel beoordeeld','Inzet'=>'Nog te beoordelen'] as $module=>$status) check($data['modules'][$module]['status']===$status,'status '.$module);
check(Overview::release($root)===null,'unverified checkout cannot be active VPS release');
check(Overview::LIVE_URL==='https://office.brebobv.nl/','keep current live host until verified migration');
putenv('OFFICE_BASE_PATH=/office-test');
check(OfficeMount::cookieName('session')==='office_test_session','unchanged sandbox cookie namespace');
check(str_contains(OfficeBrand::homeLink(),'CompanyControl Sandbox')&&str_contains(OfficeBrand::homeLink(),'office-sandbox-wordmark'),'visible sandbox name');
$test=(new WebsiteOfficeLoginFormRenderer())->render('fake',false);
check(str_contains($test,'CompanyControl Sandbox')&&str_contains($test,'TESTOMGEVING')&&str_contains($test,'action="/office-test/inloggen"'),'sandbox login');
putenv('OFFICE_BASE_PATH=/office');
$live=(new WebsiteOfficeLoginFormRenderer())->render('fake',false);
check(!str_contains($live,'Sandbox')&&str_contains($live,'action="/office/inloggen"'),'production login unchanged');
check(OfficeMount::cookieName('session')==='office_session','unchanged production cookie namespace');
$handler=file_get_contents($root.'/public/office-development-center.php');
foreach (["office-test.brebobv.nl","OFFICE_VPS_TEST_ROUTER_ENABLED","brebo_office_test","OfficeTestSiteAdministratorAccess","OfficeTestModuleAcceptanceRepository","Cache-Control: no-store","referrerpolicy=\"no-referrer\"","Vrijgeven naar productie · geblokkeerd"] as $gate) check(str_contains($handler,$gate),'handler gate '.$gate);
check(!preg_match('/\b(?:exec|shell_exec|system|proc_open|passthru)\s*\(/',$handler),'no deploy commands');
check(!str_contains($handler,'->record('),'no acceptance writes');
foreach ([
    ['GET','/office','office-test.brebobv.nl','on','enabled','enabled',404],
    ['POST','/office-test','office-test.brebobv.nl','on','enabled','enabled',405],
    ['GET','/office-test','ccsb.brebobv.nl','on','enabled','enabled',404],
    ['GET','/office-test','office.brebobv.nl','on','enabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','off','enabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','on','disabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','on','enabled','disabled',404],
] as [$method,$mount,$host,$https,$router,$session,$expected]) {
    $code='$_SERVER='.var_export(['REQUEST_METHOD'=>$method,'HTTP_HOST'=>$host,'HTTPS'=>$https],true).';';
    foreach (['OFFICE_BASE_PATH'=>$mount,'OFFICE_VPS_TEST_ROUTER_ENABLED'=>$router,'OFFICE_CRM_SESSION_MODE'=>$session] as $k=>$v) $code.='putenv('.var_export($k.'='.$v,true).');';
    $code.='register_shutdown_function(static function(){echo "STATUS=".http_response_code();});require '.var_export($root.'/public/office-development-center.php',true).';';
    $p=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    check(is_resource($p),'spawn denial test');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($p);
    check($exit===0&&$out==='STATUS='.$expected&&$err==='','deny before DB access: '.$host.' '.$method);
}
echo "OFFICE_SANDBOX_OVERVIEW_PASS\n";
