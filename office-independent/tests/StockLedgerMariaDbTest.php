<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/StockLedgerService.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseOrderService.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseOrderIssueService.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_stock_ledger_migration.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_stock_quarantine_migration.php';

use Brebo\Office\WorkingBudget\StockLedgerService;
use Brebo\Office\WorkingBudget\PurchaseOrderService;
use Brebo\Office\WorkingBudget\PurchaseOrderIssueService;
use Brebo\Office\WorkingBudget\PurchaseReceiptService;

function stockFixtureConnection(): PDO
{
    $dsn=getenv('OFFICE_STOCK_CI_DSN');
    if (!is_string($dsn)||!str_starts_with($dsn,'mysql:host=127.0.0.1;')
        ||!preg_match('/(?:^|;)dbname=office_stock_ledger_ci(?:;|$)/D',$dsn)) {
        throw new RuntimeException('Dedicated disposable stock fixture required.');
    }
    $db=new PDO($dsn,(string)getenv('OFFICE_STOCK_CI_USER'),(string)getenv('OFFICE_STOCK_CI_PASSWORD'),[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn()!=='office_stock_ledger_ci') throw new RuntimeException('Wrong fixture database.');
    return $db;
}
function stockFixtureService(PDO $db): StockLedgerService
{
    return new StockLedgerService($db,
        static fn(int $actor,?int $location,string $action): bool=>$actor===10,
        static fn(int $project,int $actor,string $action,int $line): bool=>$actor===10&&$project!==99&&$line!==9,
        static fn(int $id,int $actor): ?array=>in_array($id,[1,2,3],true)?[
            'catalogue_article_id'=>$id,'article_code'=>'KIT-01',
            'specification'=>$id===3?'500 ml':'300 ml','unit'=>'st',
        ]:null
    );
}
function stockKey(string $label): string {return hash('sha256','fixture-stock-'.$label);}
function stockFixtureScope(array $locations,int $article=1): Closure
{
    return static fn(int $project,int $line,int $actor,array $identity): array=>[
        'catalogue_article_id'=>$article,'complete'=>true,'location_ids'=>$locations,'scope_ref'=>'FIXTURE-SCOPE-1',
    ];
}
function stockFixtureOffer(): Closure
{
    return static fn(int $article,int $project,int $line,int $actor,int $shortage): array=>[
        'reviewed'=>true,'catalogue_article_id'=>$article,'supplier_relation_id'=>88,
        'price_basis'=>'base_unit','unit_price_cents'=>500,'pack_milli'=>10000,'price_source_ref'=>'FIXTURE-APPROVED-PRICE-1',
    ];
}

// Separate processes with independent PDO connections contend for actual row locks.
if (in_array($argv[1]??'',['--worker','--procure','--receive'],true)) {
    $db=stockFixtureConnection();$service=stockFixtureService($db);
    for ($i=0;$i<4;++$i) {
        try {
            $r=$argv[1]==='--receive'
                ?$service->receiveToStock(10,(int)$argv[2],(int)$argv[3],(int)$argv[4],(int)$argv[5],(int)$argv[6],stockKey($argv[7]),'Pakbon fixture',static fn()=>true)
                :($argv[1]==='--procure'
                ?$service->reserveAndDraftForLine(10,(int)$argv[2],(int)$argv[3],stockKey($argv[6]),
                    stockFixtureScope([(int)$argv[4],(int)$argv[5]]),stockFixtureOffer())
                :$service->reserveAvailable(10,(int)$argv[2],(int)$argv[3],(int)$argv[4],stockKey($argv[5])));
            echo json_encode($r,JSON_THROW_ON_ERROR);
            exit(0);
        } catch (PDOException $e) {
            if ($i===3||!in_array((int)($e->errorInfo[1]??0),[1205,1213],true)) throw $e;
            usleep(30000);
        }
    }
    throw new RuntimeException('Stock contention retry failed.');
}

$db=stockFixtureConnection();
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0) {
    throw new RuntimeException('Fixture must be empty; never clean up a non-empty database.');
}
$checks=0;
function stockExpect(bool $condition,string $message): void
{
    global $checks;
    ++$checks;
    if (!$condition) throw new RuntimeException($message);
}
function stockReject(callable $fn,string $message): void
{
    try {$fn();} catch (DomainException $e) {stockExpect(true,$message);return;}
    throw new RuntimeException('Expected rejection: '.$message);
}
$db->exec('CREATE TABLE office_calc_crm_acceptance_transfers(id BIGINT UNSIGNED PRIMARY KEY,office_project_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_calc_work_budget_baselines(id BIGINT UNSIGNED PRIMARY KEY,acceptance_transfer_id BIGINT UNSIGNED NOT NULL,locked_at DATETIME NULL,version_number INT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_calc_work_budget_lines(id BIGINT UNSIGNED PRIMARY KEY,baseline_id BIGINT UNSIGNED NOT NULL,cost_type VARCHAR(30) NOT NULL,quantity DECIMAL(18,3) NOT NULL,quantity_decimal DECIMAL(20,4) NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_projects(id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(190)) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_project_wbs_nodes(id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED NOT NULL,code VARCHAR(64) NOT NULL,title VARCHAR(255) NOT NULL,UNIQUE KEY uq_fixture_wbs_project(project_id,id)) ENGINE=InnoDB');
$planningSchema=file_get_contents(dirname(__DIR__).'/schema/office-project-planning.sql');
if(!is_string($planningSchema))throw new RuntimeException('Canonical planning schema unavailable.');
foreach(array_filter(array_map('trim',explode(';',preg_replace('/--[^\n]*/','',$planningSchema)))) as $statement)$db->exec($statement);
foreach (['office-work-budget-material-identity.sql','office-work-budget-procurement.sql'] as $file) {
    $sql=file_get_contents(dirname(__DIR__).'/deployment/hostinger/sql/'.$file);
    if (!is_string($sql)) throw new RuntimeException('Existing procurement schema unavailable.');
    $sql=preg_replace('/--[^\n]*/','',$sql);
    foreach (array_filter(array_map('trim',explode(';',$sql))) as $statement) $db->exec($statement);
}
officeTestMigrateStockLedger($db,dirname(__DIR__));
officeTestMigrateStockLedger($db,dirname(__DIR__));
stockExpect(officeTestMigrateStockQuarantine($db,dirname(__DIR__),false)==='PENDING_STOCK_QUARANTINE','Quarantine migration preflight is read-only');
stockExpect(officeTestMigrateStockQuarantine($db,dirname(__DIR__),true)==='CREATED_REQUIRES_RUNTIME_ACTIVATION','Quarantine migration applies only to isolated fixture');
stockExpect(officeTestMigrateStockQuarantine($db,dirname(__DIR__),true)==='ALREADY_REGISTERED','Quarantine migration retry is idempotent');
putenv('OFFICE_TEST_STOCK_QUARANTINE_ENABLED=enabled');
stockExpect((int)$db->query("SELECT COUNT(*) FROM office_development_migrations WHERE migration_id='stock-ledger-20261212-v1'")->fetchColumn()===1,'Idempotent registered migration');

$source=$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(?,?)');
$baseline=$db->prepare('INSERT INTO office_calc_work_budget_baselines VALUES(?,?,?,?)');
$line=$db->prepare('INSERT INTO office_calc_work_budget_lines VALUES(?,?,?,?,?)');
$identity=$db->prepare('INSERT INTO office_work_budget_material_identity(baseline_line_id,article_code,specification,unit) VALUES(?,?,?,?)');
foreach ([
    [1,1,'100.0000','300 ml',true,'material'],
    [2,2,'10.0000','300 ml',true,'material'],
    [3,3,'100.0000','300 ml',true,'material'],
    [4,4,'10.0000','500 ml',true,'material'],
    [5,5,'1.2345','300 ml',true,'material'],
    [6,6,'10.0000','300 ml',false,'material'],
    [7,7,'40.0000','300 ml',true,'material'],
    [8,8,'40.0000','300 ml',true,'material'],
    [9,9,'10.0000','300 ml',true,'material'],
    [10,10,'40.0000','300 ml',true,'material'],
    [11,11,'10.0000','300 ml',true,'labour'],
] as [$id,$project,$quantity,$spec,$locked,$type]) {
    $source->execute([$id,$project]);
    $baseline->execute([$id,$id,$locked?'2026-12-01 09:00:00':null,1]);
    $line->execute([$id,$id,$type,'0.000',$quantity]);
    $identity->execute([$id,'KIT-01',$spec,'st']);
}
$stock=stockFixtureService($db);
$main=$stock->registerLocation(10,'MAG-01','Magazijn');
$second=$stock->registerLocation(10,'BUS-01','Bedrijfswagen');
stockExpect($stock->registerLocation(10,'MAG-01','Magazijn')===$main,'Idempotent location registration');
stockReject(fn()=>$stock->registerLocation(10,'MAG-01','Anders'),'Conflicting location');
stockReject(fn()=>$stock->registerLocation(11,'MAG-03','Onbevoegd'),'Location ACL');
$pos=$stock->registerPosition(10,$main,1);
$pos2=$stock->registerPosition(10,$second,1);
stockExpect($stock->registerPosition(10,$main,1)===$pos,'Idempotent exact catalogue position');
stockReject(fn()=>$stock->registerPosition(10,$main,2),'Different catalogue ID with same technical identity');
stockReject(fn()=>$stock->registerPosition(10,$main,99),'Unknown reviewed catalogue identity');
stockReject(fn()=>$stock->snapshot(11,$pos),'Stock read ACL');
$unknown=$stock->snapshot(10,$pos);
stockExpect($unknown['physical_milli']===null&&$unknown['available_milli']===null&&$unknown['revision']===0,'Unknown stock is not zero');
stockReject(fn()=>$stock->reserveAvailable(10,1,1,$pos,stockKey('unknown')),'Cannot reserve uncounted stock');
$count=$stock->recordCount(10,$pos,40000,0,stockKey('opening'),'Openingstelling');
stockExpect($count['after']['physical_milli']===40000&&$count['after']['available_milli']===40000,'Count records exact physical balance');
stockExpect($count===$stock->recordCount(10,$pos,40000,0,stockKey('opening'),'Openingstelling'),'Count retry returns prior audited result');
stockReject(fn()=>$stock->recordCount(10,$pos,40001,0,stockKey('opening'),'Openingstelling'),'Same request key with altered payload');
stockReject(fn()=>$stock->recordCount(10,$pos,50000,0,stockKey('stale'),'Verouderde telling'),'Stale count rejected');
stockReject(fn()=>$stock->recordCount(11,$pos,50000,1,stockKey('unauth-count'),'Onbevoegd'),'Count ACL');
stockExpect($stock->snapshot(10,$pos)['physical_milli']===40000,'Rejected counts do not modify balance');

$other=$stock->reserveAvailable(10,2,2,$pos,stockKey('other'));
stockExpect($other['new_reservation_milli']===10000&&$other['after']['physical_milli']===40000,'Reservation does not consume stock');
$po=new PurchaseOrderService($db,static fn(int $project,int $actor,string $action):bool=>$actor===10);
$issue=new PurchaseOrderIssueService($db,static fn(int $project,int $actor,string $action):bool=>$actor===10);
$po->createDraft(1,10,88,'FIXTURE-DRAFT',[['baseline_line_id'=>1,'quantity_milli'=>15000,'unit_price_cents'=>500]]);
$issued=$po->createDraft(1,10,88,'FIXTURE-ISSUED',[['baseline_line_id'=>1,'quantity_milli'=>5000,'unit_price_cents'=>500]]);
$issue->issue(1,$issued,10);
$r=$stock->reserveAvailable(10,1,1,$pos,stockKey('project1'));
stockExpect($r['new_reservation_milli']===30000&&$r['existing_order_coverage_milli']===20000&&$r['uncovered_milli']===50000,'Only free stock and net uncovered project need are reserved');
stockExpect($r['after']['reserved_milli']===40000&&$r['after']['available_milli']===0,'No negative available balance');
stockExpect($r===$stock->reserveAvailable(10,1,1,$pos,stockKey('project1')),'Reservation retry is idempotent');
$rAgain=$stock->reserveAvailable(10,1,1,$pos,stockKey('recalculate'));
stockExpect($rAgain['new_reservation_milli']===0&&$rAgain['uncovered_milli']===50000,'Repeated planning does not reserve twice');
stockReject(fn()=>$stock->recordCount(10,$pos,39999,$rAgain['after']['revision'],stockKey('below'),'Te lage telling'),'Count below reservations is blocked');
stockReject(fn()=>$stock->reserveAvailable(10,3,1,$pos,stockKey('wrongproject')),'Project mismatch');
stockReject(fn()=>$stock->reserveAvailable(11,1,1,$pos,stockKey('unauth-reserve')),'Project ACL');
stockReject(fn()=>$stock->reserveAvailable(10,9,9,$pos,stockKey('unreleased')),'Release authority required');
stockReject(fn()=>$stock->reserveAvailable(10,4,4,$pos,stockKey('wrong-spec')),'Exact technical identity required');
stockReject(fn()=>$stock->reserveAvailable(10,5,5,$pos,stockKey('precision')),'Fourth decimal not rounded away');
stockReject(fn()=>$stock->reserveAvailable(10,6,6,$pos,stockKey('unlocked')),'Unlocked budget rejected');
stockReject(fn()=>$stock->reserveAvailable(10,11,11,$pos,stockKey('labour')),'Only material source lines can reserve stock');

$stock->recordCount(10,$pos2,100000,0,stockKey('second-count'),'Openingstelling bus');
$secondAllocation=$stock->reserveAvailable(10,1,1,$pos2,stockKey('second-allocation'));
stockExpect($secondAllocation['new_reservation_milli']===50000&&$secondAllocation['uncovered_milli']===0,'Other location reserves only outstanding uncovered need');
stockExpect($stock->reserveAvailable(10,1,1,$pos2,stockKey('second-recalc'))['new_reservation_milli']===0,'Same source line cannot be double allocated across locations');
$released=$stock->release(10,1,1,$pos,10000,stockKey('release'),'Materiaal niet meer nodig');
stockExpect($released['after']['physical_milli']===40000&&$released['after']['available_milli']===10000,'Releasing stock does not change physical count');
stockExpect($released===$stock->release(10,1,1,$pos,10000,stockKey('release'),'Materiaal niet meer nodig'),'Release retry is idempotent');
stockReject(fn()=>$stock->release(10,1,1,$pos,20001,stockKey('overrelease'),'Te veel'),'Cannot release more than held');
stockReject(fn()=>$stock->release(10,2,1,$pos,1000,stockKey('wrongrelease'),'Ander project'),'Release is project-scoped');

$baseline->execute([12,1,'2026-12-12 10:00:00',2]);
$line->execute([12,12,'material','0.000','100.0000']);
$identity->execute([12,'KIT-01','300 ml','st']);
stockReject(fn()=>$stock->reserveAvailable(10,1,1,$pos,stockKey('oldbudget')),'Superseded baseline may not reserve');
stockReject(fn()=>$stock->reserveAvailable(10,1,12,$pos,stockKey('newbudget')),'Previous version coverage requires reconciliation');
$oldRelease=$stock->release(10,1,1,$pos,1000,stockKey('old-release'),'Oude begrotingsreservering vrijgeven');
stockExpect($oldRelease['after']['available_milli']===11000,'Prior reservation can be explicitly released');

// Prove rollback when the immutable audit event cannot be saved.
$before=$stock->snapshot(10,$pos2);
$db->exec("CREATE TRIGGER fixture_fail_stock_audit BEFORE INSERT ON office_stock_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'");
$failed=false;
try {$stock->reserveAvailable(10,3,3,$pos2,stockKey('rollback'));} catch (PDOException $e) {$failed=true;}
$db->exec('DROP TRIGGER fixture_fail_stock_audit');
stockExpect($failed,'Forced audit failure observed');
stockExpect($stock->snapshot(10,$pos2)===$before,'Failed audit rolls back stock balance');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_reservations WHERE baseline_line_id=3')->fetchColumn()===0,'Failed audit rolls back reservation');

// Different projects competing for the same scarce physical stock.
function stockRace(PDO $db,int $lockPosition,array $jobs,string $mode='--worker'): array
{
    $processes=[];$results=[];
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id FROM office_stock_positions WHERE id=? FOR UPDATE');
        $q->execute([$lockPosition]);$q->fetchColumn();$q->closeCursor();
        foreach ($jobs as $job) {
            $cmd=[PHP_BINARY,__FILE__,$mode,...array_map('strval',$job)];
            $process=proc_open($cmd,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
            if (!is_resource($process)) throw new RuntimeException('Could not launch stock contention worker.');
            fclose($pipes[0]);$processes[]=[$process,$pipes];
        }
        usleep(200000);
        $db->commit();
        foreach ($processes as [$process,$pipes]) {
            $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);
            fclose($pipes[1]);fclose($pipes[2]);
            $exit=proc_close($process);
            if ($exit!==0) throw new RuntimeException('Stock contention worker failed: '.$err);
            $results[]=json_decode($out,true,512,JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        foreach ($processes as [$process,$pipes]) {
            foreach ([1,2] as $i) if (is_resource($pipes[$i])) fclose($pipes[$i]);
            if (is_resource($process)) proc_close($process);
        }
    }
}
$raceLocation=$stock->registerLocation(10,'RACE-01','Concurrent fixture');
$racePosition=$stock->registerPosition(10,$raceLocation,1);
$stock->recordCount(10,$racePosition,50000,0,stockKey('race-count'),'Openingstelling');
$race=stockRace($db,$racePosition,[[7,7,$racePosition,'race1'],[8,8,$racePosition,'race2']]);
stockExpect(array_sum(array_column($race,'new_reservation_milli'))===50000,'Independent concurrent projects cannot reserve the same stock');
stockExpect(array_sum(array_column($race,'uncovered_milli'))===30000,'Correct shortage under concurrent requests');
stockExpect($stock->snapshot(10,$racePosition)['available_milli']===0,'Concurrent balance reconciles');
$locA=$stock->registerLocation(10,'RACE-A','Concurrent A');
$locB=$stock->registerLocation(10,'RACE-B','Concurrent B');
$a=$stock->registerPosition(10,$locA,1);$b=$stock->registerPosition(10,$locB,1);
$stock->recordCount(10,$a,50000,0,stockKey('count-a'),'Openingstelling A');
$stock->recordCount(10,$b,50000,0,stockKey('count-b'),'Openingstelling B');
$same=stockRace($db,$a,[[10,10,$a,'same-a'],[10,10,$b,'same-b']]);
stockExpect(array_sum(array_column($same,'new_reservation_milli'))===40000,'Concurrent same budget line at different locations cannot double allocate');
stockExpect((int)$db->query('SELECT SUM(held_milli) FROM office_stock_reservations WHERE baseline_line_id=10')->fetchColumn()===40000,'Persisted allocations match source requirement');

// The same physical ledger and EXISTING purchase order register participate
// in one transaction. Explicit reviewed scope must cover every eligible site.
foreach ([13=>'101.0000',14=>'20.0000',15=>'100.0000',16=>'100.0000',17=>'100.0000',18=>'100.0000'] as $id=>$quantity) {
    $source->execute([$id,$id]);$baseline->execute([$id,$id,'2026-12-01 09:00:00',1]);
    $line->execute([$id,$id,'material','0.000',$quantity]);$identity->execute([$id,'KIT-01','300 ml','st']);
}
$locC=$stock->registerLocation(10,'AUTO-C','Auto voorraad C');
$locD=$stock->registerLocation(10,'AUTO-D','Auto voorraad D');
$locE=$stock->registerLocation(10,'AUTO-E','Auto voorraad E');
$c=$stock->registerPosition(10,$locC,1);$d=$stock->registerPosition(10,$locD,1);
$e=$stock->registerPosition(10,$locE,1);
$stock->recordCount(10,$c,30000,0,stockKey('count-c'),'Openingstelling C');
$stock->recordCount(10,$d,20000,0,stockKey('count-d'),'Openingstelling D');
$autoScope=stockFixtureScope([$locD,$locC]);$offer=stockFixtureOffer();
$priorOrder=$po->createDraft(13,10,88,'FIXTURE-PRIOR',[['baseline_line_id'=>13,'quantity_milli'=>10000,'unit_price_cents'=>500]]);
$issue->issue(13,$priorOrder,10);
$auto=$stock->reserveAndDraftForLine(10,13,13,stockKey('auto'),$autoScope,$offer);
stockExpect($auto['new_reservation_milli']===50000&&$auto['shortage_before_draft_milli']===41000,'All reviewed eligible physical locations used before purchase');
stockExpect($auto['allocations'][0]['location_id']===$locC&&$auto['allocations'][1]['location_id']===$locD,'Stable sorted scope lock order');
stockExpect($auto['draft']['quantity_milli']===50000&&$auto['draft']['rounding_surplus_milli']===9000,'Only net shortage rounded to reviewed pack');
$q=$db->prepare('SELECT o.status,o.supplier_relation_id,l.baseline_line_id,l.quantity_milli,l.unit_price_cents
    FROM office_work_budget_purchase_orders o JOIN office_work_budget_purchase_order_lines l ON l.order_id=o.id WHERE o.id=?');
$q->execute([$auto['draft']['order_id']]);$orderRow=$q->fetch(PDO::FETCH_ASSOC);
stockExpect($orderRow!==false&&$orderRow['status']==='draft'&&(int)$orderRow['supplier_relation_id']===88
    &&(int)$orderRow['baseline_line_id']===13&&(int)$orderRow['quantity_milli']===50000&&(int)$orderRow['unit_price_cents']===500,
    'Auto draft persisted through existing purchase service, exact project line/price and not issued');
stockExpect($auto===$stock->reserveAndDraftForLine(10,13,13,stockKey('auto'),
    static fn()=>throw new RuntimeException('Scope must not be resolved on replay'),
    static fn()=>throw new RuntimeException('Offer must not be resolved on replay')),'Exact action replay does not buy twice');
$recalculated=$stock->reserveAndDraftForLine(10,13,13,stockKey('auto-recalc'),$autoScope,
    static fn()=>throw new RuntimeException('No offer necessary when draft already covers demand'));
stockExpect($recalculated['draft']===null&&$recalculated['shortage_before_draft_milli']===0&&$recalculated['new_reservation_milli']===0,
    'New request key still does not duplicate reservations or existing order coverage');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=13')->fetchColumn()===2,'One existing and one automatic order only');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,14,14,stockKey('auto'),$autoScope,$offer),'Action key cannot be reused for another project line');
stockReject(fn()=>$stock->reserveAndDraftForLine(11,13,13,stockKey('auto'),$autoScope,$offer),'Action replay does not bypass project authorization');
stockReject(fn()=>$po->createDraftWithinTransaction(13,10,88,'OUTSIDE-TX',[['baseline_line_id'=>13,'quantity_milli'=>1000,'unit_price_cents'=>500]]),'Shared purchase writer requires an owning transaction');

$stock->recordCount(10,$e,30000,0,stockKey('count-e'),'Openingstelling E');
$full=$stock->reserveAndDraftForLine(10,14,14,stockKey('full'),stockFixtureScope([$locE]),
    static fn()=>throw new RuntimeException('No supplier required when stock suffices'));
stockExpect($full['draft']===null&&$full['new_reservation_milli']===20000&&$full['shortage_before_draft_milli']===0,'Full stock means no purchase draft');

$locF=$stock->registerLocation(10,'AUTO-F','Auto voorraad F');
$f=$stock->registerPosition(10,$locF,1); // intentionally unknown
$beforeE=$stock->snapshot(10,$e);
stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('unknown-scope'),stockFixtureScope([$locE,$locF]),$offer),
    'Unknown eligible physical balance blocks automatic order');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('no-position'),stockFixtureScope([$locE,$locF],3),$offer),
    'Different reviewed article rejected');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('incomplete'),
    static fn()=>['catalogue_article_id'=>1,'complete'=>false,'location_ids'=>[$locE],'scope_ref'=>'fixture'], $offer),
    'Incomplete warehouse scope is not a basis for purchasing');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('duplicate-location'),stockFixtureScope([$locE,$locE]),$offer),
    'Duplicate eligible locations rejected');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,15,15,stockKey('missing-offer'),stockFixtureScope([$locE]),static fn()=>null),
    'No approved supplier/price means no silent purchase');
stockExpect($stock->snapshot(10,$e)===$beforeE,'Unknown stock or missing price leaves prior reservations and counts unchanged');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=15')->fetchColumn()===0,'No order for unresolved stock or supplier');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_reservations WHERE baseline_line_id=15')->fetchColumn()===0,'No partial reservation after failed combined action');

$db->exec("CREATE TRIGGER fixture_fail_stock_order BEFORE INSERT ON office_work_budget_purchase_orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture order failure'");
$orderFailed=false;
try {$stock->reserveAndDraftForLine(10,16,16,stockKey('order-failure'),stockFixtureScope([$locE]),$offer);}catch(PDOException $err){$orderFailed=true;}
$db->exec('DROP TRIGGER fixture_fail_stock_order');
stockExpect($orderFailed&&$stock->snapshot(10,$e)===$beforeE,'Existing order service failure rolls back stock reservation');
$db->exec("CREATE TRIGGER fixture_fail_procure_audit BEFORE INSERT ON office_stock_procurement_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture procurement audit failure'");
$auditFailed=false;
try {$stock->reserveAndDraftForLine(10,17,17,stockKey('action-failure'),stockFixtureScope([$locE]),$offer);}catch(PDOException $err){$auditFailed=true;}
$db->exec('DROP TRIGGER fixture_fail_procure_audit');
stockExpect($auditFailed&&$stock->snapshot(10,$e)===$beforeE,'Failed combined audit rolls back physical reservation');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id IN (16,17)')->fetchColumn()===0,'Failed order or audit leaves no draft');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_reservations WHERE baseline_line_id IN (16,17)')->fetchColumn()===0,'Failed combined actions leave no allocations');

$stock->recordCount(10,$f,0,0,stockKey('count-f'),'Getelde nulvoorraad F');
$raceAuto=stockRace($db,$e,[[18,18,$locE,$locF,'auto-race-one'],[18,18,$locE,$locF,'auto-race-two']],'--procure');
stockExpect(array_sum(array_column($raceAuto,'new_reservation_milli'))===10000,'Concurrent auto actions reserve stock once');
stockExpect(count(array_filter(array_column($raceAuto,'draft')))===1,'Concurrent auto actions create exactly one order');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=18')->fetchColumn()===1,'Existing order ledger confirms no double order');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_procurement_actions WHERE project_id=18')->fetchColumn()===2,'Both distinct requests have their own audit result');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id IN (13,14,15,16,17,18) AND status=\'issued\'')->fetchColumn()===1,'Automatic orders are never issued');

// Resources custody differs from purchase receipt and actual consumption.
foreach ([19=>'50.0000',20=>'80.0000',21=>'50.0000',22=>'40.0000'] as $id=>$quantity) {
    $source->execute([$id,$id]);$baseline->execute([$id,$id,'2026-12-01 09:00:00',1]);
    $line->execute([$id,$id,'material','0.000',$quantity]);$identity->execute([$id,'KIT-01','300 ml','st']);
}
$locG=$stock->registerLocation(10,'STOCK-G','Resources magazijn G');
$g=$stock->registerPosition(10,$locG,1);
$stock->recordCount(10,$g,50000,0,stockKey('count-g'),'Openingstelling G');
$stock->reserveAvailable(10,19,19,$g,stockKey('hold-g'));
$issuedOrdinary=$stock->issueReserved(10,19,19,$g,30000,stockKey('issue-g'),'Uitgifte aan project');
stockExpect($issuedOrdinary['after']['physical_milli']===20000&&$issuedOrdinary['after']['reserved_milli']===20000&&$issuedOrdinary['net_issued_milli']===30000,'Issue reduces physical and held equally');
stockExpect($issuedOrdinary===$stock->issueReserved(10,19,19,$g,30000,stockKey('issue-g'),'Uitgifte aan project'),'Issue replay');
stockReject(fn()=>$stock->issueReserved(10,19,19,$g,21000,stockKey('excess-issue'),'Te veel'),'Cannot issue more than reserved');
stockReject(fn()=>$stock->returnIssued(10,19,19,$g,31000,stockKey('excess-return'),'Te veel',true),'Cannot return more than issued');
stockReject(fn()=>$stock->returnIssued(10,19,19,$g,1000,stockKey('missing-damage-evidence'),'Beschadigd zonder bewijs',false),
    'Damaged return requires evidence reference');
$damaged=$stock->returnIssued(10,19,19,$g,1000,stockKey('damaged'),'Beschadigd retour',false,'fixture:damage-photo-ordinary');
stockExpect($damaged['after']['physical_milli']===21000&&$damaged['after']['quarantined_milli']===1000
    &&$damaged['after']['available_milli']===0&&$damaged['disposition']==='quarantine','Damaged ordinary return is physically quarantined, not free');

stockExpect($damaged===$stock->returnIssued(10,19,19,$g,1000,stockKey('damaged'),'Beschadigd retour',false,'fixture:damage-photo-ordinary'),'Damaged return retry is idempotent');
stockReject(fn()=>$stock->issueReserved(11,19,19,$g,1000,stockKey('denied-issue'),'Onbevoegd'),'Issue authorization');
$recalcIssue=$stock->reserveAvailable(10,19,19,$g,stockKey('recalc-issue'));
stockExpect($recalcIssue['uncovered_milli']===1000&&$recalcIssue['previous_issued_milli']===29000,'Damaged returned quantity leaves an uncovered need and does not remain issued coverage');
$returned=$stock->returnIssued(10,19,19,$g,10000,stockKey('return-g'),'Herbruikbaar retour',true);
stockExpect($returned['after']['physical_milli']===31000&&$returned['after']['quarantined_milli']===1000
    &&$returned['after']['available_milli']===10000&&$returned['net_issued_milli']===19000,'Reusable return frees only reusable quantity; quarantine remains excluded');
stockExpect($returned===$stock->returnIssued(10,19,19,$g,10000,stockKey('return-g'),'Herbruikbaar retour',true),'Return replay');
$releasedQuarantine=$stock->resolveQuarantine(10,19,19,$g,1000,stockKey('quarantine-release-g'),'Herkeurd en vrijgegeven','release','fixture:inspection-release');
stockExpect($releasedQuarantine['after']['quarantined_milli']===0&&$releasedQuarantine['after']['available_milli']===11000
    &&$releasedQuarantine['after']['physical_milli']===31000,'Approved quarantine release restores free stock without changing physical count');
stockExpect($releasedQuarantine===$stock->resolveQuarantine(10,19,19,$g,1000,stockKey('quarantine-release-g'),'Herkeurd en vrijgegeven','release','fixture:inspection-release'),'Quarantine release retry is idempotent');
$damagedAgain=$stock->returnIssued(10,19,19,$g,1000,stockKey('damaged-again'),'Onherstelbaar beschadigd',false,'fixture:damage-photo-disposal');
$disposed=$stock->resolveQuarantine(10,19,19,$g,1000,stockKey('quarantine-dispose-g'),'Afgekeurd en afgevoerd','dispose','fixture:disposal-record');
stockExpect($disposed['after']['quarantined_milli']===0&&$disposed['after']['physical_milli']===31000
    &&$disposed['after']['available_milli']===11000,'Quarantine disposal reduces physical and quarantined balances together');
stockExpect($disposed===$stock->resolveQuarantine(10,19,19,$g,1000,stockKey('quarantine-dispose-g'),'Afgekeurd en afgevoerd','dispose','fixture:disposal-record'),'Quarantine disposal retry is idempotent');

$locH=$stock->registerLocation(10,'STOCK-H','Resources magazijn H');
$h=$stock->registerPosition(10,$locH,1);
$stock->recordCount(10,$h,0,0,stockKey('count-h'),'Openingstelling H');
$delivery=static fn()=>true;
$deliveryOrder=$po->createDraft(20,10,88,'FIXTURE-DELIVERY',[['baseline_line_id'=>20,'quantity_milli'=>80000,'unit_price_cents'=>500]]);
$q=$db->prepare('SELECT id FROM office_work_budget_purchase_order_lines WHERE order_id=?');
$q->execute([$deliveryOrder]);$deliveryLine=(int)$q->fetchColumn();
stockReject(fn()=>$stock->receiveToStock(10,20,20,$deliveryLine,$h,1000,stockKey('draft-receipt'),'Conceptorder',$delivery),'Cannot receive a draft');
$issue->issue(20,$deliveryOrder,10);
stockReject(fn()=>$stock->receiveToStock(10,20,20,$deliveryLine,$h,1000,stockKey('denied-receipt'),'Ongecontroleerd',static fn()=>false),'Verified delivery evidence required');
stockReject(fn()=>$stock->receiveToStock(10,21,21,$deliveryLine,$h,1000,stockKey('wrong-receipt'),'Ander project',$delivery),'Receipt cannot move another project order');
$receipt1=$stock->receiveToStock(10,20,20,$deliveryLine,$h,30000,stockKey('receipt-one'),'Pakbon 1',$delivery);
$receiptId=$receipt1['receipt_id'];
stockExpect($receipt1['after']['physical_milli']===30000&&$receipt1['after']['reserved_milli']===30000&&$receipt1['after']['available_milli']===0,'Project warehouse receipt is dedicated, not free stock');
stockExpect($receipt1===$stock->receiveToStock(10,20,20,$deliveryLine,$h,30000,stockKey('receipt-one'),'Pakbon 1',$delivery),'Receipt replay does not add stock twice');
stockReject(fn()=>$stock->receiveToStock(10,20,20,$deliveryLine,$h,31000,stockKey('receipt-one'),'Pakbon 1',$delivery),'Changed receipt payload blocked');
$receipt2=$stock->receiveToStock(10,20,20,$deliveryLine,$h,20000,stockKey('receipt-two'),'Pakbon 2',$delivery);
stockExpect($receipt2['after']['physical_milli']===50000&&$receipt2['after']['available_milli']===0,'Partial receipts accumulate once');
stockReject(fn()=>$stock->receiveToStock(10,20,20,$deliveryLine,$h,31000,stockKey('overreceipt'),'Te veel',$delivery),'Cannot receive over open order balance');
$net=$stock->reserveAvailable(10,20,20,$h,stockKey('after-receipt'));
stockExpect($net['existing_order_coverage_milli']===80000&&$net['new_reservation_milli']===0&&$net['uncovered_milli']===0,'Receipt reservations are not counted twice as ordinary coverage');
$receiptIssue=$stock->issueReceipt(10,20,20,$h,$receiptId,20000,stockKey('receipt-issue'),'Naar project');
stockExpect($receiptIssue['after']['physical_milli']===30000&&$receiptIssue['after']['reserved_milli']===30000,'Receipt issue reduces both custody balances');
stockReject(fn()=>$stock->issueReceipt(10,20,20,$h,$receiptId,11000,stockKey('over-receipt-issue'),'Te veel'),'Cannot issue beyond receipt lot');
$receiptReturn=$stock->returnReceipt(10,20,20,$h,$receiptId,5000,stockKey('receipt-return'),'Herbruikbaar retour',true);
stockExpect($receiptReturn['after']['physical_milli']===35000&&$receiptReturn['after']['available_milli']===5000,'Receipt-backed reusable return becomes free stock once');
stockExpect($receiptReturn===$stock->returnReceipt(10,20,20,$h,$receiptId,5000,stockKey('receipt-return'),'Herbruikbaar retour',true),'Receipt-backed return replay');
$damagedReceipt=$stock->returnReceipt(10,20,20,$h,$receiptId,5000,stockKey('receipt-damaged'),'Beschadigd ontvangstretour',false,'fixture:damage-photo-receipt');
stockExpect($damagedReceipt['after']['physical_milli']===40000&&$damagedReceipt['after']['quarantined_milli']===5000
    &&$damagedReceipt['after']['available_milli']===5000&&$damagedReceipt['receipt_id']===$receiptId,
    'Damaged receipt-backed return preserves receipt provenance and is excluded from free stock');
stockReject(fn()=>$stock->resolveQuarantine(10,20,20,$h,1000,stockKey('receipt-wrong-source'),'Verkeerde bron','release','fixture:wrong-source'),
    'Ordinary disposition cannot consume receipt-backed quarantine');
stockReject(fn()=>$stock->resolveQuarantine(10,20,20,$h,1000,stockKey('receipt-wrong-lot'),'Verkeerde partij','release','fixture:wrong-lot',$receiptId+1),
    'Quarantine disposition cannot consume another receipt lot');
stockReject(fn()=>$stock->resolveQuarantine(10,20,20,$h,1000,stockKey('receipt-no-evidence'),'Geen bewijs','release',''),
    'Quarantine disposition requires evidence reference');
$receiptQuarantineRelease=$stock->resolveQuarantine(10,20,20,$h,2000,stockKey('receipt-quarantine-release'),'Hersteld na keuring','release','fixture:inspection-receipt',$receiptId);
stockExpect($receiptQuarantineRelease['after']['quarantined_milli']===3000&&$receiptQuarantineRelease['after']['available_milli']===7000,
    'Receipt-specific quarantine release is limited to that source lot');
$receiptQuarantineDispose=$stock->resolveQuarantine(10,20,20,$h,3000,stockKey('receipt-quarantine-dispose'),'Afgekeurd','dispose','fixture:disposal-receipt',$receiptId);
stockExpect($receiptQuarantineDispose['after']['quarantined_milli']===0&&$receiptQuarantineDispose['after']['physical_milli']===37000
    &&$receiptQuarantineDispose['after']['available_milli']===7000,'Receipt-specific quarantine disposal reconciles physical balance');
stockReject(fn()=>$stock->resolveQuarantine(10,20,20,$h,1,stockKey('receipt-quarantine-over'),'Te veel','release','fixture:inspection-over',$receiptId),
    'Quarantine disposition cannot exceed the remaining source lot');
stockReject(fn()=>$stock->returnReceipt(10,20,20,$h,$receiptId,16000,stockKey('over-receipt-return'),'Te veel',true),'Return cannot exceed net receipt issue');
$releasedReceipt=$stock->releaseReceipt(10,20,20,$h,$receipt2['receipt_id'],10000,stockKey('receipt-release'),'Niet nodig');
stockExpect($releasedReceipt['after']['physical_milli']===37000&&$releasedReceipt['after']['available_milli']===17000,'Release unused delivery does not change physical stock');
$otherProject=$stock->reserveAvailable(10,21,21,$h,stockKey('released-other'));
stockExpect($otherProject['new_reservation_milli']===17000,'Only explicitly released/returned stock is available to other project');
$netAfterReturn=$stock->reserveAvailable(10,20,20,$h,stockKey('released-coverage'));
stockExpect($netAfterReturn['existing_order_coverage_milli']===60000&&$netAfterReturn['uncovered_milli']===20000,'Returned or released purchase coverage is no longer dedicated');
$receiptService=new PurchaseReceiptService($db,static fn()=>true);
$direct=$receiptService->receive(20,$deliveryLine,10,5000,stockKey('direct-receipt'));
$beforeDirect=$stock->snapshot(10,$h);
stockReject(fn()=>$stock->receiveToStock(10,20,20,$deliveryLine,$h,5000,stockKey('direct-receipt'),'Geen herclassificatie',$delivery),'Existing direct receipt cannot be silently reclassified');
stockExpect($stock->snapshot(10,$h)===$beforeDirect,'Direct project delivery does not change warehouse stock');

$db->exec("CREATE TRIGGER fixture_fail_receipt_audit BEFORE INSERT ON office_stock_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture receipt audit failure'");
$failed=false;
try {$stock->receiveToStock(10,20,20,$deliveryLine,$h,1000,stockKey('receipt-rollback'),'Pakbon rollback',$delivery);} catch(PDOException $err){$failed=true;}
$db->exec('DROP TRIGGER fixture_fail_receipt_audit');
stockExpect($failed&&$stock->snapshot(10,$h)===$beforeDirect,'Receipt audit failure rolls back warehouse balance');
stockExpect((int)$db->query("SELECT COUNT(*) FROM office_work_budget_receipts WHERE receipt_key='".stockKey('receipt-rollback')."'")->fetchColumn()===0,'Receipt audit failure rolls back canonical receipt');

$raceOrder=$po->createDraft(22,10,88,'FIXTURE-RACE-DELIVERY',[['baseline_line_id'=>22,'quantity_milli'=>40000,'unit_price_cents'=>500]]);
$issue->issue(22,$raceOrder,10);
$q->execute([$raceOrder]);$raceLine=(int)$q->fetchColumn();
$raceBefore=$stock->snapshot(10,$h);
$sameReceipt=stockRace($db,$h,[[22,22,$raceLine,$h,20000,'race-receipt'],[22,22,$raceLine,$h,20000,'race-receipt']],'--receive');
stockExpect($sameReceipt[0]===$sameReceipt[1]&&$stock->snapshot(10,$h)['physical_milli']===$raceBefore['physical_milli']+20000,'Concurrent receipt retry adds stock once');
stockExpect((int)$db->query("SELECT COUNT(*) FROM office_work_budget_receipts WHERE receipt_key='".stockKey('race-receipt')."'")->fetchColumn()===1,'Exactly one canonical receipt for concurrent retry');

stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_events WHERE request_key='".stockKey('project1')."'")->fetchColumn()===1,'Single immutable event for repeated request');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_positions p WHERE p.reserved_milli<>((SELECT COALESCE(SUM(r.held_milli),0) FROM office_stock_reservations r WHERE r.position_id=p.id)+(SELECT COALESCE(SUM(a.held_milli),0) FROM office_stock_receipt_allocations a WHERE a.position_id=p.id))')->fetchColumn()===0,'All balances reconcile to persisted reservations');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_positions WHERE reserved_milli>physical_milli')->fetchColumn()===0,'No overallocated physical position');
// Review regression: a newer unlocked revision must block fresh allocations
// and combined procurement on the old locked budget, even with usable stock.
// Keep existing old reservations releasable (covered above).
$source->execute([26,26]);
$baseline->execute([26,26,'2026-12-01 09:00:00',1]);
$baseline->execute([27,26,null,2]);
$line->execute([2601,26,'material','0.000','1000000.0000']);
$identity->execute([2601,'KIT-01','300 ml','st']);
$line->execute([2701,27,'material','0.000','1000000.0000']);
$identity->execute([2701,'KIT-01','300 ml','st']);
$oldStock=$stock->snapshot(10,$pos);
$oldEvents=(int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn();
stockReject(fn()=>$stock->reserveAvailable(10,26,2601,$pos,stockKey('review-old-locked')),
    'Latest unlocked revision blocks new standalone reservation against older locked budget');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,26,2601,stockKey('review-old-combined'),stockFixtureScope([$main]),$offer),
    'Latest unlocked revision blocks combined reservation and purchase concept against older locked budget');
stockReject(fn()=>$stock->reserveAvailable(10,26,2701,$pos,stockKey('review-new-unlocked')),
    'Unaccepted newest source cannot itself reserve stock');
stockReject(fn()=>$stock->reserveAndDraftForLine(10,26,2701,stockKey('review-new-combined'),stockFixtureScope([$main]),$offer),
    'Unaccepted newest source cannot itself create purchase concept');
stockExpect($stock->snapshot(10,$pos)===$oldStock
    &&(int)$db->query('SELECT COUNT(*) FROM office_stock_events')->fetchColumn()===$oldEvents,
    'Rejected stale and unlocked allocations leave stock balance, revision and audit unchanged');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_reservations WHERE project_id=26')->fetchColumn()===0
    &&(int)$db->query('SELECT COUNT(*) FROM office_stock_procurement_actions WHERE project_id=26')->fetchColumn()===0
    &&(int)$db->query('SELECT COUNT(*) FROM office_work_budget_purchase_orders WHERE project_id=26')->fetchColumn()===0,
    'Rejected stale and unlocked procurement leaves neither reservations, actions nor draft orders');
$db->exec("UPDATE office_calc_work_budget_baselines SET locked_at='2026-12-12 10:00:00' WHERE id=27");
stockReject(fn()=>$stock->reserveAvailable(10,26,2601,$pos,stockKey('review-old-after-lock')),
    'Old revision remains superseded after newest revision is locked');
require_once __DIR__.'/StockReceiptPickFixture.php';
stockReceiptPickFixture($db,$stock,$po,$issue);
echo "OFFICE_STOCK_LEDGER_MARIADB=PASS checks=".$checks."\n";
$beforeHttp=$checks;
require_once __DIR__.'/OfficeStockWorkspaceHttpFixture.php';
stockWorkspaceHttpTest($db);
echo "OFFICE_STOCK_WORKSPACE_HTTP_CHECKS=".($checks-$beforeHttp)."\n";
$beforeControl=$checks;
require_once __DIR__.'/StockPurchaseControlFixture.php';
stockPurchaseControlFixture($db);
echo "OFFICE_STOCK_PURCHASE_CONTROL_AND_HTTP_CHECKS=".($checks-$beforeControl)."\n";
$beforePlanning=$checks;
require_once __DIR__.'/StockMaterialPlanningFixture.php';
stockMaterialPlanningFixture($db);
echo "OFFICE_STOCK_MATERIAL_PLANNING_CHECKS=".($checks-$beforePlanning)."\n";


// Modern immutable execution fixture: three financial packages, 300 actual
// pieces. Use the real recipe/snapshot kernel and an accepted quotation
// binding; all preceding fixtures cover the pre-execution legacy schema.
require_once __DIR__.'/../src/Calculation/OfficeCalcExecutionSnapshot.php';
require_once __DIR__.'/../src/WorkingBudget/MaterialIdentityReadModel.php';
$checksBeforePhysical=$checks;
$db->exec('ALTER TABLE office_calc_crm_acceptance_transfers ADD crm_opportunity_id BIGINT UNSIGNED NULL, ADD accepted_revision VARCHAR(191) NULL, ADD calculation_id BIGINT UNSIGNED NULL');
$db->exec('ALTER TABLE office_calc_work_budget_lines ADD source_line_id VARCHAR(128) NULL, ADD budget_cents BIGINT UNSIGNED NULL,
    ADD unit_cost_decimal DECIMAL(20,4) NULL, ADD budget_decimal DECIMAL(24,4) NULL, ADD activity_ref VARCHAR(128) NULL');
foreach([
    'office_quotation_budget_bindings(quotation_id BIGINT UNSIGNED,quotation_version INT,opportunity_id BIGINT UNSIGNED,draft_id BIGINT UNSIGNED,calculation_version INT,cost_json LONGTEXT,cost_sha256 CHAR(64))',
    'office_quotation_versions(quotation_id BIGINT UNSIGNED,version INT,snapshot_json LONGTEXT,snapshot_sha256 CHAR(64))',
    'office_order_quotation_numbers(quotation_id BIGINT UNSIGNED,quotation_version INT,series_id BIGINT UNSIGNED,calculation_version INT,snapshot_sha256 CHAR(64))',
    'office_order_number_series(id BIGINT UNSIGNED PRIMARY KEY,calculation_id BIGINT UNSIGNED)',
    'office_calc_crm_drafts(id BIGINT UNSIGNED PRIMARY KEY,opportunity_id BIGINT UNSIGNED,calculation_id BIGINT UNSIGNED)',
    'calculations(id BIGINT UNSIGNED PRIMARY KEY,office_calculation_id BIGINT UNSIGNED)',
    'calculation_versions(id BIGINT UNSIGNED PRIMARY KEY,calculation_id BIGINT UNSIGNED,version_no INT)'
] as $schema)$db->exec('CREATE TABLE '.$schema.' ENGINE=InnoDB');
$element=['id'=>9,'building_id'=>8,'revision'=>2,'housing_type_id'=>null,'quantity'=>'16','unit'=>'st','description'=>'Fictieve kozijnen'];
$input=['recipe_instance_id'=>'blocks','recipe_name'=>'Kozijnen','lines'=>[
    ['key'=>'screws','description'=>'Schroeven','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'12','unit_cost'=>'10','loss_pct'=>'10','package_size'=>'100','price_basis'=>'package'],
]];
$projection=\Brebo\Office\Calculation\OfficeCalcBuildingRecipe::calculate($input,$element);
$recipe=['instance_id'=>'blocks','name'=>'Kozijnen','source'=>$element,'input'=>$projection['input'],'price_snapshots'=>[],'rate_snapshots'=>[]];
$recipe['snapshot_hash']=hash('sha256',json_encode($recipe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$raw=['id'=>2801,'code'=>'M:rcp-blocks-screws','description'=>'Schroeven','quantity'=>'3.0000','unit'=>'verpakking',
    'labour_unit_cost'=>'0.0000','material_unit_cost'=>'10.0000','equipment_unit_cost'=>'0.0000','subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000',
    'source_details'=>json_encode([\Brebo\Office\Calculation\OfficeCalcBuildingRecipe::METADATA_KEY=>$recipe],JSON_THROW_ON_ERROR)];
$sourceHash=hash('sha256','fixture physical material snapshot');
$execution=\Brebo\Office\Calculation\OfficeCalcExecutionSnapshot::build([$raw],$sourceHash);
$cost=['native_calculation_id'=>280,'native_version_id'=>281,'source_hash'=>$sourceHash,'execution_snapshot'=>$execution,
    'lines'=>[['line_id'=>'2801-material','quantity_decimal'=>'3.0000','unit_cost_decimal'=>'10.0000','cost_type'=>'material','description'=>'Schroeven']]];
$costJson=json_encode($cost,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$costHash=hash('sha256',$costJson);
$quoteJson=json_encode(['execution_snapshot_schema'=>1],JSON_THROW_ON_ERROR);$quoteHash=hash('sha256',$quoteJson);
$db->exec("INSERT INTO office_projects VALUES(28,'Fysieke materiaalbron fixture')");
$db->exec("INSERT INTO office_project_memberships VALUES(28,10,'manage')");
$db->exec("INSERT INTO office_project_wbs_nodes(id,project_id,code,title) VALUES(280,28,'WP-28','Montage')");
$db->exec("INSERT INTO office_project_plan_activities(id,project_id,wbs_node_id,code,title,starts_at,ends_at,planned_minutes,status,revision,created_by,updated_by)
    VALUES(2801,28,280,'M28-A','Montage','2027-03-22 07:00:00','2027-03-22 16:00:00',480,'ready',1,10,10)");
$db->exec('INSERT INTO office_calc_crm_drafts VALUES(28,28,28);INSERT INTO calculations VALUES(280,28);INSERT INTO calculation_versions VALUES(281,280,1);INSERT INTO office_order_number_series VALUES(28,28)');
$db->prepare('INSERT INTO office_quotation_budget_bindings VALUES(28,1,28,28,1,?,?)')->execute([$costJson,$costHash]);
$db->prepare('INSERT INTO office_quotation_versions VALUES(28,1,?,?)')->execute([$quoteJson,$quoteHash]);
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(28,1,28,1,?)')->execute([$quoteHash]);
$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers(id,office_project_id,crm_opportunity_id,accepted_revision,calculation_id) VALUES(28,28,28,?,28)')
    ->execute(['quotation-28-v1-'.$costHash]);
$db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(28,28,'2026-12-12 10:00:00',1)");
$db->exec("INSERT INTO office_calc_work_budget_lines(id,baseline_id,cost_type,quantity,quantity_decimal,source_line_id,budget_cents,unit_cost_decimal,budget_decimal)
    VALUES(2801,28,'material',3,3.0000,'2801-material',3000,10.0000,30.0000)");
$db->exec("INSERT INTO office_work_budget_material_identity(baseline_line_id,article_code,specification,unit) VALUES(2801,'KIT-01','300 ml','st')");
$physicalReader=new \Brebo\Office\WorkingBudget\MaterialIdentityReadModel($db);
$material=$physicalReader->forBaseline(28);
stockExpect(count($material['groups'])===1&&$material['groups'][0]['quantity_milli']===300000
    &&$material['groups'][0]['budget_cents']===3000&&$material['unmatched']===[],'Procurement uses physical pieces, retains original 30 EUR budget');
$keys=['OFFICE_BASE_PATH','OFFICE_TEST_STOCK_ENABLED','OFFICE_TEST_STOCK_SCHEMA_VERIFIED','OFFICE_TEST_STOCK_PLANNING_ENABLED','OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED'];
$previousFlags=[];foreach($keys as $key)$previousFlags[$key]=getenv($key);
try{
    putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_STOCK_ENABLED=enabled');
    putenv('OFFICE_TEST_STOCK_SCHEMA_VERIFIED=enabled');putenv('OFFICE_TEST_STOCK_PLANNING_ENABLED=enabled');
    putenv('OFFICE_TEST_STOCK_PROCUREMENT_CONTROL_ENABLED=disabled');
    $schedule=new \Brebo\Office\WorkingBudget\ProjectMaterialSchedule($db);
    $schedule->assign(28,10,2801,2801,1,0,'Fictieve volledige fysieke behoefte');
    $planning=$schedule->forProject(28,10);
    stockExpect(count($planning['rows'])===1&&$planning['rows'][0]['material']['quantity_milli']===300000
        &&$planning['rows'][0]['state']==='scheduled','Planning reads the same physical basis');
    // A changed identity unit must not reinterpret a package as a piece.
    $manual=$po->createDraft(28,10,88,'FIXTURE-PHYSICAL-MANUAL',[['baseline_line_id'=>2801,'quantity_milli'=>1000,'unit_price_cents'=>500]]);
    $db->exec("UPDATE office_work_budget_material_identity SET unit='verpakking' WHERE baseline_line_id=2801");
    $mismatch=$physicalReader->forBaseline(28);
    stockExpect($mismatch['groups']===[]&&$mismatch['unmatched'][0]['reason']==='physical_unit_mismatch','Incompatible unit is explicit and never falls back to three financial packages');
    stockExpect($schedule->forProject(28,10)['rows'][0]['state']==='invalid_material','Planning blocks mismatched physical unit');
    stockReject(fn()=>$po->createDraft(28,10,88,'FIXTURE-PHYSICAL-WRONG-UNIT',[['baseline_line_id'=>2801,'quantity_milli'=>1000,'unit_price_cents'=>500]]),'Manual draft rejects incompatible accepted physical unit');
    stockReject(fn()=>$issue->issue(28,$manual,10),'Existing draft cannot be newly issued under a mismatched physical unit');
    stockExpect($db->query('SELECT status FROM office_work_budget_purchase_orders WHERE id='.$manual)->fetchColumn()==='draft','Rejected issue leaves draft unchanged');
    $db->exec("UPDATE office_work_budget_purchase_orders SET status='cancelled' WHERE id=".$manual);
    $db->exec("UPDATE office_work_budget_material_identity SET unit='st' WHERE baseline_line_id=2801");
    $location=$stock->registerLocation(10,'PHYS-28','Fysieke bron fixture');
    $position=$stock->registerPosition(10,$location,1);
    $stock->recordCount(10,$position,200000,0,stockKey('physical-count'),'Fictieve telling 200 stuks');
    $balance=$stock->snapshot(10,$position);
    $db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=? WHERE quotation_id=28')->execute([$costJson.' ']);
    stockReject(fn()=>$physicalReader->forBaseline(28),'Damaged accepted hash blocks procurement');
    stockReject(fn()=>$schedule->forProject(28,10),'Damaged accepted hash blocks planning');
    stockReject(fn()=>$stock->reserveAvailable(10,28,2801,$position,stockKey('physical-bad-hash')),'Damaged accepted hash blocks reservation');
    stockExpect($stock->snapshot(10,$position)===$balance,'Rejected source leaves stock balance and revision unchanged');
    $db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=? WHERE quotation_id=28')->execute([$costJson]);
    $result=$stock->reserveAndDraftForLine(10,28,2801,stockKey('physical-order'),stockFixtureScope([$location]),stockFixtureOffer());
    stockExpect($result['budget_milli']===300000&&$result['new_reservation_milli']===200000
        &&$result['shortage_before_draft_milli']===100000&&$result['draft']['quantity_milli']===100000
        &&$result['draft']['rounding_surplus_milli']===0&&$result['draft']['status']==='draft','Reserve 200 physical pieces and draft only the missing 100, without applying loss or package factor twice');
    $repeat=$stock->reserveAvailable(10,28,2801,$position,stockKey('physical-recheck'));
    stockExpect($repeat['budget_milli']===300000&&$repeat['new_reservation_milli']===0&&$repeat['uncovered_milli']===0
        &&$repeat['existing_order_coverage_milli']===100000,'Existing physical coverage prevents double procurement');
    stockExpect($physicalReader->forBaseline(28)===$material,'Material read and financial baseline remain unchanged by stock actions');
    $unknown=\Brebo\Office\WorkingBudget\MaterialIdentityReadModel::physicalBasis(
        ['source_line_id'=>'2801-material','quantity_decimal'=>'3.0000'],
        ['2801-material'=>array_replace($execution['rows'][0],['physical_quantity'=>null,'physical_quantity_reason'=>'package_quantity_precision'])],'st');
    stockExpect($unknown['quantity_milli']===null&&$unknown['reason']==='physical_quantity_unknown','Unknown physical quantity does not become financial quantity');
    $precision=\Brebo\Office\WorkingBudget\MaterialIdentityReadModel::physicalBasis(
        ['source_line_id'=>'2801-material','quantity_decimal'=>'3.0000'],
        ['2801-material'=>array_replace($execution['rows'][0],['physical_quantity'=>'1.2345'])],'st');
    stockExpect($precision['quantity_milli']===null&&$precision['reason']==='quantity_precision_not_supported','Physical fourth decimal is not rounded away');
    require_once __DIR__.'/ProjectStockCustodyReadModelTest.php';
    stockCustodyReadModelTest($db,$stock,$po,$issue,$position);
}finally{foreach($previousFlags as $key=>$value)putenv($value===false?$key:$key.'='.$value);}
echo "OFFICE_STOCK_ACCEPTED_PHYSICAL_QUANTITY_CHECKS=".($checks-$checksBeforePhysical)."\n";
