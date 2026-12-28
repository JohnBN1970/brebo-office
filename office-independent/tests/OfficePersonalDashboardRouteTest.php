<?php
declare(strict_types=1);
$fixtureDirectory=null;
if($argc>1){
  if($argc!==3||$argv[1]!=='--fixtures')throw new InvalidArgumentException('Usage: php OfficePersonalDashboardRouteTest.php [--fixtures DIRECTORY]');
  $fixtureDirectory=$argv[2];
  if(!is_dir($fixtureDirectory)&&!mkdir($fixtureDirectory,0700,true))throw new RuntimeException('Cannot create dashboard fixture directory');
  $fixtureDirectory=realpath($fixtureDirectory);
  if($fixtureDirectory===false||!is_writable($fixtureDirectory))throw new RuntimeException('Dashboard fixture directory is not writable');
}
$saveFixture=static function(string $name,string $html)use($fixtureDirectory):void{
  if($fixtureDirectory===null)return;
  // Captured HTTP output uses only the isolated accounts and data below. The
  // fixture database and session are destroyed before this test completes.
  $annotation="<!-- COMPANYCONTROL TEST FIXTURE: fictitious data; no live account or credentials. -->\n";
  if(file_put_contents($fixtureDirectory.'/'.$name.'.html',$annotation.$html)===false)throw new RuntimeException('Cannot save dashboard browser fixture');
};
$source = file_get_contents(dirname(__DIR__) . '/public/office-personal-dashboard.php');
if (!is_string($source)) throw new RuntimeException('Dashboard entrypoint missing');
foreach ([
  "REQUEST_METHOD", "OFFICE_BASE_PATH", "OFFICE_PERSONAL_DASHBOARD_ENABLED",
  "OFFICE_CRM_SESSION_MODE", "OFFICE_PUBLIC_HOST", "currentOperator()",
  "office_operator_accounts", "active = 1", "Cache-Control", "Content-Security-Policy",
  "OFFICE_INTAKE_PDO_DSN",
] as $required) {
  if (!str_contains($source, $required)) throw new RuntimeException('Missing dashboard security gate: '.$required);
}
if (str_contains($source, "\$_GET['operator_id']") || str_contains($source, "\$_POST['operator_id']")) {
  throw new RuntimeException('Browser-supplied operator identity is prohibited');
}
echo "Personal dashboard route security contract passed\n";

// Exercise the real authenticated handler. A syntactically valid page can still
// stop halfway through the builder when widget state overwrites saved-board state.
$dir=sys_get_temp_dir().'/office-dashboard-http-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
$db=new PDO('sqlite:'.$dir.'/fixture.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
  CREATE TABLE office_operator_sessions(token_hash TEXT PRIMARY KEY,operator_id TEXT,expires_at TEXT,revoked_at TEXT);
  CREATE TABLE office_projects(id INTEGER PRIMARY KEY,title TEXT,status TEXT);
  CREATE TABLE office_project_memberships(operator_id INTEGER,project_id INTEGER,permission TEXT);
  CREATE TABLE office_dashboard_preferences(operator_id INTEGER PRIMARY KEY,layout_json TEXT);
  CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
  INSERT INTO office_operator_accounts VALUES(17,1,1),(18,1,1);
  INSERT INTO office_projects VALUES(1,'Fictief dashboardproject','active'),(2,'Privéproject van een ander','active');
  INSERT INTO office_project_memberships VALUES(17,1,'read'),(18,2,'read');");
require_once __DIR__.'/../src/Strategy/OfficeStrategy.php';
$strategyColumns=array_map(static fn($c)=>$c.($c==='revision'||$c==='plan_year'?' INTEGER':' TEXT'),\Brebo\Office\Strategy\OfficeStrategy::COLUMNS);
$db->exec('CREATE TABLE office_strategy_revisions('.implode(',',$strategyColumns).',PRIMARY KEY(dossier_id,revision))');
$db->exec("INSERT INTO office_operator_accounts VALUES(19,1,0)");
foreach([17,18] as $operator)foreach(['read','edit','review','publish'] as $permission)$db->prepare("INSERT INTO office_module_permissions VALUES(?,'strategy',?)")->execute([$operator,$permission]);
$token=bin2hex(random_bytes(32));
$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
$q->execute([hash('sha256',$token),'17',gmdate('Y-m-d H:i:s',time()+3600)]);
$reviewToken=bin2hex(random_bytes(32));$staffToken=bin2hex(random_bytes(32));
$q->execute([hash('sha256',$reviewToken),'18',gmdate('Y-m-d H:i:s',time()+3600)]);
$q->execute([hash('sha256',$staffToken),'19',gmdate('Y-m-d H:i:s',time()+3600)]);
$preferences=json_encode(['version'=>2,'boards'=>[
  'main'=>['name'=>'Mijn privé-indeling','columns'=>2,'widgets'=>['projects','planned']],
  'second'=>['name'=>'Tweede indeling','columns'=>1,'widgets'=>['projects']],
]],JSON_THROW_ON_ERROR);
$q=$db->prepare('INSERT INTO office_dashboard_preferences VALUES(?,?)');
$q->execute([17,$preferences]);
$public=realpath(__DIR__.'/../public');
$decoration=$fixtureDirectory===null?'':'require '.var_export(dirname($public).'/src/Intake/OfficeNavigation.php',true).'; \\Brebo\\Office\\Intake\\OfficeNavigation::register(); ';
file_put_contents($dir.'/router.php','<?php $_SERVER["HTTPS"]="on"; if(isset($_GET["presentation_fixture"]))putenv("OFFICE_FINANCE_PRESENTATION_MODE=enabled"); '.$decoration.'require (parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH)==="/office-test/directie"?'.var_export($public.'/office-strategy.php',true).':'.var_export($public.'/office-personal-dashboard.php',true).');');
$socket=stream_socket_server('tcp://127.0.0.1:0');
$address=stream_socket_get_name($socket,false);
fclose($socket);
$env=array_merge(getenv(),[
  'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,
  'OFFICE_PERSONAL_DASHBOARD_ENABLED'=>'enabled','OFFICE_DASHBOARD_PREFERENCES_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_CRM_SESSION_MODE'=>'enabled','OFFICE_INTAKE_PDO_DSN'=>'sqlite:'.$dir.'/fixture.sqlite',
  'OFFICE_INTAKE_DB_USER'=>'','OFFICE_INTAKE_DB_PASSWORD'=>'',
  'OFFICE_DASHBOARD_CSRF_SECRET'=>bin2hex(random_bytes(32)),
  'OFFICE_TEST_STRATEGY_ENABLED'=>'enabled','OFFICE_TEST_STRATEGY_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_PRIVATE_ROOT'=>dirname($public),'OFFICE_TEST_NAV_V2_ENABLED'=>'enabled','OFFICE_LOGIN_ENABLED'=>'enabled',
  'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only',
  'OFFICE_FINANCE_ENABLED'=>'enabled','OFFICE_FINANCE_SCHEMA_VERIFIED'=>'enabled',
  'OFFICE_FINANCE_CENTER_ENABLED'=>'disabled','OFFICE_FINANCE_PRESENTATION_MODE'=>'disabled',
]);
$process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,$env);
if(!is_resource($process))throw new RuntimeException('Cannot start dashboard fixture server');
$must=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
try{
  fclose($pipes[0]);
  for($i=0;$i<100;$i++){
    $conn=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1);
    if($conn){fclose($conn);break;}
    usleep(50000);
  }
  $request=static function(string $query,?string $cookie,array|null $post=null,?string $origin=null,string $route='/office-test/mijn-dashboard')use($address):array{
    $headers=$cookie===null?[]:['Cookie: office_test_session='.$cookie];
    if($post!==null){$headers[]='Content-Type: application/x-www-form-urlencoded';$headers[]='Origin: '.($origin??'https://'.$address);}
    $context=stream_context_create(['http'=>['method'=>$post===null?'GET':'POST','ignore_errors'=>true,'follow_location'=>0,'timeout'=>5,'header'=>implode("\r\n",$headers),'content'=>$post===null?'':http_build_query($post)]]);
    $body=file_get_contents('http://'.$address.$route.'?'.$query,false,$context);
    preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$match);
    return [(int)($match[1]??0),(string)$body,$http_response_header??[]];
  };
  [$status,$html,$headers]=$request('view=builder',$token);
  $must($status===200&&str_contains($html,'</html>'),'Builder failed to render a complete authenticated page');
  $must(str_contains($html,'value="Mijn privé-indeling"')&&str_contains($html,'Tweede indeling'),'Saved dashboards disappeared while rendering KPI cards');
  $must(str_contains($html,'name="revision" value="'.hash('sha256',$preferences).'"'),'Builder lost its revision after rendering cards');
  $must((bool)preg_match('/name="csrf" value="([a-f0-9]{64})"/',$html,$csrf),'Builder lost its CSRF token');
  $must(str_contains($html,'data-data-state="unavailable"')&&str_contains($html,'Bron niet beschikbaar'),'Missing planning source must remain unavailable');
  $must(str_contains($html,'href="/office-test/assets/office-dashboard.css"')&&!str_contains($html,'<style>'),'Dashboard must load its external stylesheet');
  $must(str_contains(implode(' ',$headers),"style-src 'self'"),'Dashboard CSP blocks its stylesheet');
  $must(!str_contains($html,'Privéproject van een ander'),'Another operator project leaked into the dashboard');
  $saveFixture('builder',$html);

  foreach(['projects','quality','wallboard'] as $view){
    [$status,$html]=$request('view='.$view,$token);
    $must($status===200&&str_contains($html,'</html>'),'Incomplete authenticated '.$view.' dashboard');
    if($view==='projects'){
      $must(str_contains($html,'id="arbeid-kpi"')&&str_contains($html,'office-main-week-chart'),'Primary portfolio hours not on projects dashboard');
      $must(!str_contains($html,'id="financiele-kpis"'),'Main dashboard bypassed the finance grant');
    }
    $saveFixture($view,$html);
  }
  [$status,$html]=$request('view=wallboard',$token);
  $must(str_contains($html,'data-boards="main,second"'),'Wallboard lost its saved dashboard identifiers');
  $must(str_contains($html,'Fictief dashboardproject'),'Authorized project title not visible');
  $must(!str_contains($html,'Privéproject van een ander')&&!str_contains($html,'Mijn privé-indeling'),'Wallboard leaked private data');
  [$status,$body]=$request('view=wallboard&format=json',$token);
  $payload=json_decode($body,true,512,JSON_THROW_ON_ERROR);
  $must($status===200&&array_column($payload['widgets'],'id')===['projects'],'Monitor exposed private planned-hours widget');
  $must($payload['widgets'][0]['state']==='available'&&$payload['widgets'][0]['value']==='1','Monitor failed to preserve the known value and state');

  [$status]=$request('view=finance',$token);
  $must($status===403,'CRM access incorrectly granted Finance access');
  $db->exec("INSERT INTO office_module_permissions VALUES(17,'finance','read')");
  $db->exec("CREATE TABLE office_test_site_administrators(operator_id INTEGER PRIMARY KEY)");
  $db->exec("INSERT INTO office_test_site_administrators VALUES(17)");

  // Real native invoice reads produce chart data and a long currency value in
  // the browser fixture; no financial markup or totals are invented by a test.
  $db->exec('CREATE TABLE office_finance_sales_invoice(id INTEGER PRIMARY KEY,operator_id INTEGER,office_project_id INTEGER,invoice_date TEXT,due_date TEXT,net_cents INTEGER,gross_cents INTEGER,paid_cents INTEGER,status TEXT,invoice_number TEXT)');
  $invoice=$db->prepare('INSERT INTO office_finance_sales_invoice VALUES(?,?,?,?,?,?,?,?,?,?)');
  $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Amsterdam'));
  $invoice->execute([1,17,1,$today->format('Y').'-01-01',$today->format('Y').'-01-01',123456789,149382715,10000000,'sent','TEST-FAKE-001']);
  $invoice->execute([2,17,1,$today->format('Y-m-d'),$today->modify('+30 days')->format('Y-m-d'),100000,121000,0,'draft',null]);
  [$status,$html]=$request('view=finance',$token);
  $must($status===200&&str_contains($html,'</html>'),'Authorized Finance dashboard did not render');
  $must(str_contains($html,'href="/office-test/assets/office-finance-dashboard.css"'),'Embedded Finance dashboard lost its external styles');
  $must(str_contains($html,'Financieel overzicht')&&substr_count($html,'aria-label="Financiële stuurinformatie"')===1,'Primary Finance overview duplicated or lost');
  $must(!str_contains($html,'Inkoop en conceptfacturen')&&!str_contains($html,'class="office-dash-card"'),'Supplementary cards pushed down or duplicated the primary Finance overview');
  $must(substr_count($html,'<span>Conceptfacturen</span>')===1,'Draft invoice figure appears more than once');
  $tabsEnd=strpos($html,'</nav>',strpos($html,'aria-label="Dashboards"'))+strlen('</nav>');
  $financeStart=strpos($html,'<div class="fd" aria-label="Financiële stuurinformatie">');
  $must($financeStart!==false&&trim(substr($html,$tabsEnd,$financeStart-$tabsEnd))==='','Primary financial overview must follow the dashboard tabs directly');
  $must(!str_contains($html,'office-dash-status-track'),'Finance dashboard repeats its debtor chart');
  $must(str_contains($html,'€ 1.234.567,89')&&str_contains($html,'class="fd-donut"'),'Native invoice fixture did not produce its real amount and debtor chart');
  $saveFixture('finance',$html);
  [$status,$html]=$request('view=finance&presentation_fixture=1',$token);
  $must($status===200&&str_contains($html,'Financiële bedragen en grafieken zijn afgeschermd.')&&!str_contains($html,'class="office-dash-card"')&&!str_contains($html,'class="fd-kpis"'),'Presentation mode leaked Finance cards');

  $post=['csrf'=>$csrf[1],'revision'=>hash('sha256',$preferences),'name'=>'Fictieve test','columns'=>'2','widgets'=>['projects']];
  [$status]=$request('view=builder',$token,array_replace($post,['csrf'=>'invalid']));
  $must($status===403,'Builder accepted invalid CSRF');
  [$status]=$request('view=builder',$token,$post,'https://untrusted.invalid');
  $must($status===403,'Builder accepted another origin');
  [$status]=$request('view=builder',$token,array_replace($post,['revision'=>str_repeat('0',64)]));
  $must($status===409,'Builder accepted stale revision');

  // Directie and the employee projection have separate authorization and payloads.
  $strategy='/office-test/directie';$y=(int)(new DateTimeImmutable('today',new DateTimeZone('Europe/Amsterdam')))->format('Y');
  [$status]=$request('year='.$y,$staffToken,null,null,$strategy);
  $must($status===403,'Staff could read private strategy workspace');
  [$status,$html]=$request('new=1&year='.$y,$token,null,null,$strategy);
  $must($status===200&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$html,$stCsrf)&&preg_match('~action="/office-test/directie\?id=([a-f0-9]{32})"~',$html,$stId),'Strategy creation form incomplete');
  $sid=$stId[1];$stPost=['csrf'=>$stCsrf[1],'revision'=>'0','action'=>'save','kind'=>'business','year'=>(string)$y,'title'=>'PRIVE FICTIEF DOSSIER 987654','owner'=>'FICTIEVE EIGENAAR','goal'=>'PRIVE MARGE 99999','milestone_text'=>"Website gereed|$y-01-01|$y-12-31|||||ja"];
  [$status]=$request('id='.$sid,$token,array_replace($stPost,['csrf'=>'invalid']),null,$strategy);$must($status===403,'Strategy CSRF accepted');
  [$status]=$request('id='.$sid,$token,$stPost,'https://untrusted.invalid',$strategy);$must($status===403,'Strategy foreign origin accepted');
  [$status]=$request('id='.$sid,$token,$stPost,null,$strategy);$must($status===303,'Strategy draft save failed');
  [$status,$html]=$request('id='.$sid,$token,null,null,$strategy);$must($status===200&&str_contains($html,'PRIVE FICTIEF DOSSIER 987654'),'Strategy draft did not reopen');
  $decision=['csrf'=>$stCsrf[1],'revision'=>'1','action'=>'submit','reason'=>'Fictieve toets','confirmed'=>'yes'];
  [$status]=$request('id='.$sid,$token,$decision,null,$strategy);$must($status===303,'Strategy submit failed');
  [$status]=$request('id='.$sid,$token,array_replace($decision,['revision'=>'2','action'=>'approve']),null,$strategy);$must($status===422,'Strategy self-approval accepted');
  [$status,$html]=$request('id='.$sid,$reviewToken,null,null,$strategy);$must($status===200&&preg_match('/name="csrf" value="([a-f0-9]{64})"/',$html,$reviewCsrf),'Reviewer form missing');
  [$status]=$request('id='.$sid,$reviewToken,array_replace($decision,['csrf'=>$reviewCsrf[1],'revision'=>'2','action'=>'approve']),null,$strategy);$must($status===303,'Independent strategy review failed');
  [$status]=$request('id='.$sid,$token,array_replace($decision,['revision'=>'3','action'=>'release']),null,$strategy);$must($status===303,'Strategy release failed');
  $query='view=wallboard&mode=strategy&year='.$y;
  [$status,$html]=$request($query,$staffToken);$must($status===200&&str_contains($html,'Website gereed')&&str_contains($html,'data-strategy-board')&&!str_contains($html,'987654')&&!str_contains($html,'99999')&&!str_contains($html,$sid),'Employee HTML leaked private strategy fields');
  [$status,$body]=$request($query.'&format=json',$staffToken);$proj=json_decode($body,true,512,JSON_THROW_ON_ERROR);
  $must($status===200&&count($proj['rows'])===1&&!isset($proj['widgets'])&&!str_contains($body,'987654')&&!str_contains($body,$sid),'Employee JSON leaked private plan or KPI fields');
  [$status]=$request($query.'&format=json',null);$must($status===401,'Anonymous strategic wallboard exposed');
  [$status]=$request('id='.$sid,$token,array_replace($decision,['revision'=>'4','action'=>'withdraw']),null,$strategy);$must($status===303,'Strategy withdrawal failed');
  [$status,$body]=$request($query.'&format=json',$staffToken);$must($status===200&&json_decode($body,true)['rows']===[],'Withdrawn release remained visible');
  $db->exec('DELETE FROM office_project_memberships WHERE operator_id=17');
  [$status,$html]=$request('view=builder',$token);
  $must($status===200&&str_contains($html,'data-data-state="zero"')&&str_contains($html,'Nul voor deze selectie'),'Measured zero was not distinguished from a missing source');
  $must(!str_contains($html,'Geen waarde geregistreerd'),'Measured zero was described as missing registration');
  $must(str_contains($html,'name="widgets[]" value="creditors"')&&str_contains($html,'name="widgets[]" value="drafts"'),'Supplementary Finance widgets disappeared from the dashboard builder');
  $saveFixture('builder-zero',$html);
  [$status,$html]=$request('view=projects',$token);
  $must($status===200&&str_contains($html,'geen projecten binnen jouw huidige toegang'),'Empty project scope was described as unavailable data');
  $saveFixture('projects-zero',$html);
  [$status]=$request('view=builder',null);
  $must($status===302,'Anonymous dashboard was not redirected');
  $db->exec("UPDATE office_operator_sessions SET revoked_at='2000-01-01 00:00:00'");
  [$status]=$request('view=wallboard&format=json',$token);
  $must($status===401,'Revoked wallboard session still returned data');
  $log=(string)file_get_contents($dir.'/server.log');
  $must(!preg_match('/(?:Fatal error|Warning|Uncaught)/',$log),'Dashboard handler produced a runtime error');
  echo "Dashboard authenticated HTTP regression: PASS\n";
}finally{
  proc_terminate($process);proc_close($process);
  $db=null;
  foreach(glob($dir.'/*') as $file)unlink($file);
  rmdir($dir);
}
