<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketMonitor.php';
require_once __DIR__.'/../src/Documents/OfficeMarketMonitorSchema.php';
require_once __DIR__.'/../src/Documents/OfficeMarketIndex.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReview.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReviewView.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpact.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpactView.php';
require_once __DIR__.'/../src/Documents/OfficeMarketImpactFinance.php';
require_once __DIR__.'/../src/Documents/OfficeMarketSchemaChain.php';
require_once __DIR__.'/../src/Documents/OfficeMarketCalcTransfer.php';
require_once __DIR__.'/../src/Documents/OfficeMarketReportTransfer.php';
require_once __DIR__.'/../src/Documents/OfficeMarketDmjopTransfer.php';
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
    $chain=\Brebo\Office\Documents\OfficeMarketSchemaChain::class;
    $pendingSchemaPlan=['MONITOR'=>'PENDING','REVIEW'=>'PENDING','IMPACT'=>'PENDING'];
    $check($chain::run($db)===$pendingSchemaPlan,'Complete initial read-only chain plan');
    $check((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===0,'No ledger write in plan');
    $db->exec('CREATE TABLE office_market_impact_proposals (id INT PRIMARY KEY)');$created[]='office_market_impact_proposals';
    try{$chain::run($db);throw new LogicException('Orphan table');}catch(RuntimeException $e){$check($e->getMessage()==='MARKET_CHAIN_ORPHAN_TABLE_IMPACT','Orphan active schema blocks chain before DDL');}
    $db->exec('DROP TABLE office_market_impact_proposals');array_pop($created);
    // Legacy schemas are not touched by the live plan; explicit legacy fixtures below
    // are isolated disposable test setup for regression of the retired apply boundary.
    $db->exec('CREATE TABLE office_market_impact_finance (id INT PRIMARY KEY)');$created[]='office_market_impact_finance';
    $check($chain::run($db)===$pendingSchemaPlan,'Retired financial table excluded from installer plan');
    $db->exec('DROP TABLE office_market_impact_finance');array_pop($created);
    $check(Schema::migrate($db,false)==='PENDING','Read-only plan');
    $check(Schema::migrate($db,true)==='VERIFIED','Install');
    $created[]='office_market_imports';$created[]='office_market_publications';
    $check(Schema::migrate($db,true)==='VERIFIED','Idempotent install');
    $check($chain::run($db)===array_replace($pendingSchemaPlan,['MONITOR'=>'VERIFIED']),'Resumable chain plan after verified predecessor');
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
    // Reuse actual report schema, ACL, revisions, approval, numbering, PDF and document registry.
    foreach(['OfficeReportApproval','OfficeReportApprovalAuthorization','OfficeReportApprovalStore','OfficeReportApprovalService','OfficeReportIssuanceService'] as $class)
        require_once __DIR__.'/../src/Documents/'.$class.'.php';
    foreach(['draft_revisions','approvals','approval_manifests','numbering','issuances'] as $kind){
        $sql=file_get_contents(__DIR__.'/../sql/20261207_report_'.$kind.'.sql');
        foreach(explode(';',$sql) as $statement){
            if(trim($statement)==='')continue;
            if(!preg_match('/CREATE TABLE IF NOT EXISTS (office_report_[a-z_]+)/',$statement,$m))throw new RuntimeException('Unexpected fixture SQL');
            $db->exec($statement);$created[]=$m[1];
        }
    }
    foreach(\Brebo\Office\Documents\OfficeDocumentRegistry::schema() as $sql){
        if(!preg_match('/CREATE TABLE IF NOT EXISTS (office_document[a-z_]*)/',$sql,$m))throw new RuntimeException('Unexpected document fixture SQL');
        $db->exec($sql);$created[]=$m[1];
    }
    $reportFlags=['OFFICE_TEST_REPORT_STUDIO_ENABLED','OFFICE_TEST_REPORT_SCHEMA_VERIFIED','OFFICE_TEST_REPORT_APPROVAL_ENABLED',
        'OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED','OFFICE_TEST_REPORT_MANIFEST_ENABLED','OFFICE_TEST_REPORT_ISSUANCE_ENABLED',
        'OFFICE_TEST_REPORT_ISSUANCE_SCHEMA_VERIFIED'];
    foreach($reportFlags as $flag)putenv($flag.'=enabled');
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'reports','read'),(1,'reports','submit'),(1,'reports','review'),(2,'reports','read'),(2,'reports','review'),(4,'reports','read'),(4,'reports','issue')");
    $transfer=new \Brebo\Office\Documents\OfficeMarketReportTransfer($db);
    $sourceHash=$snapshot['metadata']['content_sha256'];
    $rp=$transfer->preview('1',$week,$snapshotId,10,$sourceHash);
    $check($rp['audience_count']===2&&$rp['project_id']===10,'Explicit report archive and active audience');
    try{$transfer->preview('2',$week,$snapshotId,10,$sourceHash);throw new LogicException('Unauthorized transfer');}catch(DomainException){$check(true,'Transfer requires monitor create and report submit');}
    try{$transfer->preview('1',$week,$snapshotId,99,$sourceHash);throw new LogicException('Unauthorized destination');}catch(DomainException){$check(true,'Native destination ACL');}
    try{$transfer->transfer('1',$week,$snapshotId,10,$sourceHash,$rp['preview_hash'],false);throw new LogicException('No confirmation');}catch(DomainException){$check(true,'Explicit sharing confirmation');}
    $db->exec("INSERT INTO office_project_memberships VALUES (10,4,'manage')");
    try{$transfer->transfer('1',$week,$snapshotId,10,$sourceHash,$rp['preview_hash'],true);throw new LogicException('Changed audience');}catch(DomainException){$check(true,'Changed audience requires new preview');}
    $rp=$transfer->preview('1',$week,$snapshotId,10,$sourceHash);
    $savedReport=$transfer->transfer('1',$week,$snapshotId,10,$sourceHash,$rp['preview_hash'],true);
    $check($savedReport['created']&&$savedReport['revision']===1,'Native draft revision created');
    $reportId=$savedReport['report_id'];
    $store=new \Brebo\Office\Documents\OfficePdoReportDraftStore($db);
    $nativeReport=$store->read('project','10',$reportId);
    $check(str_contains(json_encode($nativeReport['draft'],JSON_THROW_ON_ERROR),$sourceHash)
        &&str_contains(json_encode($nativeReport['draft'],JSON_THROW_ON_ERROR),'Controleer fictieve bouwdelen'),'Native draft preserves exact source evidence and consequences');
    $check(!$transfer->transfer('1',$week,$snapshotId,10,$sourceHash,$rp['preview_hash'],true)['created'],'Duplicate transfer does not create second draft');
    $projectAuth=new \Brebo\Office\Documents\OfficeReportProjectAuthorization(new \Brebo\Office\Project\OfficeNativeProjectAccess($db));
    $gate=new \Brebo\Office\Documents\OfficeReportContextGate(Closure::fromCallable($projectAuth));
    $central=new \Brebo\Office\Documents\OfficeReportCentralAccess($db);
    $auth=new \Brebo\Office\Documents\OfficeReportApprovalAuthorization($gate,Closure::fromCallable($central));
    $approvalService=new \Brebo\Office\Documents\OfficeReportApprovalService($db,$auth);
    $approvalService->submit('1','project','10',$reportId,1);
    try{$approvalService->review('1','project','10',$reportId,1,true);throw new LogicException('Self approval');}
    catch(RuntimeException $e){$check($e->getMessage()==='four_eyes_required','Native report four eyes');}
    $approvalService->review('2','project','10',$reportId,1,true);
    $root=sys_get_temp_dir().'/market-report-ci-'.bin2hex(random_bytes(8));mkdir($root,0700);
    try{
        $storage=new \Brebo\Office\Documents\OfficePrivateFileStorage($root);
        $issuer=new \Brebo\Office\Documents\OfficeReportIssuanceService($db,$auth,$storage,
            static fn(string $project):string=>'MARKET_CI',static function():array{throw new RuntimeException('Unexpected photo');});
        try{$issuer->issue('1','10',$reportId,1);throw new LogicException('Unauthorized issue');}
        catch(RuntimeException $e){$check($e->getMessage()==='approval_access_denied','Native issue permission independent of create');}
        $receipt=$issuer->issue('4','10',$reportId,1);
        $path=$storage->authorizedPath('originals/'.substr($receipt['pdf_hash'],0,2).'/'.$receipt['pdf_hash']);
        $check(preg_match('/^R[0-9]{4}-[0-9]{6,}$/D',$receipt['report_number'])===1
            &&str_starts_with(file_get_contents($path),'%PDF-')&&hash_file('sha256',$path)===$receipt['pdf_hash'],'Native numbered PDF with immutable bytes');
        $check($issuer->issue('4','10',$reportId,1)['report_number']===$receipt['report_number'],'Native issue idempotency');
        $check(!$transfer->transfer('1',$week,$snapshotId,10,$sourceHash,$rp['preview_hash'],true)['created'],'Repeat after issuance does not overwrite or append');
        $check((int)$db->query('SELECT COUNT(*) FROM office_report_draft_revisions')->fetchColumn()===1
            &&(int)$db->query('SELECT COUNT(*) FROM office_report_issuances')->fetchColumn()===1
            &&$review->snapshot('2',$week,$snapshotId)===$snapshot,'One immutable native report, original market snapshot preserved');
    }finally{
        foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST) as $entry){
            if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());
        }
        rmdir($root);
    }
    $db->exec('DELETE FROM office_project_memberships WHERE operator_id=4 AND project_id=10');
    foreach($reportFlags as $flag)putenv($flag.'=disabled');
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
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','impact_finance_create'),(1,'market_monitor','impact_finance_review'),(2,'market_monitor','impact_finance_review'),(1,'market_monitor','impact_finance_apply')");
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
    // Real native maintenance repository/ACL and an immutable approved impact,
    // with an explicit one-record cost distribution. No live AI transport.
    foreach([
        'office_buildings'=>'(id BIGINT UNSIGNED PRIMARY KEY,building_name VARCHAR(100),street_address VARCHAR(100),postal_code VARCHAR(12),city VARCHAR(100),active INT) ENGINE=InnoDB',
        'office_project_buildings'=>'(project_id BIGINT,building_id BIGINT)',
    ] as $table=>$definition){$db->exec('CREATE TABLE '.$table.' '.$definition);$created[]=$table;}
    $db->exec("INSERT INTO office_buildings VALUES(100,'CI building','CI street','0000AA','CI city',1)");
    $db->exec('INSERT INTO office_project_buildings VALUES(10,100)');
    require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceSchema.php';
    $ms=\Brebo\Office\Maintenance\OfficeMaintenanceSchema::class;
    foreach($ms::statements('mysql') as $sql)$db->exec($sql);
    foreach(array_keys($ms::COLUMNS) as $table)$created[]=$table;
    require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceInput.php';
    $d=\Brebo\Office\Maintenance\OfficeMaintenanceInput::defaults(2026);
    $d['settings']['horizon']=3;$d['settings']['include_vat']=false;
    $d['elements']=[['id'=>'e1','code'=>'31','name'=>'CI Kozijn','replacement_cost_cents'=>50000]];
    $d['measures']=[['id'=>'m1','element_id'=>'e1','description'=>'CI Onderhoud','quantity'=>1,'unit'=>'st','unit_cost_cents'=>10001,'first_year'=>2027,'cycle_years'=>0,'source'=>'CI raming']];
    $d=\Brebo\Office\Maintenance\OfficeMaintenanceInput::validate($d);
    $q=$db->prepare('INSERT INTO office_maintenance_dossiers(building_id,revision,payload,created_by_operator_id,updated_by_operator_id) VALUES(100,1,?,1,1)');
    $q->execute([json_encode($d,JSON_THROW_ON_ERROR)]);
    $maintenanceAnswer=static function(array $payload)use($check):array{
        $check($payload['candidates'][1]===['ref'=>'r2','kind'=>'measure','label'=>'CI Onderhoud'],'Provider only receives aliased maintenance record');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['source_sha256'=>$payload['source_sha256'],'context_sha256'=>$payload['context_sha256']],
            'marketImpact'=>['human_review_required'=>true,'limitations'=>'Fictieve CI-uitkomst','findings'=>[['ref'=>'r2','relevance'=>'possible','financial_direction'=>'increase_possible',
            'quality'=>'Toetsen','lifespan'=>'Onbekend','execution'=>'Controleren','reason'=>'Fictieve bron','next_check'=>'Controleer toepasselijkheid']]]];
    };
    $mi=new $impactClass($db,$maintenanceAnswer);$mp=$mi->preview('1',$pub,'maintenance',100,0,$session,$secret);
    $mid=$mi->request('1',$pub,'maintenance',100,0,$session,$secret,$mp['ticket'],true);
    $mr=$mi->read('2',$mid);$mi->review('2',$mid,$mr['content_sha256'],'approved','CI bron en maatregel gecontroleerd');
    $hash=$mr['content_sha256'];$args=['1',$mid,$hash,'r2','maintenance','2026-10','2026-11',$raw,'CI onderbouwde componenten'];
    $f=$financial->preview(...$args);
    $check($f['scenario']['after_cents']===10701&&$f['scenario']['difference_cents']===700,'Full maintenance scenario from canonical amount');
    try{$financial->capture(...[...$args,str_repeat('0',64)]);throw new LogicException('Forged preview');}catch(DomainException){$check(true,'Financial capture binds exact preview');}
    try{$financial->preview('2',$mid,$hash,'r2','maintenance','2026-10','2026-11',$raw,'CI');throw new LogicException('No finance create grant');}catch(DomainException){$check(true,'Financial create grant required');}
    try{$financial->preview('1',$mid,$hash,'r2','new_build','2026-10','2026-11',$raw,'CI');throw new LogicException('New build on MJOP');}catch(DomainException){$check(true,'Maintenance scope boundary');}
    $fh=$financeClass::previewHash($f);$fid=$financial->capture(...[...$args,$fh]);
    $check($financial->capture(...[...$args,$fh])===$fid,'Idempotent financial snapshot');
    $fr=$financial->read('2',$fid,$mid);
    $check($fr['current']&&$fr['status']==='pending'&&(int)$fr['data']['scenario']['rows']['labor']['target']['id']===$revision,'Immutable source index proof');
    try{$financial->review('1',$fid,$mid,$fr['content_sha256'],'approved','Self');throw new LogicException('Financial self approval');}catch(DomainException){$check(true,'Financial four eyes');}
    $financial->review('2',$fid,$mid,$fr['content_sha256'],'approved','CI finance review');
    $check($financial->read('1',$fid,$mid)['status']==='approved'&&(int)$db->query('SELECT revision FROM office_maintenance_dossiers WHERE building_id=100')->fetchColumn()===1,'Financial approval never changes native dossier');
    try{$financial->previewMaintenance('2',$fid,$mid,$fr['content_sha256']);throw new LogicException('No apply grant');}catch(DomainException){$check(true,'Separate native apply grant');}
    $check(!$monitor->allows('1','impact_finance_apply'),'Retired apply permission denied even with legacy database grant');
    try{$financial->previewMaintenance('1',$fid,$mid,$fr['content_sha256']);throw new LogicException('Legacy MJOP preview');}catch(DomainException){$check(true,'Legacy MJOP preview blocked');}
    $later=$index->create('1',$make('labor','2026-11','108'),$now);
    $check(!$financial->read('1',$fid,$mid)['current'],'New index revision invalidates current financial evidence');
    $check($financial->read('1',$fid,$mid)['data']['scenario']['after_cents']===10701,'Old financial evidence retained');
    $approve($later);$raw['labor']['target']=(string)$later;
    $args=['1',$mid,$hash,'r2','maintenance','2026-10','2026-11',$raw,'CI nieuw beoordeeld indexbewijs'];
    $f2=$financial->preview(...$args);$fid2=$financial->capture(...[...$args,$financeClass::previewHash($f2)]);
    $fr2=$financial->read('2',$fid2,$mid);$financial->review('2',$fid2,$mid,$fr2['content_sha256'],'approved','CI nieuwe index gecontroleerd');
    $db->exec("INSERT INTO office_maintenance_reports(report_id,building_id,dossier_revision,scenario_id,snapshot,sha256,created_by_operator_id) VALUES('ci-issued',100,1,'basis','immutable-ci-report',SHA2('immutable-ci-report',256),1)");
    $before=$db->query('SELECT payload FROM office_maintenance_dossiers WHERE building_id=100')->fetchColumn();
    try{$financial->applyMaintenance('1',$fid2,$mid,$fr2['content_sha256'],str_repeat('0',64));throw new LogicException('Legacy MJOP apply');}catch(DomainException){$check(true,'Approved financial evidence cannot apply MJOP');}
    $check((int)$db->query('SELECT revision FROM office_maintenance_dossiers WHERE building_id=100')->fetchColumn()===1
        &&$db->query('SELECT payload FROM office_maintenance_dossiers WHERE building_id=100')->fetchColumn()===$before
        &&$db->query("SELECT snapshot FROM office_maintenance_reports WHERE report_id='ci-issued'")->fetchColumn()==='immutable-ci-report','MJOP dossier and issued report byte-identical');
    require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceRepository.php';
    $repo=new \Brebo\Office\Maintenance\OfficeMaintenanceRepository($db);
    // Native Calc transfer after separate reviewed impact and finance evidence.
    $db->exec('ALTER TABLE office_operator_accounts ADD can_edit_crm INT NOT NULL DEFAULT 1');
    foreach([
        'office_crm_opportunities'=>'(id BIGINT PRIMARY KEY,revision INT,stage VARCHAR(30),status VARCHAR(20))',
        'office_calc_crm_drafts'=>'(id BIGINT PRIMARY KEY,opportunity_id BIGINT,crm_revision INT,project_id BIGINT NULL,created_by BIGINT,calculation_id BIGINT)',
        'office_calc_crm_draft_collaborators'=>'(draft_id BIGINT,operator_id BIGINT)',
        'office_calc_crm_draft_changes'=>'(id BIGINT AUTO_INCREMENT PRIMARY KEY,draft_id BIGINT,actor_id BIGINT,event_kind VARCHAR(30),reason VARCHAR(1000),before_json MEDIUMTEXT,after_json MEDIUMTEXT,content_hash CHAR(64),created_at DATETIME)',
        'calculations'=>'(id BIGINT PRIMARY KEY,office_project_id BIGINT NULL,office_calculation_id BIGINT,status VARCHAR(20))',
        'calculation_versions'=>'(id BIGINT PRIMARY KEY,calculation_id BIGINT,version_no INT,status VARCHAR(20),direct_cost DECIMAL(20,8))',
        'calculation_lines'=>'(id BIGINT PRIMARY KEY,version_id BIGINT,sort_order INT,line_type VARCHAR(20),code VARCHAR(100),description VARCHAR(500),unit VARCHAR(32),quantity DECIMAL(10,4),labour_unit_cost DECIMAL(12,4),material_unit_cost DECIMAL(12,4),equipment_unit_cost DECIMAL(12,4),subcontracting_unit_cost DECIMAL(12,4),other_unit_cost DECIMAL(12,4),source_details TEXT NULL)'
    ] as $table=>$definition){$db->exec('CREATE TABLE '.$table.' '.$definition);$created[]=$table;}
    foreach(['OFFICE_TEST_CRM_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
    putenv('OFFICE_CRM_AUTH_MODE=session_only');
    $db->exec("INSERT INTO office_crm_opportunities VALUES(20,1,'proposal','open')");
    $db->exec("INSERT INTO office_calc_crm_drafts VALUES(20,20,1,NULL,1,20)");
    $db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(20,2)');
    $db->exec("INSERT INTO calculations VALUES(20,NULL,20,'draft')");
    $db->exec("INSERT INTO calculation_versions VALUES(20,20,1,'draft',100.00)");
    $db->exec("INSERT INTO calculation_lines VALUES(20,20,1,'item','L:market-line','CI handmatig','st',2,50,0,0,0,0,NULL)");
    $calcAnswer=static function(array $payload)use($check):array{
        $check($payload['candidates']===[['ref'=>'r1','kind'=>'line','label'=>'CI handmatig']],'Minimal native Calc projection');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['source_sha256'=>$payload['source_sha256'],'context_sha256'=>$payload['context_sha256']],
            'marketImpact'=>['human_review_required'=>true,'limitations'=>'Fictieve CI-uitkomst','findings'=>[['ref'=>'r1','relevance'=>'possible','financial_direction'=>'increase_possible',
            'quality'=>'Toetsen','lifespan'=>'Onbekend','execution'=>'Controleren','reason'=>'Fictieve bron','next_check'=>'Controleer toepasselijkheid']]]];
    };
    $ciImpact=new $impactClass($db,$calcAnswer);$ciPreview=$ciImpact->preview('1',$pub,'calculation',20,0,$session,$secret);
    $cid=$ciImpact->request('1',$pub,'calculation',20,0,$session,$secret,$ciPreview['ticket'],true);
    $cr=$ciImpact->read('2',$cid);$ciImpact->review('2',$cid,$cr['content_sha256'],'approved','CI Calc bron akkoord');
    $calcArgs=['1',$cid,$cr['content_sha256'],'r1','maintenance','2026-10','2026-11',$raw,'CI gecontroleerde Calc prijsperiode'];
    $cf=$financial->preview(...$calcArgs);$cfid=$financial->capture(...[...$calcArgs,$financeClass::previewHash($cf)]);
    $cfr=$financial->read('2',$cfid,$cid);$financial->review('2',$cfid,$cid,$cfr['content_sha256'],'approved','CI onafhankelijke Calc prijsbeoordeling');
    $ct=new \Brebo\Office\Documents\OfficeMarketCalcTransfer($db);
    try{$ct->preview('2',$cfid,$cid,$cfr['content_sha256']);throw new LogicException('No Calc apply grant');}catch(DomainException){$check(true,'Calc apply grant required');}
    try{$ct->preview('1',$cfid,$cid,$cfr['content_sha256']);throw new LogicException('Legacy Calc preview');}catch(DomainException){$check(true,'Legacy Calc preview blocked');}
    try{$ct->apply('1',$cfid,$cid,$cfr['content_sha256'],str_repeat('0',64));throw new LogicException('Legacy Calc apply');}catch(DomainException){$check(true,'Approved financial evidence cannot apply Calc');}
    $check((string)$db->query('SELECT labour_unit_cost FROM calculation_lines WHERE id=20')->fetchColumn()==='50.0000'
        &&bccomp((string)$db->query('SELECT direct_cost FROM calculation_versions WHERE id=20')->fetchColumn(),'100',8)===0
        &&(int)$db->query('SELECT COUNT(*) FROM calculation_lines WHERE version_id=20')->fetchColumn()===1
        &&(int)$db->query('SELECT COUNT(*) FROM office_calc_crm_draft_changes WHERE draft_id=20')->fetchColumn()===0,'Calc price, total, lines and history unchanged');
    // Native DMJOP alternative: one asset, unchanged maintenance planning and reserves.
    $db->exec("INSERT INTO office_buildings VALUES(101,'CI DMJOP','CI street','0000AA','CI city',1)");
    $db->exec('INSERT INTO office_project_buildings VALUES(10,101)');
    $dmjop=$d;
    $policy=\Brebo\Office\Maintenance\OfficeMaintenancePolicy::example();
    $policy['name']='CI DMJOP';$policy['plan_type']='dmjop';
    $dmjop['maintenance_policy']=\Brebo\Office\Maintenance\OfficeMaintenancePolicy::save(null,$policy);
    $dmjop=\Brebo\Office\Maintenance\OfficeMaintenanceInput::validate($dmjop);
    $assetScenario='duurzaam';
    $dmjop=\Brebo\Office\Maintenance\OfficeMaintenanceDmjop::saveAsset($dmjop,[
        'scenario_id'=>$assetScenario,'measure_id'=>'m1','source_hash'=>\Brebo\Office\Maintenance\OfficeMaintenanceDmjop::sourceHash($dmjop,$assetScenario),
        'method'=>'straight_line','source'=>'CI investering','acquisition_cents'=>100000,'residual_cents'=>10000,
        'economic_life_years'=>10,'technical_life_years'=>20,'start_year'=>2027]);
    $repo->save(1,101,$dmjop,0,'save_dmjop_asset');
    $assetBefore=$repo->load(1,101)['dossier'];
    $da=static function(array $payload)use($check):array{
        $check($payload['candidates'][2]===['ref'=>'r3','kind'=>'dmjop_asset','label'=>'CI Onderhoud'],'DMJOP provider projection remains aliased');
        return ['humanReviewRequired'=>true,'suggestedTools'=>[],'source'=>['source_sha256'=>$payload['source_sha256'],'context_sha256'=>$payload['context_sha256']],
            'marketImpact'=>['human_review_required'=>true,'limitations'=>'Fictieve CI-uitkomst','findings'=>[['ref'=>'r3','relevance'=>'possible','financial_direction'=>'increase_possible',
            'quality'=>'Toetsen','lifespan'=>'Geen nieuwe levensduur vastgesteld','execution'=>'Controleren','reason'=>'Fictieve bron','next_check'=>'Controleer toepasselijkheid']]]];
    };
    $di=new $impactClass($db,$da);$dp=$di->preview('1',$pub,'maintenance',101,0,$session,$secret);
    $did=$di->request('1',$pub,'maintenance',101,0,$session,$secret,$dp['ticket'],true);
    $dr=$di->read('2',$did);$di->review('2',$did,$dr['content_sha256'],'approved','CI DMJOP bron akkoord');
    $assetRaw=$raw;$assetRaw['labor']['cents']='100000';
    $dfArgs=['1',$did,$dr['content_sha256'],'r3','maintenance','2026-10','2026-11',$assetRaw,'CI onderbouwde aanschafwaardesplitsing'];
    $df=$financial->preview(...$dfArgs);$dfid=$financial->capture(...[...$dfArgs,$financeClass::previewHash($df)]);
    $dfr=$financial->read('2',$dfid,$did);$financial->review('2',$dfid,$did,$dfr['content_sha256'],'approved','CI onafhankelijke investeringsbeoordeling');
    $dt=new \Brebo\Office\Documents\OfficeMarketDmjopTransfer($db);
    try{$dt->preview('2',$dfid,$did,$dfr['content_sha256']);throw new LogicException('No DMJOP apply permission');}catch(DomainException){$check(true,'DMJOP apply grant required');}
    try{$dt->preview('1',$dfid,$did,$dfr['content_sha256']);throw new LogicException('Legacy DMJOP preview');}catch(DomainException){$check(true,'Legacy DMJOP preview blocked');}
    $db->exec("INSERT INTO office_maintenance_reports(report_id,building_id,dossier_revision,scenario_id,snapshot,sha256,created_by_operator_id) VALUES('ci-dmjop-issued',101,1,'duurzaam','immutable-ci-dmjop',SHA2('immutable-ci-dmjop',256),1)");
    try{$dt->apply('1',$dfid,$did,$dfr['content_sha256'],str_repeat('0',64));throw new LogicException('Legacy DMJOP apply');}catch(DomainException){$check(true,'Approved financial evidence cannot apply DMJOP');}
    $check($repo->load(1,101)['dossier']===$assetBefore
        &&(int)$db->query('SELECT revision FROM office_maintenance_dossiers WHERE building_id=101')->fetchColumn()===1
        &&$db->query("SELECT snapshot FROM office_maintenance_reports WHERE report_id='ci-dmjop-issued'")->fetchColumn()==='immutable-ci-dmjop','DMJOP asset, plan and issued report unchanged');
    $db->exec("UPDATE office_projects SET title='New revision' WHERE id=10");
    $check(!$impact->read('1',$iid)['current'],'Approved evidence visibly stale after domain revision');
    $db->exec("DELETE FROM office_project_memberships WHERE project_id=10 AND operator_id=2");
    try{$impact->read('2',$iid);throw new LogicException('Revoked domain rights');}catch(DomainException){$check(true,'Domain revocation applies to proposal history');}
    $newAssessment=$review->create('1',(int)$source['id'],$source['content_sha256'],[...$input,'summary'=>'Nieuw CI concept']);
    $method->invoke($monitor,'cbs-bouw',$now,'1',static fn()=>str_replace('Renovatie bron','Renovatie derde bronrevisie',$xml));
    $pendingAssessmentHash=$db->query('SELECT content_sha256 FROM office_market_assessments WHERE id='.(int)$newAssessment)->fetchColumn();
    try{$review->review('2',$newAssessment,$pendingAssessmentHash,'approved','Stale');throw new LogicException('Old publication approved');}catch(DomainException){$check(true,'Source revision change blocks pending assessment');}
    $check($review->snapshot('2',$week,$snapshotId)===$snapshot,'Historical weekly snapshot unchanged after reimport');
    $manual=['title'=>'Renovatie CI handmatig','url'=>'https://www.eib.nl/ci-bron','date'=>'2026-12-14'];
    try{$monitor->registerManual('1','eib',$manual,$now);throw new LogicException('Manual grant absent');}catch(DomainException){$check(true,'Separate manual source grant');}
    $db->exec("INSERT INTO office_module_permissions VALUES (1,'market_monitor','manual_source_create'),(2,'market_monitor','assessment_create')");
    $entry=$monitor->registerManual('1','eib',$manual,$now);$manualId=$entry['publication_id'];
    $check($entry['inserted']===1&&$monitor->registerManual('1','eib',$manual,$now)['inserted']===0,'Manual idempotency');
    $mpub=$monitor->publication('2',$manualId);
    $check($mpub['import_status']==='manual'&&$mpub['import_actor']==='1'&&$mpub['response_sha256']===null,'Manual provenance not fabricated HTTP evidence');
    $check($monitor->sourceStatus('2')['eib']['status']==='not_configured','Manual source is not automatic coverage');
    $check(!in_array($manualId,array_map('intval',array_column($monitor->week('2',Monitor::weekEnd($now)),'id')),true),'Monday date-only excluded before cutoff');
    $check(in_array($manualId,array_map('intval',array_column($monitor->week('2',Monitor::weekEnd($now->modify('+7 days'))),'id')),true),'Monday date-only placed next week');
    $maid=$review->create('2',$manualId,$mpub['content_sha256'],$input);
    $ma=$review->history('1',$manualId)[0];
    try{$review->review('1',$maid,$ma['content_sha256'],'approved','Own source');throw new LogicException('Own manual source approval');}catch(DomainException){$check(true,'Manual source author cannot approve independently');}
    $revisionManual=$monitor->registerManual('1','eib',[...$manual,'title'=>'Renovatie CI handmatig herzien'],$now);
    $check($revisionManual['publication_id']!==$manualId&&$monitor->publication('2',$manualId)===null,'Manual revision makes old evidence stale');
    $verified=array_fill_keys(array_keys($pendingSchemaPlan),'VERIFIED');
    $check($chain::run($db)===$verified&&$chain::run($db,true)===$verified,'Verified source/review/read-context chain and idempotent application');
    $weekly=new ReflectionMethod(Monitor::class,'runWeeklyWithTransport');$calls=0;
    $fetch=static function(string $source)use(&$calls,$xml,$rvo):string{
        ++$calls;
        if($source==='rvo')return json_encode($rvo,JSON_THROW_ON_ERROR);
        if($source==='iplo')throw new RuntimeException('CI outage');
        return $xml;
    };
    try{$weekly->invoke($monitor,$now,$fetch);throw new LogicException('Disabled scheduled job');}catch(DomainException){$check(true,'Scheduled flag is separate');}
    try{$review->captureScheduled($now);throw new LogicException('Disabled scheduled snapshot');}catch(DomainException){$check(true,'Scheduled snapshot gate');}
    putenv('OFFICE_TEST_MARKET_MONITOR_JOB_ENABLED=enabled');
    try{$review->captureScheduled($now);throw new LogicException('Snapshot before source import');}catch(DomainException){$check(true,'Scheduled evidence required');}
    $batch=$weekly->invoke($monitor,$now,$fetch);
    $check($batch['week_end']==='2026-12-14'&&$batch['status']==='failed'&&$calls===5,'Bounded weekly import and source failure');
    $check($batch['sources']['eib']['status']==='not_configured'&&$batch['sources']['rvo']['status']==='partial','Unconfigured/partial coverage visible');
    $check($monitor->sourceStatus('1')['cbs-bouw']['scheduled']['week_end']==='2026-12-14','Scheduled week evidence visible');
    $autoId=$review->captureScheduled($now);$auto=$review->snapshot('2',$week,$autoId);
    $check((string)$auto['metadata']['author_id']==='0'&&$auto['data']['origin']==='scheduled'
        &&$auto['data']['analysis_status']==='source_screening_only'&&count($auto['data']['rows'])<=5
        &&$auto['data']['sources']['iplo']['scheduled']['status']==='failed','Automatic report records actual source failure and no unproved analysis');
    $check($review->captureScheduled($now)===$autoId,'Identical automatic snapshot idempotent');
    try{$review->snapshot('3',$week,$autoId);throw new LogicException('Unauthorized scheduled snapshot');}catch(DomainException){$check(true,'Automatic snapshot read ACL');}
    WeekReport::build($auto);
    $repeatFetch=static function(string $source)use(&$calls,$check):string{
        ++$calls;$check($source==='iplo','Only the failed source is retried in same week');
        return '<rss><channel><item><title>Renovatie CI</title><link>https://iplo.nl/ci</link><pubDate>Fri, 11 Dec 2026 10:00:00 +0100</pubDate></item></channel></rss>';
    };
    $again=$weekly->invoke($monitor,$now,$repeatFetch);
    $check($again['status']==='partial'&&$calls===6&&$again['sources']['cbs-bouw']['skipped']&&$again['sources']['rvo']['skipped'],'Same week retries only failed sources');
    $autoRetry=$review->captureScheduled($now);
    $check($autoRetry!==$autoId&&$review->snapshot('2',$week,$autoId)===$auto,'Retry creates separate immutable evidence revision');
    $third=$weekly->invoke($monitor,$now,$repeatFetch);
    $check($third['status']==='partial'&&$calls===6,'Repeated completed attempt makes no network requests');
    $check((int)$db->query("SELECT COUNT(*) FROM office_market_imports WHERE actor_id='scheduled:2026-12-14'")->fetchColumn()===6,'Distinct attempt ledger');
    // Public research uses a fixed date-only payload and retains failure evidence.
    $runResearch=new ReflectionMethod(Review::class,'runScheduledResearchWithProvider');
    $researchCalls=0;
    $researchItem=['category'=>'materiaal','publication_date'=>'2026-12-10','classification'=>'meting',
        'summary'=>'CI fictieve prijswaarneming','relevance'=>'Raming toetsen','reserve'=>'Mogelijk hoger','lifespan'=>'Onbekend',
        'quality'=>'Geen bewijs','execution'=>'Levertermijn toetsen','action'=>'Actuele offerte vragen','uncertainty'=>'Geen onderhoudsindex vastgesteld',
        'sources'=>[['url'=>'https://www.cbs.nl/voorbeeld','title'=>'CI bron']]];
    $researchResult=['status'=>'sources_found','human_review_required'=>true,'search_calls'=>1,'items'=>[$researchItem],'response_sha256'=>str_repeat('a',64)];
    $provider=static function(string $date)use(&$researchCalls,$researchResult,$check):array{++$researchCalls;$check($date==='2026-12-14','Only public week sent to provider');return $researchResult;};
    $disabled=$runResearch->invoke($review,$now,$provider);
    $check($disabled['analysis_status']==='not_enabled'&&$researchCalls===0,'Separate public research activation required');
    foreach(['OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_MARKET_WEEK_ENABLED','OFFICE_TEST_AI_MARKET_WEEK_PUBLIC_VERIFIED'] as $flag)putenv($flag.'=enabled');
    $failed=$runResearch->invoke($review,$now,static fn()=>throw new RuntimeException('CI provider down'));
    $check($failed['analysis_status']==='research_failed','Provider failure visibly retained');
    $bad=$researchResult;$bad['items'][0]['sources'][0]['url']='https://www.cbs.nl.evil.example/voorbeeld';
    $badResult=$runResearch->invoke($review,$now,static fn()=>$bad);
    $check($badResult['analysis_status']==='research_failed','Untrusted source rejected at Office boundary');
    $none=$researchResult;$none['status']='no_sources';$none['items']=[];
    $empty=$runResearch->invoke($review,$now,static fn()=>$none);
    $check($empty['analysis_status']==='no_sources','No source result is not fabricated news');
    $failedAgain=$runResearch->invoke($review,$now,static fn()=>throw new RuntimeException('CI provider down again'));
    $check($failedAgain['snapshot_id']!==$failed['snapshot_id']&&$review->latestScheduled('2',$week)['data']['analysis_status']==='research_failed','Recurring failure after no-source edition remains latest');
    $check($runResearch->invoke($review,$now,static fn()=>throw new RuntimeException('CI same outage'))===$failedAgain,'Immediate unchanged failure is idempotent');
    $generated=$runResearch->invoke($review,$now,$provider);
    $check($generated['analysis_status']==='sources_found'&&$researchCalls===1,'Automatic public analysis captured');
    $generatedSnapshot=$review->snapshot('2',$week,$generated['snapshot_id']);
    $check($generatedSnapshot['data']['research']===$researchResult&&$review->latestScheduled('2',$week)===$generatedSnapshot,'Week report binds research and immutable proof');
    $check($runResearch->invoke($review,$now,$provider)===$generated&&$researchCalls===1,'Same successful week does not call provider twice');
    putenv('OFFICE_TEST_AI_MARKET_WEEK_ENABLED=disabled');
    $off=$runResearch->invoke($review,$now,$provider);
    $check($off['analysis_status']==='not_enabled'&&$researchCalls===1,'Disabled research state visible without provider call');
    putenv('OFFICE_TEST_AI_MARKET_WEEK_ENABLED=enabled');
    $restored=$runResearch->invoke($review,$now,$provider);
    $check($restored['snapshot_id']!==$generated['snapshot_id']&&$researchCalls===1&&$review->latestScheduled('2',$week)['data']['analysis_status']==='sources_found','Reactivation reuses validated research but records latest state');
    $check($review->snapshot('2',$week,$generated['snapshot_id'])===$generatedSnapshot,'Original research edition immutable');
    $check($review->snapshot('2',$week,$autoId)===$auto,'Older source-only history unchanged');
    $html=\Brebo\Office\Documents\OfficeMarketReviewView::weeklyResearch($review,'2',$week,'/office-test/beheer/marktmonitor');
    $check(str_contains($html,'CI fictieve prijswaarneming')&&str_contains($html,'https://www.cbs.nl/voorbeeld')&&str_contains($html,'MJOP-reserveringen'),'Dashboard displays source-bound practical analysis');
    $check(str_contains(json_encode(WeekReport::build($generatedSnapshot),JSON_THROW_ON_ERROR),'Actuele offerte vragen'),'Native PDF contract contains automatic analysis');
    try{$review->latestScheduled('3',$week);throw new LogicException('Unauthorized weekly research');}catch(DomainException){$check(true,'Research inherits read ACL');}
    $next=$weekly->invoke($monitor,$now->modify('+7 days'),$fetch);
    $check($next['week_end']==='2026-12-21'&&$calls===11,'New week imports again');
    putenv('OFFICE_TEST_MARKET_MONITOR_ENABLED=disabled');
    $check(!$monitor->ready() && !$monitor->allows('1'),'Disabled fail closed');
    echo "MARKET_MONITOR_DB_PASS=$n\n";
} finally {
    foreach (array_reverse($created) as $name) $db->exec('DROP TABLE '.$name);
}
