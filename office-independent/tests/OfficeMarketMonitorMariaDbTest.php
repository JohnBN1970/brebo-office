<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
require_once __DIR__.'/../src/Documents/OfficeMarketMonitorSchema.php';
require_once __DIR__.'/../src/Documents/OfficeMarketIndex.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReview.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpact.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpactView.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpactFinance.php';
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
    $impactClass=\Brebo\Office\Documents\OfficeMarketImpact::class;
    $check($impactClass::migrate($db,false)==='PENDING','Impact migration plan');
    $check($impactClass::migrate($db,true)==='VERIFIED','Impact migration apply');
    $created[]='office_market_impact_proposals';
    $check($impactClass::migrate($db,true)==='VERIFIED','Impact migration idempotent');
    foreach([
        'office_projects'=>'(id BIGINT PRIMARY KEY,code VARCHAR(50),title VARCHAR(100),status VARCHAR(20))',
        'office_project_memberships'=>'(project_id BIGINT,operator_id BIGINT,permission VARCHAR(20))'
    ] as $name=>$def){$db->exec('CREATE TABLE '.$name.' '.$def);$created[]=$name;}
    $db->exec("INSERT INTO office_projects VALUES (10,'CI-ONLY','Private CI title','active')");
    $db->exec("INSERT INTO office_project_memberships VALUES (10,1,'manage'),(10,2,'manage'),(10,3,'manage')");
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','impact_create'),(1,'market_monitor','impact_review'),(2,'market_monitor','impact_review')");
    foreach(['OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MARKET_IMPACT_ENABLED','OFFICE_TEST_AI_MARKET_IMPACT_PRIVACY_VERIFIED'] as $flag)putenv($flag.'=enabled');
    putenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED=disabled');
    $calls=0;
    $answer=static function(array $payload)use(&$calls,$check):array{
        ++$calls;$check($payload['candidates']===[['ref'=>'r1','kind'=>'project','label'=>'Project (status: active)']],'Minimal aliased projection');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['source_sha256'=>$payload['source_sha256'],'context_sha256'=>$payload['context_sha256']],
            'marketImpact'=>['human_review_required'=>true,'limitations'=>'Fictieve CI-uitkomst','findings'=>[['ref'=>'r1','relevance'=>'possible','financial_direction'=>'unknown',
            'quality'=>'Toetsen','lifespan'=>'Onbekend','execution'=>'Controleren','reason'=>'Fictieve bron','next_check'=>'Controleer toepasselijkheid']]]];
    };
    $impact=new $impactClass($db,$answer);$pub=(int)$source['id'];$session='fixture-session';$secret=str_repeat('s',32);
    $p=$impact->preview('1',$pub,'project',10,0,$session,$secret);
    $check($calls===0,'Preview does not call provider');
    $view=\Brebo\Office\Documents\OfficeMarketImpactView::preview($p,[],'fixture-csrf','/office-test/beheer/marktmonitor?week=2026-12-14');
    $check(str_contains($view,'name="consent"')&&str_contains($view,'name="ticket"')&&str_contains($view,'name="action" value="impact_request"')&&!str_contains($view,'Private CI title'),'Explicit preview form excludes private project title');
    try{$impact->request('1',$pub,'project',10,0,$session,$secret,$p['ticket'],false);throw new LogicException('No consent');}catch(DomainException){$check(true,'Consent required');}
    try{$impact->request('1',$pub,'project',10,0,'different',$secret,$p['ticket'],true);throw new LogicException('Invalid session');}catch(DomainException){$check(true,'Preview bound to session');}
    try{$impact->preview('2',$pub,'project',10,0,$session,$secret);throw new LogicException('No create grant');}catch(DomainException){$check(true,'Separate impact create grant');}
    $db->exec("UPDATE office_projects SET title='Changed before consent' WHERE id=10");
    try{$impact->request('1',$pub,'project',10,0,$session,$secret,$p['ticket'],true);throw new LogicException('Stale preview');}catch(DomainException){$check(true,'Stale preview rejected before transport');}
    $check($calls===0,'No external call on denied preview');
    $p=$impact->preview('1',$pub,'project',10,0,$session,$secret);
    $changing=new $impactClass($db,static function(array $payload)use($db,$answer):array{$result=$answer($payload);$db->exec("UPDATE office_projects SET title='Changed during call' WHERE id=10");return $result;});
    try{$changing->request('1',$pub,'project',10,0,$session,$secret,$p['ticket'],true);throw new LogicException('Stale response');}catch(DomainException){$check(true,'Dossier change during AI prevents persistence');}
    $check((int)$db->query('SELECT COUNT(*) FROM office_market_impact_proposals')->fetchColumn()===0,'No stale proposal persisted');
    $p=$impact->preview('1',$pub,'project',10,0,$session,$secret);
    $iid=$impact->request('1',$pub,'project',10,0,$session,$secret,$p['ticket'],true);
    $check($impact->request('1',$pub,'project',10,0,$session,$secret,$p['ticket'],true)===$iid&&$calls===2,'Exact repeat does not call provider twice');
    $ir=$impact->read('2',$iid);$check($ir['status']==='pending'&&$ir['current'],'Proposal persisted pending');
    $render=\Brebo\Office\Documents\OfficeMarketImpactView::proposal($ir,true,'fixture-csrf','/office-test/beheer/marktmonitor?week=2026-12-14','2');
    $check(str_contains($render,'name="action" value="impact_review"')&&str_contains($render,'Geen vastgesteld impactbedrag'),'Review view separates suggestion and amount');
    $own=\Brebo\Office\Documents\OfficeMarketImpactView::proposal($ir,true,'fixture-csrf','/office-test/beheer/marktmonitor','1');
    $check(!str_contains($own,'name="action" value="impact_review"'),'No self-review button');
    try{$impact->review('1',$iid,$ir['content_sha256'],'approved','Zelf');throw new LogicException('Self review');}catch(DomainException){$check(true,'Self-review blocked');}
    try{$impact->read('3',$iid);throw new LogicException('Inactive');}catch(DomainException){$check(true,'Inactive access blocked');}
    $impact->review('2',$iid,$ir['content_sha256'],'approved','Fictieve onafhankelijke beoordeling');
    $check($impact->read('1',$iid)['status']==='approved'&&$db->query('SELECT title FROM office_projects WHERE id=10')->fetchColumn()==='Changed during call','Approval never changes project');
    $financeClass=\Brebo\Office\Documents\OfficeMarketImpactFinance::class;
    $check($financeClass::migrate($db,false)==='PENDING','Financial migration plan');
    $check($financeClass::migrate($db,true)==='VERIFIED','Financial migration apply');
    $created[]='office_market_impact_finance';
    $check($financeClass::migrate($db,true)==='VERIFIED','Financial migration repeat');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','impact_finance_create'),(1,'market_monitor','impact_finance_review'),(2,'market_monitor','impact_finance_review')");
    $financial=new $financeClass($db);
    $raw=[];foreach(Index::COMPONENTS as $code=>$name)$raw[$code]=['cents'=>'0','base'=>'','target'=>''];
    $raw['labor']=['cents'=>'10001','base'=>(string)$base,'target'=>(string)$revision];
    $item=['kind'=>'line','baseline_cents'=>10001,'component_cents'=>['labor'=>10001,'material'=>0,'equipment'=>0,'subcontract'=>0,'other'=>0]];
    $raw['labor']['cents']='999999';$inputs=$financeClass::amounts($item,$raw);
    $check($inputs['labor']['cents']===10001,'Canonical Calc cost cannot be changed by form');
    $check($index->scenario('2','maintenance','2026-10','2026-11',$inputs)['after_cents']===10701,'Native amount uses reviewed index service');
    try{$financeClass::amounts(['kind'=>'measure','baseline_cents'=>10001],$raw);throw new LogicException('Unreconciled allocation');}catch(DomainException){$check(true,'Manual split must match registered amount');}
    $raw['labor']['cents']='10001';
    $check($financeClass::amounts(['kind'=>'measure','baseline_cents'=>10001],$raw)['labor']['cents']===10001,'Explicit MJOP split reconciles');
    try{$financial->preview('1',$iid,$ir['content_sha256'],'r1','maintenance','2026-10','2026-11',$raw,'CI');throw new LogicException('No project cost baseline');}catch(DomainException){$check(true,'No unsupported project amount');}
    $db->exec("UPDATE office_projects SET title='New revision' WHERE id=10");
    $check(!$impact->read('1',$iid)['current'],'Approved evidence visibly stale after domain revision');
    $db->exec("DELETE FROM office_project_memberships WHERE project_id=10 AND operator_id=2");
    try{$impact->read('2',$iid);throw new LogicException('Revoked domain rights');}catch(DomainException){$check(true,'Domain revocation applies to proposal history');}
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
