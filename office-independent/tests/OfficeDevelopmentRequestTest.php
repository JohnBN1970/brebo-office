<?php
declare(strict_types=1);
$root=dirname(__DIR__);
require_once $root.'/src/Approval/OfficeDevelopmentRequest.php';
use Brebo\Office\Approval\OfficeDevelopmentRequest as Request;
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
verify($payload===['action'=>'submit','id'=>$id,'actor'=>'19','release'=>$release,'module'=>'CRM','title'=>'Nieuw overzicht','description'=>"Toon fictieve dossiers.\nMaak het overzicht duidelijk.",'delivery'=>'local'],'normalized local request');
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
$handler=$root.'/public/office-development-request.php';
$source=file_get_contents($handler);
foreach (['OfficeTestSiteAdministratorAccess','brebo_office_test','OfficeSandboxOverview::release','OFFICE_TEST_DEVELOPMENT_REQUESTS_ENABLED','HTTP_ORIGIN','no-store','htmlspecialchars'] as $gate) verify(str_contains($source,$gate),'handler gate '.$gate);
verify(!preg_match('/\b(?:exec|shell_exec|system|proc_open|passthru)\s*\(/',$source),'no process execution in web handler');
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
echo "OFFICE_DEVELOPMENT_REQUEST_PASS\n";
