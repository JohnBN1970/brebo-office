<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeDevelopmentRequest.php';
use Brebo\Office\Approval\OfficeDevelopmentRequest as Request;
use Brebo\Office\Approval\OfficeDevelopmentContext as Context;
use Brebo\Office\Intake\OfficeTheme;
require_once $root.'/src/Intake/OfficeTheme.php';
function verify(bool $ok,string $label): void {if(!$ok) throw new RuntimeException($label);}
function denied(callable $fn,string $label): void {
    try {$fn();} catch (InvalidArgumentException $e) {return;}
    throw new RuntimeException($label);
}
$session=str_repeat('a',64);
$id=str_repeat('b',32);
$release=str_repeat('c',40);
$origin='https://office-test.brebobv.nl';
$base=['request_id'=>$id,'csrf'=>Request::csrf($session,$id),'module'=>'CRM','title'=>' Nieuw overzicht ',
    'description'=>"  Toon fictieve dossiers.\r\nMaak het overzicht duidelijk.  ",'delivery'=>'local'];
$payload=Request::payload($base,'19',$session,$release,$origin);
verify($payload===['action'=>'submit','id'=>$id,'actor'=>'19','release'=>$release,'module'=>'CRM','title'=>'Nieuw overzicht','description'=>"Toon fictieve dossiers.\nMaak het overzicht duidelijk.",'delivery'=>'local','page_key'=>'','kind'=>'improvement'],'normalized local request');
verify(!isset($payload['csrf'],$payload['sessionId']),'no CSRF/session data sent to broker');
denied(fn()=>Request::payload($base,'19',str_repeat('d',64),$release,$origin),'session binding');
denied(fn()=>Request::payload($base,'19',$session,$release,'https://office.brebobv.nl'),'production origin');
denied(fn()=>Request::payload($base,'19',$session,$release,'https://office-test.brebobv.nl.evil.invalid'),'lookalike origin');
denied(fn()=>Request::payload($base,'0',$session,$release,$origin),'unverified actor');
foreach ([
    ['request_id'=>'../other'], ['csrf'=>['bad']], ['module'=>'invalid'], ['delivery'=>'deploy'],
    ['description'=>'short'], ['title'=>"Title\ninjected"], ['title'=>str_repeat('x',161)],
    ['delivery'=>'private','description'=>'Run @codex or mention another account'],
    ['delivery'=>'public-consent'], ['delivery'=>'public-consent','public_ack'=>'no']
] as $change) denied(fn()=>Request::payload(array_replace($base,$change),'19',$session,$release,$origin),'invalid input');
verify(Request::payload(array_replace($base,['delivery'=>'public-consent','public_ack'=>'yes']),'19',$session,$release,$origin)['delivery']==='public-consent','explicit public consent');
verify(Request::payload(array_replace($base,['delivery'=>'private']),'19',$session,$release,$origin)['delivery']==='private','private-only route');
verify(Context::forPath('/office-test/calculatie')==='calc','known workbench');
verify(Context::forPath('/office-test/onderhoud')==='mjop','standalone maintenance workbench');
verify(Context::forPath('/office-test/calculatie?customer_id=123')===null,'no query context');
verify(Context::forPath('/office-test/projecten/detail/42')===null,'no dynamic identifiers');
verify(Context::forPath('/office-test/instellingen/ontwikkelen/opdracht')===null,'no recursive drawer');
verify(Context::forPath('/office/calculatie')===null,'production route denied');
$proof=Context::proof('deals',$release,$session);
verify(Context::verify('deals',$proof,$release,$session),'page proof valid');
verify(!Context::verify('lead-detail',$proof,$release,$session),'different screen denied');
verify(!Context::verify('deals',$proof,str_repeat('e',40),$session),'stale release denied');
verify(!Context::verify('deals',$proof,$release,str_repeat('d',64)),'other session denied');
$panel=Context::control('/office-test/crm/verkoopkansen',$session,$release);
verify(str_contains($panel,'data-office-improve-url=')&&str_contains($panel,'aria-expanded="false"')&&str_contains($panel,'page=deals')&&!str_contains($panel,$session),'safe control and no session identifier');
verify(Context::control('/office-test/projecten/detail?id=123',$session,$release)==='','no full URL support');
$contextual=Request::payload($base+['kind'=>'fault'],'19',$session,$release,$origin,'deals');
verify($contextual['page_key']==='deals'&&$contextual['kind']==='fault','verified screen and category in existing request');
denied(fn()=>Request::payload($base,'19',$session,$release,$origin,'calc'),'cross-module page denied');
denied(fn()=>Request::payload($base+['kind'=>'deploy'],'19',$session,$release,$origin,'deals'),'invalid category');
$csp="default-src 'none'; frame-src 'none'; form-action 'self'; frame-ancestors 'none'";
$normal=OfficeTheme::policy($csp);
$panelCsp=OfficeTheme::policy($csp,true);
verify(str_contains($normal,"frame-src 'none'"),'no frame permission on ordinary pages');
verify(str_contains($panelCsp,'frame-src  https://office-test.brebobv.nl/office-test/instellingen/ontwikkelen/opdracht')&&str_contains($panelCsp,"frame-ancestors 'none'")&&str_contains($panelCsp,"form-action 'self'"),'only fixed panel frame source added');
verify(Request::payload($base+['allow_duplicate'=>'yes'],'19',$session,$release,$origin,'deals')['allow_duplicate']===true,'explicit duplicate confirmation');
denied(fn()=>Request::payload($base+['allow_duplicate'=>['yes']],'19',$session,$release,$origin,'deals'),'invalid duplicate confirmation');
$handler=$root.'/public/office-development-request.php';
$source=file_get_contents($handler);
foreach (['OfficeTestSiteAdministratorAccess','brebo_office_test','OfficeSandboxOverview::release','OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED','HTTP_ORIGIN','no-store','htmlspecialchars'] as $gate) verify(str_contains($source,$gate),'handler gate '.$gate);
verify(!preg_match('/\b(?:exec|shell_exec|system|proc_open|passthru)\s*\(/',$source),'no process execution in web handler');
verify(str_contains($source,'OfficeDevelopmentContext::verify')&&str_contains($source,'X-Frame-Options: SAMEORIGIN')&&str_contains($source,"frame-ancestors 'self'")&&str_contains($source,"\$list['page_key']=\$page"),'panel has verified context and scoped listing');
verify(str_contains($source,'Vergelijkbare opdracht gevonden')&&str_contains($source,'data-request-dirty')&&str_contains($source,'Er is nog niets opgeslagen'),'duplicate warning retains draft');
verify(str_contains($source,'tracker_observed_at')&&str_contains($source,'Afsluiting is geen functionele acceptatie of publicatie')&&str_contains($source,'1800'),'tracker freshness and distinct acceptance');
foreach ([
    ['GET','/office','office-test.brebobv.nl','on','enabled','enabled','enabled',404],
    ['POST','/office-test','office.brebobv.nl','on','enabled','enabled','enabled',404],
    ['GET','/office-test','ccsb.brebobv.nl','on','enabled','enabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','off','enabled','enabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','on','disabled','enabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','on','enabled','disabled','enabled',404],
    ['GET','/office-test','office-test.brebobv.nl','on','enabled','enabled','disabled',404],
    ['DELETE','/office-test','office-test.brebobv.nl','on','enabled','enabled','enabled',405],
] as [$method,$mount,$host,$https,$router,$sessionMode,$flag,$expected]) {
    $code='$_SERVER='.var_export(['REQUEST_METHOD'=>$method,'HTTP_HOST'=>$host,'HTTPS'=>$https],true).';';
    foreach (['OFFICE_BASE_PATH'=>$mount,'OFFICE_VPS_TEST_ROUTER_ENABLED'=>$router,'OFFICE_CRM_SESSION_MODE'=>$sessionMode,'OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED'=>$flag] as $key=>$value) $code.='putenv('.var_export($key.'='.$value,true).');';
    $code.='register_shutdown_function(static function(){echo "STATUS=".http_response_code();});require '.var_export($handler,true).';';
    $p=proc_open([PHP_BINARY,'-r',$code],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    verify(is_resource($p),'spawn denial test');
    fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$exit=proc_close($p);
    verify($exit===0&&$out==='STATUS='.$expected&&$err==='','denial before database');
}
verify(str_contains($source,'$statusOnly')&&str_contains($source,'id="office-development-status"')&&str_contains($source,'$method!==\'GET\''),'separate status frame and read-only route');
verify(substr_count($source,'Mijn opdrachten op dit scherm')===1&&str_contains($source,'id="opdracht-'),'single status heading and stable dossier anchor');
echo "OFFICE_DEVELOPMENT_REQUEST_PASS\n";
