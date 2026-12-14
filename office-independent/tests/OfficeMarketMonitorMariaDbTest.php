<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
require_once __DIR__.'/../src/Documents/OfficeMarketMonitorSchema.php';
require_once __DIR__.'/../src/Documents/OfficeMarketIndex.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReview.php';
require_once __DIR__.'/../src/Documents/OfficeMarketWeekReport.php';
require_once __DIR__.'/../src/Documents/OfficePdfWriter.php';
require_once __DIR__.'/../src/Documents/OfficeReportPdfRenderer.php';
use Brebo\Office\Documents\{OfficeMarketMonitor as Monitor, OfficeMarketMonitorSchema as Schema, OfficeMarketIndex as Index, OfficeMarketReview as Review, OfficeMarketWeekReport as WeekReport, OfficeReportPdfRenderer};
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
    $check(Index::migrate($db,false)==='PENDING','Index read-only migration plan');
    $check(Index::migrate($db,true)==='VERIFIED','Index migration');
    $created[]='office_market_index_revisions';
    $check(Index::migrate($db,true)==='VERIFIED','Idempotent index migration');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','index_create'),(1,'market_monitor','index_review'),(2,'market_monitor','index_review')");
    $index=new Index($db);
    $make=static fn(string $component,string $period,string $value,string $scope='maintenance',string $kind='measurement'):array=>[
        'component'=>$component,'scope'=>$scope,'kind'=>$kind,'publisher'=>'Fictieve CBS CI-bron','series'=>'CI '.$component,
        'basis'=>'2020','period'=>$period,'value'=>$value,'source_date'=>'2026-12-10','source_url'=>'https://www.cbs.nl/ci-index',
        'evidence_note'=>'Fictieve CI-index; niet toepassen in echte dossiers.',
    ];
    $getHash=static function(int $id)use($db):string{$q=$db->prepare('SELECT content_sha256 FROM office_market_index_revisions WHERE id=?');$q->execute([$id]);return (string)$q->fetchColumn();};
    $approve=static function(int $id)use($index,$getHash):void{$index->review('2',$id,$getHash($id),'approved','CI bron gecontroleerd');};
    $base=$index->create('1',$make('labor','2026-10','100,0000'),$now);
    $target=$index->create('1',$make('labor','2026-11','105,25'),$now);
    $check($index->create('1',$make('labor','2026-11','105.2500'),$now)===$target,'Identical level idempotent');
    try{$index->review('1',$target,$getHash($target),'approved','Zelf');throw new LogicException('Self review');}catch(DomainException){$check(true,'Self-review blocked');}
    try{$index->create('2',$make('material','2026-11','108'),$now);throw new LogicException('Unauthorized index create');}catch(DomainException){$check(true,'Separate create grant');}
    $approve($base);$approve($target);
    $cost=[];foreach(Index::COMPONENTS as $code=>$label)$cost[$code]=['cents'=>'0','base'=>'','target'=>''];
    $cost['labor']=['cents'=>'10001','base'=>(string)$base,'target'=>(string)$target];
    $scenario=$index->scenario('2','maintenance','2026-10','2026-11',$cost);
    $check($scenario['after_cents']===10526&&$scenario['difference_cents']===525&&$scenario['application_allowed']===false,'Exact half-up cents preview only');
    $cost['material']['cents']='100';
    $check($index->scenario('2','maintenance','2026-10','2026-11',$cost)['after_cents']===null,'Missing component blocks total');
    $cost['material']['cents']='0';
    $check($index->scenario('2','renovation','2026-10','2026-11',$cost)['status']==='blocked','Incompatible scope blocks scenario');
    $newBuild=$index->create('1',$make('labor','2026-11','110','new_build'),$now);$approve($newBuild);
    $cost['labor']['target']=(string)$newBuild;
    $check($index->scenario('2','maintenance','2026-10','2026-11',$cost)['status']==='blocked','New-build index cannot be used for maintenance');
    $revision=$index->create('1',$make('labor','2026-11','107'),$now);
    $cost['labor']['target']=(string)$target;
    $check($index->scenario('2','maintenance','2026-10','2026-11',$cost)['status']==='blocked','Superseded approved index blocked by pending correction');
    try{$index->review('2',$target,$getHash($target),'approved','Oud');throw new LogicException('Stale approval');}catch(DomainException){$check(true,'Stale review blocked');}
    $approve($revision);$cost['labor']['target']=(string)$revision;
    $check($index->scenario('2','maintenance','2026-10','2026-11',$cost)['after_cents']===10701,'New reviewed revision');
    $projection=$index->create('1',$make('labor','2027-01','109','maintenance','forecast'),$now);$approve($projection);
    $cost['labor']['target']=(string)$projection;
    $check($index->scenario('2','maintenance','2026-10','2027-01',$cost)['status']==='forecast_only','Forecast clearly separated');
    $check(count($index->history('1','labor'))===5,'All historical index revisions retained');
    $check(Index::adjust(1,20000,30000)===2,'Exact half-up rounding');
    try{Index::units('1e2');throw new LogicException('Scientific notation accepted');}catch(InvalidArgumentException){$check(true,'Strict decimal parsing');}
    try{$index->history('3');throw new LogicException('Inactive access');}catch(DomainException){$check(true,'Index ACL inactive denied');}
    $rvo=[['type'=>'article','title'=>'SVVE fictieve CI-bron','url'=>'/nieuws/ci-svve','created'=>'2026-12-10T12:00:00+00:00','changed'=>'2026-12-12T12:00:00+00:00']];
    $importRvo=$method->invoke($monitor,'rvo',$now,'1',static fn()=>json_encode($rvo,JSON_THROW_ON_ERROR));
    $check($importRvo['status']==='partial'&&$importRvo['inserted']===1,'RVO coverage remains incomplete');
    $older=[...$rvo[0],'title'=>'SVVE oudere fictieve bron','changed'=>'2026-12-11T12:00:00+00:00'];
    $method->invoke($monitor,'rvo',$now,'1',static fn()=>json_encode([$older],JSON_THROW_ON_ERROR));
    $week=Monitor::weekEnd($now);$weekRows=$monitor->week('2',$week);
    $check(count($weekRows)===2&&$weekRows[0]['title']==='SVVE fictieve CI-bron','Older RVO result cannot replace newer source revision');
    $check(Review::migrate($db,false)==='PENDING','Review read-only migration');
    $check(Review::migrate($db,true)==='VERIFIED','Review migration');
    $created[]='office_market_assessments';$created[]='office_market_week_snapshots';
    $check(Review::migrate($db,true)==='VERIFIED','Review idempotent migration');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','assessment_create'),(1,'market_monitor','assessment_review'),(1,'market_monitor','report_create'),(2,'market_monitor','assessment_review')");
    $review=new Review($db);$source=$weekRows[1];$input=['classification'=>'technical','summary'=>'CI renovatiebron','consequence'=>'Controleer fictieve bouwdelen','action_text'=>'Beoordeel fictief concept','official_url'=>''];
    try{$review->create('1',(int)$source['id'],$source['content_sha256'],[...$input,'classification'=>'definitive_rule']);throw new LogicException('Definitive classification without official source');}catch(InvalidArgumentException){$check(true,'Official reference required');}
    $aid=$review->create('1',(int)$source['id'],$source['content_sha256'],$input);
    $check($review->create('1',(int)$source['id'],$source['content_sha256'],$input)===$aid,'Assessment deduplicated');
    $assessment=$review->history('1',(int)$source['id'])[0];
    try{$review->review('1',$aid,$assessment['content_sha256'],'approved','Self');throw new LogicException('Self approval');}catch(DomainException){$check(true,'Assessment self review denied');}
    try{$review->capture('2',$week,$now);throw new LogicException('Read-only capture');}catch(DomainException){$check(true,'Report capture grant required');}
    $review->review('2',$aid,$assessment['content_sha256'],'approved','CI independent review');
    $snapshotId=$review->capture('1',$week,$now);
    $check($review->capture('1',$week,$now)===$snapshotId,'Identical week evidence idempotent');
    $snapshot=$review->snapshot('2',$week,$snapshotId);
    $check($snapshot['data']['rows'][1]['assessment']['id']===$aid,'Source-linked reviewed consequence in snapshot');
    $report=WeekReport::build($snapshot);
    $check($report['status']==='draft'&&str_contains(json_encode($report,JSON_THROW_ON_ERROR),'Controleer fictieve bouwdelen'),'Existing report contract carries reviewed consequence');
    $pdf=OfficeReportPdfRenderer::render($report,$snapshotId);
    $check(str_starts_with($pdf,'%PDF-'),'Existing report PDF renderer');
    $newAssessment=$review->create('1',(int)$source['id'],$source['content_sha256'],[...$input,'summary'=>'Nieuw CI concept']);
    $method->invoke($monitor,'cbs-bouw',$now,'1',static fn()=>str_replace('Renovatie bron','Renovatie derde bronrevisie',$xml));
    $pending=$db->query('SELECT content_sha256 FROM office_market_assessments WHERE id='.(int)$newAssessment)->fetchColumn();
    try{$review->review('2',$newAssessment,$pending,'approved','Stale');throw new LogicException('Old publication approved');}catch(DomainException){$check(true,'Source revision change blocks pending assessment');}
    $check($review->snapshot('2',$week,$snapshotId)===$snapshot,'Historical weekly snapshot unchanged after reimport');
    putenv('OFFICE_TEST_MARKET_MONITOR_ENABLED=disabled');
    $check(!$monitor->ready() && !$monitor->allows('1'),'Disabled fail closed');
    echo "MARKET_MONITOR_DB_PASS=$n\n";
} finally {
    foreach (array_reverse($created) as $name) $db->exec('DROP TABLE '.$name);
}
