<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdHoursSnapshotStore.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_ftd_hours_snapshot_migration.php';
use Brebo\Office\Inzet\OfficeFtdHoursSnapshotStore as Store;
use Brebo\Office\Inzet\OfficeFtdHoursSnapshot as Snapshot;

function checkStore(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function rejectStore(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException|JsonException $e){return;}throw new RuntimeException('Unsafe FTD storage accepted');}
$db=new PDO((string)getenv('OFFICE_FTD_SNAPSHOT_CI_DSN'),(string)getenv('OFFICE_FTD_SNAPSHOT_CI_USER'),
    (string)getenv('OFFICE_FTD_SNAPSHOT_CI_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
checkStore($db->query('SELECT DATABASE()')->fetchColumn()==='office_ftd_hours_ci','Non-fixture database');
$db->exec('CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,
 applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
officeTestMigrateFtdHoursSnapshots($db,dirname(__DIR__));
officeTestMigrateFtdHoursSnapshots($db,dirname(__DIR__));
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED=enabled');putenv('OFFICE_FTD_SNAPSHOT_CI=enabled');
$scope=['source_instance'=>'ftd-test','works'=>[[11,101],[12,102]],'people'=>[[21,201]],'first_week'=>[2026,50],'last_week'=>[2027,1]];
$row=['source_id'=>31,'source_generation'=>301,'person_id'=>21,'person_generation'=>201,'project_id'=>11,'project_generation'=>101,
    'person_archived'=>false,'project_archived'=>false,'work_date'=>'2026-12-07','written_hours_decimal'=>'8.0','ftd_status'=>'submitted','ftd_invoiced'=>false];
$projects=[['source_instance'=>'ftd-test','id'=>11,'generation'=>101,'office_project_id'=>51],
    ['source_instance'=>'ftd-test','id'=>12,'generation'=>102,'office_project_id'=>52]];
$people=[['source_instance'=>'ftd-test','id'=>21,'generation'=>201,'office_person_id'=>61]];
$envelope=static function(array $rows,string $stamp,?array $sc=null)use($scope):string{
    $sc=$sc??$scope;
    foreach($rows as &$r){$r['content_sha256']=Snapshot::digest($r);}unset($r);
    $v=['schema'=>'ftd-written-hours/v1','source_instance'=>$sc['source_instance'],'scope_sha256'=>Snapshot::digest($sc),'scope'=>$sc,
        'year'=>2026,'week'=>50,'start_date'=>'2026-12-07','end_date'=>'2026-12-13','ftd_week_status'=>'open','complete'=>true,
        'row_count'=>count($rows),'records'=>$rows];
    $v['snapshot_sha256']=Snapshot::digest($v);$v['snapshot_started_at']=$stamp;return json_encode($v,JSON_THROW_ON_ERROR);
};
$t0='2026-12-12T12:00:00.100000+00:00';$t1='2026-12-12T12:00:00.200000+00:00';
$t2='2026-12-12T12:00:50.300000+00:00';$t3='2026-12-12T12:00:51.000000+00:00';
$t4='2026-12-12T12:00:52.000000+00:00';$now=strtotime('2026-12-12T12:01:00+00:00');
$old=$envelope([$row],$t0);$store=new Store($db);
$receive=static fn(string $raw,?array $sc=null,?array $pm=null,?array $pe=null)=>$store->receive($raw,$sc??$scope,2026,50,$pm??$projects,$pe??$people,$now,120);
// Independent current reader with explicit time.
$read=static fn(int $at)=>$store->current($scope,2026,50,$projects,$people,$at,120);
checkStore($read($now)===null,'Invented source snapshot');
$r=$receive($old);
checkStore($r['revision']===1&&!$r['replay']&&$r['row_count']===1&&!$r['review_required'],'First revision wrong');
$r=$receive($old);checkStore($r['replay']&&$r['revision']===1,'Replay duplicated');
$r=$receive($envelope([$row],$t2));checkStore($r['revision']===1&&$r['source_watermark']===$t2,'Identical refresh lost watermark');
rejectStore(fn()=>$receive($envelope([$row],$t1)));
rejectStore(fn()=>$receive($envelope([array_replace($row,['written_hours_decimal'=>'5.0'])],$t2)));
$r=$read($now+100);
checkStore($r['fresh']&&$r['source_watermark']===$t2&&$r['rows'][0]['written_seconds']===28800&&!isset($r['raw_envelope']),'Current projection/watermark failed');
checkStore(!$read($now+120)['fresh'],'Expired watermark marked fresh');
$updated=$envelope([array_replace($row,['written_hours_decimal'=>'5.0'])],$t3);
$r=$receive($updated);checkStore($r['revision']===2&&$r['changed']===1&&$r['review_required'],'Correction lost');
$other=array_replace($projects[0],['office_project_id'=>53]);rejectStore(fn()=>$receive($updated,null,[$other,$projects[1]]));
$changedScope=array_replace($scope,['last_week'=>[2027,2]]);
rejectStore(fn()=>$receive($envelope([$row],$t4,$changedScope),$changedScope));
rejectStore(fn()=>$receive($updated,null,null,[]));
checkStore($read($now)['revision']===2,'Rejected change advanced history');
$r=$receive($envelope([],$t4));
checkStore($r['revision']===3&&$r['withdrawal_candidates']===1&&!$r['withdrawal_write_allowed'],'Withdrawal was applied or lost');
$r=$receive($envelope([],$t4));checkStore($r['replay']&&$r['review_required'],'Pending source review lost on replay');
checkStore((int)$db->query('SELECT COUNT(*) FROM office_ftd_hours_snapshots')->fetchColumn()===3,'Evidence duplicated');
checkStore($db->query('SELECT raw_envelope FROM office_ftd_hours_snapshots WHERE revision_no=1')->fetchColumn()===$old,'Original source altered');
$restart=new Store($db);
checkStore($restart->current($scope,2026,50,$projects,$people,$now,120)['source_review_required'],'Review did not survive restart');
putenv('OFFICE_BASE_PATH=/office');
rejectStore(fn()=>$read($now));putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED=disabled');rejectStore(fn()=>$read($now));
putenv('OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED=enabled');
$t5='2026-12-12T12:00:53.000000+00:00';
foreach([
    ['source_id'=>42],
    ['project_id'=>12,'project_generation'=>102],
    ['work_date'=>'2026-12-08'],
] as $change) {
    rejectStore(fn()=>$receive($envelope([array_replace($row,$change)],$t5)));
    checkStore($read($now)['revision']===3,'Conflicting historical generation advanced stream');
}
// Same generation + same tuple can reappear, but withdrawal review remains pending.
$r=$receive($envelope([$row],$t5));
checkStore($r['revision']===4&&$r['review_required'],'Historical reappearance lost review');
$t6='2026-12-12T12:00:54.000000+00:00';
$next=$envelope([array_replace($row,['written_hours_decimal'=>'6.0'])],$t6);
// Both reads and writes must reject a deleted, damaged or wrongly marked *old* revision.
foreach([
    "DELETE FROM office_ftd_hours_snapshots WHERE revision_no=1",
    "UPDATE office_ftd_hours_snapshots SET raw_envelope='tampered' WHERE revision_no=1",
    "UPDATE office_ftd_hours_snapshots SET review_required=0 WHERE revision_no=2",
    "UPDATE office_ftd_hours_streams SET review_required=0",
    "UPDATE office_ftd_hours_snapshots SET raw_envelope='tampered' WHERE revision_no=4",
] as $sql) {
    // Committed corruption is required because the service owns its transaction.
    $backup=$db->query('SELECT * FROM office_ftd_hours_snapshots ORDER BY revision_no')->fetchAll(PDO::FETCH_ASSOC);
    $db->exec($sql);
    rejectStore(fn()=>$read($now));
    rejectStore(fn()=>$receive($next));
    checkStore((int)$db->query('SELECT latest_revision FROM office_ftd_hours_streams')->fetchColumn()===4,'Damaged history advanced stream');
    // Fixture-only restoration, never an application repair path.
    $db->exec('DELETE FROM office_ftd_hours_snapshots');
    $restore=$db->prepare('INSERT INTO office_ftd_hours_snapshots
        (source_instance,iso_year,iso_week,revision_no,content_sha256,raw_sha256,source_at,received_at,review_required,raw_envelope)
        VALUES(?,?,?,?,?,?,?,?,?,?)');
    foreach($backup as $saved)$restore->execute(array_values($saved));
    $db->exec('UPDATE office_ftd_hours_streams SET review_required=1');
    checkStore($read($now)['revision']===4,'Fixture restoration failed');
}
$r=$receive($next);
checkStore($r['revision']===5&&$r['review_required'],'Intact history did not accept later correction');
echo "FTD_HOURS_SNAPSHOT_STORE_MARIADB_PASS\n";
