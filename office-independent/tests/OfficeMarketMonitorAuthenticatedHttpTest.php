<?php
declare(strict_types=1);
/** Real native Office session, public controller and disposable MariaDB; no external transport. */
require_once __DIR__.'/../src/Documents/OfficeMarketSchemaChain.php';
use Brebo\Office\Documents\{OfficeMarketMonitor as Monitor,OfficeMarketReview as Review,OfficeMarketSchemaChain as Schema};
$dsn=getenv('OFFICE_MARKET_CI_DSN');
if($dsn!=='mysql:host=127.0.0.1;port=3307;dbname=brebo_office_test;charset=utf8mb4')throw new RuntimeException('Disposable local market database required');
$user=getenv('OFFICE_MARKET_CI_USER')?:'';$password=getenv('OFFICE_MARKET_CI_PASSWORD')?:'';
$db=new PDO($dsn,$user,$password,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('Unsafe database');
$secret=bin2hex(random_bytes(32));
$env=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_MARKET_MONITOR_ENABLED'=>'enabled','OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED'=>'enabled','OFFICE_CL204_CSRF_SECRET'=>$secret,
    'OFFICE_TEST_MARKETING_ENABLED'=>'disabled',
    'OFFICE_TEST_AI_PROPOSALS_ENABLED'=>'disabled','OFFICE_TEST_AI_MARKET_WEEK_ENABLED'=>'disabled',
    'OFFICE_TEST_REPORT_STUDIO_ENABLED'=>'disabled','OFFICE_TEST_AI_MARKET_IMPACT_ENABLED'=>'disabled',
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$password];
foreach($env as $k=>$v)putenv($k.'='.$v);
$dir=sys_get_temp_dir().'/office-market-http-'.bin2hex(random_bytes(8));mkdir($dir,0700);
$process=null;$created=[];$n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
try{
    foreach([
        'office_development_migrations'=>'(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL)',
        'office_operator_accounts'=>'(id BIGINT PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
        'office_operator_sessions'=>'(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT,expires_at DATETIME,revoked_at DATETIME NULL)',
        'office_module_permissions'=>'(operator_id BIGINT,module VARCHAR(64),permission VARCHAR(64))',
    ] as $table=>$definition){$db->exec('CREATE TABLE '.$table.' '.$definition);$created[]=$table;}
    // Register the exact active chain; no index or finance migration.
    $check(Schema::run($db)===['MONITOR'=>'PENDING','REVIEW'=>'PENDING','IMPACT'=>'PENDING'],'Fresh scoped schema plan');
    $check(Schema::run($db,true)===['MONITOR'=>'VERIFIED','REVIEW'=>'VERIFIED','IMPACT'=>'VERIFIED'],'Active schema installed');
    array_push($created,'office_market_imports','office_market_publications','office_market_assessments','office_market_week_snapshots','office_market_impact_proposals');
    $db->exec('INSERT INTO office_operator_accounts VALUES(701,1,1),(702,1,0),(703,1,1),(704,0,1)');
    $db->exec("INSERT INTO office_module_permissions VALUES(701,'market_monitor','read'),(701,'market_monitor','report_create'),(701,'market_monitor','impact_finance_apply'),(701,'market_monitor','index_create'),(702,'market_monitor','read'),(703,'market_monitor','import'),(704,'market_monitor','read')");
    $tokens=[];$q=$db->prepare('INSERT INTO office_operator_sessions VALUES(?,?,?,NULL)');
    foreach([701,702,703,704] as $actor){$tokens[$actor]=bin2hex(random_bytes(32));$q->execute([hash('sha256',$tokens[$actor]),$actor,gmdate('Y-m-d H:i:s',time()+3600)]);}
    $monitor=new Monitor($db);$review=new Review($db);
    $now=new DateTimeImmutable('now');$week=Monitor::weekEnd($now);$date=$week->format('Y-m-d');
    $priorWeek=$week->modify('-7 days');$priorDate=$priorWeek->format('Y-m-d');
    $import=new ReflectionMethod(Monitor::class,'import');
    $import->invoke($monitor,'cbs-bouw',$priorWeek,Monitor::scheduledActor($priorWeek),static fn()=>throw new RuntimeException('CI source failure'));
    $previous=$review->captureScheduled($priorWeek,null,'research_failed');
    $publicationDate=$week->modify('-3 days')->format(DATE_RSS);
    $xml='<rss><channel><item><title>Renovatie CI &lt;script&gt;</title><link>https://www.cbs.nl/ci-onderhoud</link><pubDate>'.$publicationDate.'</pubDate></item></channel></rss>';
    $import->invoke($monitor,'cbs-bouw',$now,Monitor::scheduledActor($now),static fn()=>$xml);
    $import->invoke($monitor,'iplo',$now,Monitor::scheduledActor($now),static fn()=>throw new RuntimeException('CI source failure'));
    $item=['category'=>'materiaal','publication_date'=>$week->modify('-3 days')->format('Y-m-d'),'classification'=>'meting',
        'summary'=>'CI marktontwikkeling <script>','relevance'=>'Onderhoud toetsen','reserve'=>'CI reservering toetsen',
        'lifespan'=>'Onbekend','quality'=>'Geen bewijs','execution'=>'Levertermijn toetsen','action'=>'Actuele offerte vragen',
        'uncertainty'=>'Geen onderhoudsindex vastgesteld','sources'=>[['url'=>'https://www.cbs.nl/ci-onderhoud','title'=>'CI openbare bron']]];
    $research=['status'=>'sources_found','human_review_required'=>true,'search_calls'=>1,'items'=>[$item],'response_sha256'=>str_repeat('a',64)];
    $id=$review->captureScheduled($now,$research,'sources_found');
    $before=$review->snapshot('702',$week,$id);
    $public=realpath(__DIR__.'/../public');$path=Monitor::ROUTE;
    // The monitor retains its own session/read gate even with the CRM Marketing feature off.
    require_once __DIR__.'/../src/Intake/OfficeNavigation.php';
    $navClass=\Brebo\Office\Intake\OfficeNavigation::class;
    $originalCookies=$_COOKIE;
    $originalQuery=$_GET;
    try {
        $_GET=['week'=>$date];
        $_COOKIE=['office_test_session'=>$tokens[702]];
        $menu=$navClass::mainV2($path);
        $check(substr_count($menu,'href="'.$path.'"')===1
            &&str_contains($menu,'aria-current="page" href="'.$path.'">Markt- &amp; Kennismonitor')
            &&preg_match('~<summary aria-current="page"><svg[^>]*>.*?</svg> Marketing</summary>~sU',$menu)===1
            &&!str_contains($menu,'href="/office-test/marketing"'),'Monitor is the active, unique Marketing destination independent of Marketing readiness');
        foreach([703,704,0] as $actor){
            $_COOKIE=isset($tokens[$actor])?['office_test_session'=>$tokens[$actor]]:[];
            $check(!str_contains($navClass::mainV2($path),'href="'.$path.'"'),'Monitor navigation rejects missing read permission or inactive session: '.$actor);
        }
        $_COOKIE=['office_test_session'=>$tokens[702]];
        putenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED=disabled');
        $check(!str_contains($navClass::mainV2($path),'href="'.$path.'"'),'Monitor navigation retains schema gate');
    } finally {
        putenv('OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED=enabled');
        $_COOKIE=$originalCookies;
        $_GET=$originalQuery;
    }
    $router='<?php $_SERVER["HTTPS"]=(($_GET["_case"]??"")==="http")?"off":"on";'
        .'putenv("OFFICE_TEST_MARKET_MONITOR_ENABLED=".(($_GET["_case"]??"")==="disabled"?"disabled":"enabled"));'
        .'require '.var_export($public.'/office-market-monitor.php',true).';';
    file_put_contents($dir.'/router.php',$router);
    $socket=stream_socket_server('tcp://127.0.0.1:0');$address=stream_socket_get_name($socket,false);fclose($socket);
    $env['OFFICE_PUBLIC_HOST']=$address;
    $process=proc_open([PHP_BINARY,'-S',$address,$dir.'/router.php'],[0=>['pipe','r'],1=>['file',$dir.'/server.log','a'],2=>['file',$dir.'/server.log','a']],$pipes,$public,array_merge(getenv(),$env));
    if(!is_resource($process))throw new RuntimeException('HTTP server unavailable');
    fclose($pipes[0]);$started=false;
    for($i=0;$i<100;$i++){if($conn=@stream_socket_client('tcp://'.$address,$errno,$errstr,0.1)){fclose($conn);$started=true;break;}usleep(50000);}
    $check($started,'HTTP server startup');
    $request=static function(int $actor,string $url,?array $post=null,?string $origin=null)use($address,$tokens):array{
        $h=curl_init('http://'.$address.$url);$headers=['Connection: close'];
        if(isset($tokens[$actor]))$headers[]='Cookie: office_test_session='.$tokens[$actor];
        if($post!==null){$headers[]='Origin: '.($origin??'https://'.$address);$headers[]='Content-Type: application/x-www-form-urlencoded';curl_setopt($h,CURLOPT_POST,true);curl_setopt($h,CURLOPT_POSTFIELDS,http_build_query($post,'','&',PHP_QUERY_RFC3986));}
        curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers]);
        $body=curl_exec($h);if($body===false)throw new RuntimeException('Local HTTP transport: '.curl_error($h));
        $status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);$type=(string)curl_getinfo($h,CURLINFO_CONTENT_TYPE);curl_close($h);
        return [$status,$body,$type];
    };
    $url=$path.'?week='.$date;$pdf=$url.'&snapshot='.$id.'&format=pdf';
    $check($request(0,$url)[0]===302,'Anonymous GET rejected');
    $check($request(703,$url)[0]===403,'Import grant alone cannot read weekly research');
    $check($request(704,$url)[0]===302,'Inactive account rejected');
    $check($request(702,$url.'&_case=http')[0]===403,'HTTPS boundary');
    $check($request(702,$url.'&_case=disabled')[0]===404,'Feature flag boundary');
    [$status,$html]=$request(702,$url);
    $check($status===200&&str_contains($html,'Wekelijkse sectorupdate')&&str_contains($html,'CI marktontwikkeling &lt;script&gt;')
        &&str_contains($html,'CI reservering toetsen')&&str_contains($html,'Actuele offerte vragen')
        &&str_contains($html,'https://www.cbs.nl/ci-onderhoud')&&!str_contains($html,'<script>'),'Actual authorized view renders escaped, cited practical advice');
    $check(str_contains($html,'Bronuitval')&&str_contains($html,'Dekking van deze editie')&&str_contains($html,'onafhankelijk te controleren'),'Source failure and limits visible in current edition');
    $reportPosition=strpos($html,'id="weekrapport"');
    $registerPosition=strpos($html,'<details class="office-dash-panel"><summary>Bronnenregister');
    $check($reportPosition!==false&&$registerPosition!==false&&$reportPosition<$registerPosition,'Management report precedes the initially collapsed technical source register');
    $check(!str_contains($html,'name="action" value="report_capture"')&&!str_contains($html,'value="impact_finance_apply"'),'Reader has no write or retired apply control');
    [$status,$body,$type]=$request(702,$pdf);
    $check($status===200&&str_starts_with($body,'%PDF-')&&str_starts_with($type,'application/pdf'),'Actual PDF route');
    $check($request(703,$pdf)[0]===403&&$request(0,$pdf)[0]===302,'PDF inherits native session and read grant');
    $check($request(702,$path.'?week='.$priorDate.'&snapshot='.$id.'&format=pdf')[0]===409,'Cross-week PDF denied');
    [$status,$history]=$request(702,$path.'?week='.$priorDate);
    $check($status===200&&str_contains($history,'Automatische inhoudsanalyse mislukt')&&!str_contains($history,'CI marktontwikkeling'),'Historical edition stays distinct');
    $check($request(702,$path.'?week='.$priorDate.'&snapshot='.$previous.'&format=pdf')[0]===200,'Historical PDF readable');
    $check($request(702,$path.'?week='.$week->modify('+7 days')->format('Y-m-d'))[0]===400,'Future week denied');
    [$status,$manager]=$request(701,$url);
    $check($status===200&&str_contains($manager,'name="action" value="report_capture"'),'Authorized existing report capture action');
    $csrf=Monitor::csrf(hash('sha256',$tokens[701]),$secret);
    $readerCsrf=Monitor::csrf(hash('sha256',$tokens[702]),$secret);
    $post=['action'=>'report_capture','csrf'=>$csrf];
    $check($request(0,$url,$post)[0]===401,'Anonymous POST rejected');
    $check($request(702,$url,['action'=>'report_capture','csrf'=>$readerCsrf])[0]===403,'Reader cannot capture report');
    $check($request(702,$url,$post)[0]===403,'Session-bound CSRF enforced');
    $check($request(701,$url,$post,'https://attacker.invalid')[0]===403,'Foreign origin denied');
    foreach(['impact_finance_apply','impact_maintenance_apply','impact_calc_apply','impact_dmjop_apply','index_create','impact_finance_create'] as $retired)
        $check($request(701,$url,['action'=>$retired,'csrf'=>$csrf])[0]===400,'Retired action rejected even with legacy grant: '.$retired);
    $check((int)$db->query('SELECT COUNT(*) FROM office_market_week_snapshots')->fetchColumn()===2,'Rejected actions did not write');
    $check($request(701,$url,$post)[0]===303,'Existing authorized manual snapshot route');
    $check($request(701,$url,$post)[0]===303&&(int)$db->query('SELECT COUNT(*) FROM office_market_week_snapshots')->fetchColumn()===3,'Manual report capture idempotent');
    $check($review->latestScheduled('702',$week)===$before,'Manual capture does not replace automatic edition');
    $db->exec("DELETE FROM office_module_permissions WHERE operator_id=702 AND module='market_monitor' AND permission='read'");
    $check($request(702,$url)[0]===403&&$request(702,$pdf)[0]===403,'Revoked read permission immediate');
    $db->exec("UPDATE office_operator_sessions SET revoked_at=UTC_TIMESTAMP() WHERE operator_id=701");
    $check($request(701,$url)[0]===302,'Revoked session immediate');
    foreach(['office_market_index_revisions','office_market_impact_finance'] as $table){
        $q=$db->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');$q->execute([$table]);
        $check((int)$q->fetchColumn()===0,'No retired schema created: '.$table);
    }
    echo "MARKET_MONITOR_AUTH_HTTP_PASS=$n\n";
}catch(Throwable $e){fwrite(STDERR,substr((string)@file_get_contents($dir.'/server.log'),-3000)."\n");throw $e;}
finally{
    if(is_resource($process)){proc_terminate($process);proc_close($process);}
    foreach(array_reverse($created) as $table)$db->exec('DROP TABLE '.$table);
    foreach(glob($dir.'/*')?:[] as $file)unlink($file);
    rmdir($dir);
}
