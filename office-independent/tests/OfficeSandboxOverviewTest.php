<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeSandboxOverview.php';
require_once $root.'/src/Approval/OfficeSandboxReleasePreparation.php';
require_once $root.'/src/Intake/OfficeMount.php';
require_once $root.'/src/Intake/OfficeBrand.php';
require_once $root.'/src/Intake/WebsiteOfficeLoginFormRenderer.php';
use Brebo\Office\Approval\OfficeSandboxOverview as Overview;
use Brebo\Office\Approval\OfficeSandboxReleasePreparation as Preparation;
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
check(str_contains($test,'Alles verbonden.')&&str_contains($test,'Alles onder controle.'),'continuous company slogan');
check(str_contains($test,'/office-test/assets/companycontrol-logo.png'),'original approved logo');
check(substr_count($test,'<form ')===1&&str_contains($test,'method="post" action="/office-test/inloggen"'),'existing same-origin login only');
check(str_contains($test,'name="csrf_token" value="fake"')&&str_contains($test,'name="username" autocomplete="username"')&&str_contains($test,'name="password" type="password" autocomplete="current-password"'),'original form contract');
check(!str_contains($test,'<script')&&!str_contains($test,'style="'),'no scripts or inline styles on credential page');
$error=(new WebsiteOfficeLoginFormRenderer())->render('"><x>',true);
check(str_contains($error,'role="alert"')&&str_contains($error,'&quot;&gt;&lt;x&gt;')&&!str_contains($error,'<x>'),'generic error and escaped CSRF');
$loginCss=file_get_contents($root.'/resources/office-navigation.css');
$loginArt=file_get_contents($root.'/resources/companycontrol-login-globe.svg');
$router=file_get_contents($root.'/public/index.php');
check(str_contains($loginCss,'url("companycontrol-login-globe.svg")')&&str_contains($loginCss,'prefers-reduced-motion: reduce'),'same-origin background with reduced motion');
check(str_contains($router,"'companycontrol-login-globe.svg' => 'resources/companycontrol-login-globe.svg'"),'exact asset allowlist');
check(str_contains($loginArt,'viewBox="0 0 1600 1000"')&&!preg_match('/<script|<foreignObject|<image\b|\bhref\s*=|\bon[a-z]+\s*=/i',$loginArt),'local procedural SVG without active or external content');
$loginMotion=file_get_contents($root.'/resources/companycontrol-login-motion.svg');
check(str_contains($router,"'companycontrol-login-motion.svg' => 'resources/companycontrol-login-motion.svg'"),'exact motion asset allowlist');
check(str_contains($loginMotion,'viewBox="0 0 1600 1000"')&&substr_count($loginMotion,'<animateMotion ')===5&&substr_count($loginMotion,'attributeName="stroke-dashoffset"')===3&&substr_count($loginMotion,'attributeName="opacity"')===8,'actual looping trajectories and glints');
check(!preg_match('/<script|<foreignObject|<image\b|<a\b|\bhref\s*=|\bon[a-z]+\s*=/i',$loginMotion),'decorative motion has no scripts, handlers or remote references');
check(str_contains($loginCss,'url("companycontrol-login-motion.svg") center bottom / cover no-repeat')&&str_contains($loginCss,'prefers-reduced-motion: no-preference')&&str_contains($loginCss,'forced-colors: none')&&str_contains($loginCss,'not(:has(#office-login-motion-paused:checked))'),'same geometry, motion preference and pause');
check(str_contains($loginCss,'@keyframes office-login-mobile-travel')&&str_contains($loginCss,'animation: office-login-mobile-travel 6s linear infinite')&&str_contains($loginCss,'background: #091224ab')&&str_contains($loginCss,'max-width: 230px'),'portrait CSS light trajectories independent of SVG motion and more transparent compact card');
check(substr_count($loginCss,'not(:has(#office-login-motion-paused:checked))')===2&&str_contains($loginCss,'background-position: 70% 58%, 25% 80%, 48% 94%'),'portrait animation shares pause and has distinct travel positions');
check(str_contains($test,'</form><label class="office-login-motion-control"><input id="office-login-motion-paused" type="checkbox"> Animatie stilzetten</label>'),'pause is independent of the credential form and has no posted name');
$loginHandler=file_get_contents($root.'/public/office-login.php');
check(str_contains($loginHandler,"default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'")&&str_contains($loginHandler,"WebsiteOfficeLoginCsrf::verify")&&str_contains($loginHandler,'WebsiteOfficeLoginThrottle'),'existing login CSP, CSRF and throttling');
putenv('OFFICE_BASE_PATH=/office');
$live=(new WebsiteOfficeLoginFormRenderer())->render('fake',false);
check(!str_contains($live,'Sandbox')&&str_contains($live,'action="/office/inloggen"')&&!str_contains($live,'office-login-page')&&!str_contains($live,'Alles verbonden.'),'production login unchanged');
check(OfficeMount::cookieName('session')==='office_session','unchanged production cookie namespace');
$handler=file_get_contents($root.'/public/office-development-center.php');
foreach (["office-test.brebobv.nl","OFFICE_VPS_TEST_ROUTER_ENABLED","brebo_office_test","OfficeTestSiteAdministratorAccess","OfficeTestModuleAcceptanceRepository","Cache-Control: no-store","referrerpolicy=\"no-referrer\"","Vrijgeven naar productie · geblokkeerd"] as $gate) check(str_contains($handler,$gate),'handler gate '.$gate);
check(!preg_match('/\b(?:exec|shell_exec|system|proc_open|passthru)\s*\(/',$handler),'no deploy commands');
check(str_contains($handler,'$acceptance->record(')&&str_contains($handler,'HTTP_ORIGIN')&&str_contains($handler,'hash_equals')&&str_contains($handler,'$postedRelease!==$release'),'existing ledger with origin, release and CSRF guards');
check(str_contains($handler,"Referrer-Policy: same-origin")&&str_contains($handler,'referrerpolicy="no-referrer"'),'same-origin POST and isolated production link');
check(str_contains($handler,'id="beoordelen"')&&str_contains($handler,'Beoordeling opslaan'),'inline module assessment');
foreach ([
    ['GET','/office','office-test.brebobv.nl','on','enabled','enabled',404],
    ['DELETE','/office-test','office-test.brebobv.nl','on','enabled','enabled',405],
    ['POST','/office','office-test.brebobv.nl','on','enabled','enabled',404],
    ['POST','/office-test','office.brebobv.nl','on','enabled','enabled',404],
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
$release=str_repeat('a',40);$old=str_repeat('b',40);
$case=['CRM'=>['lead'=>'Lead','deal'=>'Deal'],'Finance'=>['invoice'=>'Factuur']];
$record=static fn(string $sha,string $status):array=>['release_sha'=>$sha,'status'=>$status,'recorded_at'=>'2026-12-13 10:00:00','notes'=>'PRIVATE_TEST_NOTE','operator_id'=>123];
$records=['CRM'=>['lead'=>$record($release,'passed'),'deal'=>$record($old,'passed')]];
$evidence=Preparation::report($release,$case,$records);
check($evidence['acceptance']['totals']===['passed'=>1,'pending'=>1,'failed'=>0,'retest'=>1],'exact-release evidence: stale is retest, missing pending');
check($evidence['gates'][0]['status']==='blocked'&&$evidence['publication_allowed']===false,'incomplete approval blocks');
check($evidence['items']['CRM']['deal']['recorded_release']===$old,'stale source retained');
$serialized=json_encode($evidence,JSON_THROW_ON_ERROR);
check(!str_contains($serialized,'PRIVATE_TEST_NOTE')&&!str_contains($serialized,'operator_id'),'export contains no notes or identities');
check($evidence===Preparation::report($release,$case,$records),'deterministic evidence');
$checksum=$evidence['evidence_sha256'];unset($evidence['evidence_sha256']);
check($checksum===hash('sha256',json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),'evidence checksum');
$complete=['CRM'=>['lead'=>$record($release,'passed'),'deal'=>$record($release,'passed')],'Finance'=>['invoice'=>$record($release,'passed')]];
$ready=Preparation::report($release,$case,$complete);
check($ready['gates'][0]['status']==='confirmed'&&$ready['publication_allowed']===false,'functional acceptance alone never authorizes release');
check($ready['evidence_sha256']!==$checksum,'evidence change changes checksum');
check(Preparation::report($old,$case,$complete)['gates'][0]['status']==='blocked','changed release invalidates evidence');
foreach ([['not-a-sha',$case,$records],[$release,[],$records],[$release,['CRM'=>[]],$records],[$release,$case,['CRM'=>['lead'=>['release_sha'=>$release,'status'=>'invented','recorded_at'=>'2026-12-13 10:00:00']]]]] as [$sha,$catalog,$rows]) {
    $rejected=false;try {Preparation::report($sha,$catalog,$rows);} catch (InvalidArgumentException|RuntimeException $ex) {$rejected=true;}
    check($rejected,'invalid evidence rejected');
}
check(str_contains($handler,"latestForCatalog(")&&str_contains($handler,"?export=release-evidence")&&str_contains($handler,"Content-Disposition: attachment"),'authorized read-only evidence export');
$repoSource=file_get_contents($root.'/src/Approval/OfficeTestModuleAcceptanceRepository.php');
check(str_contains($repoSource,'GROUP BY module_key,test_key')&&str_contains($repoSource,"'retest'"),'latest snapshot query follows existing policy');
check(str_contains($handler,"['action'=>'list','actor'=>")&&str_contains($handler,'Mijn ontwikkelwachtrij')&&str_contains($handler,'Actuele opdrachten niet beschikbaar.'),'actor-scoped queue with unavailable state');
check(str_contains($handler,'Vrijgeven voor ontwikkeling')&&str_contains($handler,'cc-development-release-v1:')&&str_contains($handler,"'action'=>'release-for-development'")&&str_contains($handler,"'sdk_ack'")&&str_contains($handler,'Vrijgave geregistreerd'),'explicit queued authorization, not direct SDK execution');
check(str_contains($handler,'cc-request-review-v1:')&&str_contains($handler,"'action'=>'review'")&&str_contains($handler,'Besluit vastleggen')&&str_contains($handler,'Het start geen Codex-opdracht'),'internal decision route, not execution');
$aiPlanStart=strpos($handler,'<h3>AI-ontwikkelvoorstel</h3>');
$technicalStart=strpos($handler,'Technische beheeropties (alleen indien nodig)');
check($aiPlanStart!==false&&$technicalStart!==false&&$aiPlanStart<$technicalStart,'AI-first, technical fallback secondary');
check(str_contains($handler,'cc-ai-plan-v1:')&&str_contains($handler,'Laat AI de opdracht beoordelen')&&str_contains($handler,'Akkoord en vrijgeven voor ontwikkeling')&&str_contains($handler,"'authorize_analysis'=>true")&&str_contains($handler,"'plan_seq'=>(int)"),'separate exact proposal approval and data consent');
$planForm=substr($handler,$aiPlanStart,$technicalStart-$aiPlanStart);
check(!str_contains($planForm,'name="scope"')&&!str_contains($planForm,'name="instruction"')&&!str_contains($planForm,'name="notes"'),'no manual technical fields for AI plan');
$requestView=file_get_contents($root.'/public/office-development-request.php');
check(str_contains($requestView,"'release-queued','release-claimed'=>1")&&str_contains($requestView,'Vrijgave geregistreerd')&&str_contains($requestView,'Codex is nog niet gestart')&&str_contains($requestView,'Extern trackerbewijs nog niet actueel bevestigd'),'request detail distinguishes local release from confirmed execution');
echo "OFFICE_SANDBOX_RELEASE_EVIDENCE_PASS\n";
echo "OFFICE_SANDBOX_OVERVIEW_PASS\n";
