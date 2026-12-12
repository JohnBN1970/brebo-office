<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/StockLedgerService.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseOrderService.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseOrderIssueService.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_stock_ledger_migration.php';

use Brebo\Office\WorkingBudget\StockLedgerService;
use Brebo\Office\WorkingBudget\PurchaseOrderService;
use Brebo\Office\WorkingBudget\PurchaseOrderIssueService;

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

// Separate processes with independent PDO connections contend for actual row locks.
if (($argv[1]??'')==='--worker') {
    $db=stockFixtureConnection();$service=stockFixtureService($db);
    for ($i=0;$i<4;++$i) {
        try {
            $r=$service->reserveAvailable(10,(int)$argv[2],(int)$argv[3],(int)$argv[4],stockKey($argv[5]));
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
foreach (['office-work-budget-material-identity.sql','office-work-budget-procurement.sql'] as $file) {
    $sql=file_get_contents(dirname(__DIR__).'/deployment/hostinger/sql/'.$file);
    if (!is_string($sql)) throw new RuntimeException('Existing procurement schema unavailable.');
    $sql=preg_replace('/--[^\n]*/','',$sql);
    foreach (array_filter(array_map('trim',explode(';',$sql))) as $statement) $db->exec($statement);
}
officeTestMigrateStockLedger($db,dirname(__DIR__));
officeTestMigrateStockLedger($db,dirname(__DIR__));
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
function stockRace(PDO $db,int $lockPosition,array $jobs): array
{
    $processes=[];$results=[];
    $db->beginTransaction();
    try {
        $q=$db->prepare('SELECT id FROM office_stock_positions WHERE id=? FOR UPDATE');
        $q->execute([$lockPosition]);$q->fetchColumn();$q->closeCursor();
        foreach ($jobs as $job) {
            $cmd=[PHP_BINARY,__FILE__,'--worker',...array_map('strval',$job)];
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

stockExpect((int)$db->query("SELECT COUNT(*) FROM office_stock_events WHERE request_key='".stockKey('project1')."'")->fetchColumn()===1,'Single immutable event for repeated request');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_positions p WHERE p.reserved_milli<>(SELECT COALESCE(SUM(r.held_milli),0) FROM office_stock_reservations r WHERE r.position_id=p.id)')->fetchColumn()===0,'All balances reconcile to persisted reservations');
stockExpect((int)$db->query('SELECT COUNT(*) FROM office_stock_positions WHERE reserved_milli>physical_milli')->fetchColumn()===0,'No overallocated physical position');
echo "OFFICE_STOCK_LEDGER_MARIADB=PASS checks=".$checks."\n";
