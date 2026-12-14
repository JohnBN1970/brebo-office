<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
require_once __DIR__.'/../src/Documents/OfficeMarketMonitorSchema.php';
use Brebo\Office\Documents\{OfficeMarketMonitor as Monitor, OfficeMarketMonitorSchema as Schema};
$dsn=getenv('OFFICE_MARKET_CI_DSN');
if ($dsn!=='mysql:host=127.0.0.1;port=3307;dbname=brebo_office_test;charset=utf8mb4') throw new RuntimeException('Disposable local database required');
$db=new PDO($dsn,getenv('OFFICE_MARKET_CI_USER')?:'',getenv('OFFICE_MARKET_CI_PASSWORD')?:'',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test') throw new RuntimeException('Unsafe database');
$created=[]; $n=0;
$check=static function(bool $ok,string $label)use(&$n):void{++$n;if(!$ok)throw new RuntimeException($label);};
foreach (['OFFICE_BASE_PATH'=>'/office-test','OFFICE_TEST_MARKET_MONITOR_ENABLED'=>'enabled','OFFICE_TEST_MARKET_MONITOR_SCHEMA_VERIFIED'=>'enabled'] as $k=>$v) putenv($k.'='.$v);
try {
    // All fixtures are local; no network calls or real business records.
    foreach ([
        'office_development_migrations'=>'(migration_id VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL)',
        'office_operator_accounts'=>'(id BIGINT PRIMARY KEY,active INTEGER)',
        'office_module_permissions'=>'(operator_id BIGINT,module VARCHAR(64),permission VARCHAR(64))',
    ] as $name=>$definition) {
        $db->exec('CREATE TABLE '.$name.' '.$definition);$created[]=$name;
    }
    $check(Schema::migrate($db,false)==='PENDING','Read-only plan');
    $check(Schema::migrate($db,true)==='VERIFIED','Install');
    $created[]='office_market_imports';$created[]='office_market_publications';
    $check(Schema::migrate($db,true)==='VERIFIED','Idempotent install');
    $db->exec('INSERT INTO office_operator_accounts VALUES (1,1),(2,1),(3,0),(4,1)');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','read'),(1,'market_monitor','import'),(2,'market_monitor','read'),(3,'market_monitor','read'),(3,'market_monitor','import'),(4,'market_monitor','import')");
    $monitor=new Monitor($db);
    $check($monitor->ready(),'Registered runtime schema');
    $check($monitor->allows('1','import') && $monitor->allows('2') && !$monitor->allows('2','import') && !$monitor->allows('3') && !$monitor->allows('4','import'),'Least privilege');
    try {$monitor->importForOperator('2','cbs-bouw',new DateTimeImmutable());throw new LogicException('Unauthorized import');}catch(DomainException){$check(true,'Unauthorized import denied before transport');}
    $method=new ReflectionMethod(Monitor::class,'import');
    $now=new DateTimeImmutable('2026-12-14T08:30:00+01:00');
    $xml='<rss><channel><item><title>Renovatie bron</title><link>https://www.cbs.nl/voorbeeld</link><pubDate>Fri, 11 Dec 2026 10:00:00 +0100</pubDate></item></channel></rss>';
    $first=$method->invoke($monitor,'cbs-bouw',$now,'1',static fn()=>$xml);
    $repeat=$method->invoke($monitor,'cbs-prijzen',$now,'1',static fn()=>$xml);
    $check($first['inserted']===1 && $repeat['inserted']===0,'Idempotent across feeds');
    $rev=$method->invoke($monitor,'cbs-bouw',$now,'1',static fn()=>str_replace('Renovatie bron','Renovatie herzien',$xml));
    $check($rev['inserted']===1 && (int)$db->query('SELECT COUNT(*) FROM office_market_publications')->fetchColumn()===2,'Immutable revisions');
    $failed=$method->invoke($monitor,'cbs-bouw',$now,'1',static function(){throw new RuntimeException('fixture outage');});
    $check($failed['status']==='failed' && $monitor->sourceStatus('1')['cbs-bouw']['status']==='failed','Failure is visible');
    $rows=$monitor->week('2',Monitor::weekEnd($now));
    $check(count($rows)===1 && $rows[0]['title']==='Renovatie herzien','Latest source evidence retained');
    try {$monitor->week('3',Monitor::weekEnd($now));throw new LogicException('Unauthorized read');}catch(DomainException){$check(true,'Inactive account blocked');}
    putenv('OFFICE_TEST_MARKET_MONITOR_ENABLED=disabled');
    $check(!$monitor->ready() && !$monitor->allows('1'),'Disabled fail closed');
    echo "MARKET_MONITOR_DB_PASS=$n\n";
} finally {
    foreach (array_reverse($created) as $name) $db->exec('DROP TABLE '.$name);
}
