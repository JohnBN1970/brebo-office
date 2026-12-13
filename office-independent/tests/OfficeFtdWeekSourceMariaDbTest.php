<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Inzet/OfficeFtdWeekSource.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetWeekSnapshot.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetHoursOverview.php';
require_once dirname(__DIR__).'/src/Inzet/OfficeInzetPlanningWorkbench.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_ftd_project_link_migration.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_ftd_person_link_migration.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_ftd_hours_snapshot_migration.php';

use Brebo\Office\Inzet\OfficeFtdHoursSnapshot as Ftd;
use Brebo\Office\Inzet\OfficeFtdHoursSnapshotStore;
use Brebo\Office\Inzet\OfficeFtdPersonLinkStore;
use Brebo\Office\Inzet\OfficeFtdWeekSource;
use Brebo\Office\Inzet\OfficeInzetWeekSnapshot;
use Brebo\Office\Inzet\OfficeInzetPlanningWorkbench;
use Brebo\Office\Inzet\OfficeInzetHoursOverview;
use Brebo\Office\Project\OfficeFtdProjectTransfer;

function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function reject(callable $fn):void {
    try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}
    throw new RuntimeException('Unsafe week source accepted');
}
check(PHP_SAPI==='cli'&&getenv('OFFICE_FTD_WEEK_CI')==='enabled','Fixture only');
$db=new PDO('mysql:host=127.0.0.1;port=3306;dbname=u213420663_office_test;charset=utf8mb4',
    (string)getenv('OFFICE_FTD_WEEK_CI_USER'),(string)getenv('OFFICE_FTD_WEEK_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
check($db->query('SELECT DATABASE()')->fetchColumn()==='u213420663_office_test'
    &&(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()===0,
    'Refuse nonempty database');
foreach([
 'CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE office_test_site_administrators(operator_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB',
 'CREATE TABLE office_projects(id BIGINT UNSIGNED PRIMARY KEY,title VARCHAR(200),status VARCHAR(40)) ENGINE=InnoDB',
 'CREATE TABLE office_project_memberships(project_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,permission VARCHAR(10),PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB',
 'CREATE TABLE office_inzet_people(id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(200),active TINYINT,personnel_number VARCHAR(40)) ENGINE=InnoDB',
 'CREATE TABLE office_inzet_project_team(project_id BIGINT UNSIGNED,person_id BIGINT UNSIGNED,PRIMARY KEY(project_id,person_id)) ENGINE=InnoDB',
 'CREATE TABLE office_inzet_availability(person_id BIGINT UNSIGNED,starts_at DATETIME,ends_at DATETIME,availability_kind VARCHAR(30)) ENGINE=InnoDB',
 'CREATE TABLE office_onsite_event_inbox(event_id VARCHAR(64) PRIMARY KEY,person_id BIGINT UNSIGNED,project_id BIGINT UNSIGNED,zone_id BIGINT UNSIGNED,event_kind VARCHAR(10),occurred_at_utc DATETIME) ENGINE=InnoDB',
 'INSERT INTO office_operator_accounts VALUES(7,1),(8,1),(9,1)',
 'INSERT INTO office_test_site_administrators VALUES(7),(8)',
 "INSERT INTO office_projects VALUES(51,'Fixture A','active'),(52,'Fixture B','active')",
 "INSERT INTO office_project_memberships VALUES(51,7,'manage'),(52,7,'manage'),(51,8,'read'),(52,8,'manage'),(51,9,'manage'),(52,9,'manage')",
 "INSERT INTO office_inzet_people VALUES(61,'Fixture medewerker',1,'T001')",
 'INSERT INTO office_inzet_project_team VALUES(51,61),(52,61)'
] as $sql)$db->exec($sql);
foreach(['officeTestMigrateFtdProjectLinks','officeTestMigrateFtdPersonLinks','officeTestMigrateFtdHoursSnapshots'] as $migrate){
    $migrate($db,dirname(__DIR__));$migrate($db,dirname(__DIR__));
}
foreach([
 'OFFICE_BASE_PATH=/office-test','OFFICE_TEST_FTD_SOURCE_INSTANCE=ftd-fixture',
 'OFFICE_TEST_FTD_PROJECT_MAPPING_SCHEMA_VERIFIED=enabled','OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_VERIFIED=enabled',
 'OFFICE_TEST_FTD_SNAPSHOT_SCHEMA_VERIFIED=enabled','OFFICE_ONSITE_SCHEMA_VERIFIED=enabled',
 'OFFICE_TEST_FTD_WEEK_READ_ENABLED=enabled','OFFICE_TEST_FTD_WEEK_REFRESH_ENABLED=enabled','OFFICE_TEST_FTD_PERSON_REVIEW_ENABLED=enabled',
 'OFFICE_TEST_FTD_HOURS_FEED_ENABLED=enabled','OFFICE_TEST_FTD_HOURS_FEED_TOKEN=',
 'OFFICE_TEST_FTD_WEEK_MAX_AGE_SECONDS=600','OFFICE_TEST_FTD_WEEK_TOLERANCE_SECONDS=0',
 'OFFICE_TEST_INZET_SHIFTS_ENABLED=disabled','OFFICE_TEST_INZET_ONSITE_WEEK_ACTUALS_ENABLED=disabled',
 'OFFICE_TEST_INZET_CLOSED_HOLIDAYS='
] as $value)putenv($value);
$root=sys_get_temp_dir().'/ftd-week-fixture-'.bin2hex(random_bytes(12));
check(mkdir($root,0700)&&mkdir($root.'/private',0700)&&mkdir($root.'/web',0700),'Fixture directories');
putenv('OFFICE_TEST_FTD_IMPORT_ROOT='.$root.'/private');
$_SERVER['DOCUMENT_ROOT']=$root.'/web';
$now=time();$utc=new DateTimeZone('UTC');$local=new DateTimeZone('Europe/Brussels');
$day=(new DateTimeImmutable('@'.$now))->setTimezone($local)->modify('monday this week')->modify('-7 days')->setTime(0,0);
$year=(int)$day->format('o');$week=(int)$day->format('W');$date=$day->format('Y-m-d');
$stamp=(new DateTimeImmutable('@'.($now-30)))->setTimezone($utc)->format('Y-m-d\TH:i:s.uP');
$scope=['source_instance'=>'ftd-fixture','works'=>[[11,101],[12,102]],'people'=>[[21,201]],
    'first_week'=>[$year,$week],'last_week'=>[$year,$week]];
$projects=['schema'=>'ftd-project-export/v1','source_instance'=>'ftd-fixture','exported_at'=>$stamp,
    'customer_source_available'=>false,'project_count'=>2,'projects'=>[
        ['id'=>11,'generation'=>101,'name'=>'Fixture A','archived'=>false,'customer'=>null],
        ['id'=>12,'generation'=>102,'name'=>'Fixture B','archived'=>false,'customer'=>null]]];
$people=['schema'=>'ftd-person-export/v1','source_instance'=>'ftd-fixture','exported_at'=>$stamp,
    'person_count'=>1,'people'=>[['id'=>21,'generation'=>201,'name'=>'Fixture medewerker','archived'=>false]]];
$write=static function(string $name,array $value)use($root):string{
    $json=json_encode($value,JSON_THROW_ON_ERROR);
    $path=$root.'/private/'.$name;
    check(file_put_contents($path,$json)===strlen($json)&&chmod($path,0600),'Fixture source write');
    return $json;
};
try{
    $pj=$write('ftd-projects.json',$projects);$pe=$write('ftd-people.json',$people);
    $write('ftd-hours-scope.json',$scope);
    $projectStore=new OfficeFtdProjectTransfer($db);
    $personStore=new OfficeFtdPersonLinkStore($db);
    $visible=[51,52];
    $prepare=static fn(string $actor='7',array $ids=[51,52])=>OfficeFtdWeekSource::prepareRefresh($db,$actor,$ids,$year,$week,$now);
    reject(fn()=>$prepare());
    $projectStore->transfer(7,$pj,'ftd-fixture',hash('sha256',$pj),11,101,'link',51,'Fixture verified');
    $projectStore->transfer(7,$pj,'ftd-fixture',hash('sha256',$pj),12,102,'link',52,'Fixture verified');
    reject(fn()=>$prepare());
    check(OfficeFtdWeekSource::personInventory()['json']===$pe,'Private person inventory mismatch');
    check($personStore->reviewTargets(7,51)[0]['id']===61,'Existing active target missing');
    reject(fn()=>$personStore->reviewTargets(8,51));
    reject(fn()=>$personStore->reviewTargets(9,51));
    $personToken=OfficeFtdPersonLinkStore::linkToken(str_repeat('s',32),'session-a',51,hash('sha256',$pe),21,201);
    check($personToken!==OfficeFtdPersonLinkStore::linkToken(str_repeat('s',32),'session-a',52,hash('sha256',$pe),21,201)
        &&$personToken!==OfficeFtdPersonLinkStore::linkToken(str_repeat('s',32),'session-a',51,hash('sha256',$pe),21,202),
        'Person confirmation not bound');
    $personStore->link(7,51,$pe,'ftd-fixture',hash('sha256',$pe),21,201,61,'Fixture verified',$now,600);
    $fingerprint=$prepare();
    check(strlen($fingerprint)===64&&$prepare()===$fingerprint,'Stable scope fingerprint');
    reject(fn()=>$prepare('8'));reject(fn()=>$prepare('9'));reject(fn()=>$prepare('7',[51]));
    reject(fn()=>OfficeFtdWeekSource::refresh($db,'7',$visible,$year,$week,str_repeat('0',64)));
    check((int)$db->query('SELECT COUNT(*) FROM office_ftd_hours_streams')->fetchColumn()===0,'GET or rejected POST wrote source');
    $q=$db->prepare('INSERT INTO office_onsite_event_inbox VALUES(?,61,51,1,?,?)');
    $q->execute(['fixture-in','in',$day->setTime(7,0)->setTimezone($utc)->format('Y-m-d H:i:s')]);
    $q->execute(['fixture-out','out',$day->setTime(12,45)->setTimezone($utc)->format('Y-m-d H:i:s')]);
    $repo=new OfficeInzetHoursOverview($db);$evidence=[51=>$repo->forProject('7',51),52=>$repo->forProject('7',52)];
    $read=static fn(string $actor='7',array $ids=[51,52])=>OfficeFtdWeekSource::read($db,$actor,$ids,$year,$week,$evidence,$now);
    check($read()['rows'][0]['state']==='source_missing','Missing snapshot represented as zero');
    $row=['source_id'=>31,'source_generation'=>301,'person_id'=>21,'person_generation'=>201,
        'project_id'=>11,'project_generation'=>101,'person_archived'=>false,'project_archived'=>false,
        'work_date'=>$date,'written_hours_decimal'=>'8.0','ftd_status'=>'submitted','ftd_invoiced'=>false];
    $row['content_sha256']=Ftd::digest($row);
    $body=['schema'=>'ftd-written-hours/v1','source_instance'=>'ftd-fixture','scope_sha256'=>Ftd::digest($scope),'scope'=>$scope,
        'year'=>$year,'week'=>$week,'start_date'=>$date,'end_date'=>$day->modify('+6 days')->format('Y-m-d'),
        'ftd_week_status'=>'open','complete'=>true,'row_count'=>1,'records'=>[$row]];
    $body['snapshot_sha256']=Ftd::digest($body);$body['snapshot_started_at']=$stamp;
    $maps=[['source_instance'=>'ftd-fixture','id'=>11,'generation'=>101,'office_project_id'=>51],
        ['source_instance'=>'ftd-fixture','id'=>12,'generation'=>102,'office_project_id'=>52]];
    $personMap=[['source_instance'=>'ftd-fixture','id'=>21,'generation'=>201,'office_person_id'=>61]];
    $store=new OfficeFtdHoursSnapshotStore($db);
    $raw=json_encode($body,JSON_THROW_ON_ERROR);
    check($store->receive($raw,$scope,$year,$week,$maps,$personMap,$now,600)['revision']===1,'Source receipt failed');
    check($store->receive($raw,$scope,$year,$week,$maps,$personMap,$now,600)['replay'],'Replay duplicated');
    $result=$read();$line=$result['rows'][0];
    check($line['onsite_net_seconds']===18000&&$line['difference_seconds']===10800
        &&$line['state']==='outside_margin'&&!$line['office_approval_allowed'],'Real source composition failed');
    check($read('9')===null,'Nonadministrator received data');
    reject(fn()=>$read('8'));reject(fn()=>$read('7',[51]));
    $weekData=OfficeInzetWeekSnapshot::read($db,'7',[['id'=>51],['id'=>52]],$year,$week,[]);
    check($weekData['ftd_comparison']['rows'][0]['difference_seconds']===10800,'Shared week snapshot failed');
    $html=OfficeInzetPlanningWorkbench::renderWeek([], [51,52],$year,$week,[51=>'Fixture A',52=>'Fixture B'],
        [],null,false,$weekData['approved'],$weekData['registered'],$weekData['names'],$weekData);
    check(str_contains($html,'+3:00:00')&&str_contains($html,'ROOD · Buiten ingestelde marge'),'Existing week view did not display source');
    $db->exec("UPDATE office_project_memberships SET permission='read' WHERE project_id=51 AND operator_id=7");
    reject(fn()=>$read());reject(fn()=>$prepare());
    $db->exec("UPDATE office_project_memberships SET permission='manage' WHERE project_id=51 AND operator_id=7");
    $db->exec('DELETE FROM office_inzet_project_team WHERE project_id=51 AND person_id=61');
    reject(fn()=>$read()); // Still mapped to B; not allowed to display A.
    $db->exec('INSERT INTO office_inzet_project_team VALUES(51,61)');
    $archived=$people;$archived['people'][0]['archived']=true;$write('ftd-people.json',$archived);
    reject(fn()=>$read());reject(fn()=>$prepare());$write('ftd-people.json',$people);
    $expired=$people;$expired['exported_at']=(new DateTimeImmutable('@'.($now-601)))->setTimezone($utc)->format('Y-m-d\TH:i:s.uP');
    $write('ftd-people.json',$expired);reject(fn()=>$read());$write('ftd-people.json',$people);
    chmod($root.'/private/ftd-people.json',0660);reject(fn()=>$prepare());chmod($root.'/private/ftd-people.json',0600);
    putenv('OFFICE_TEST_FTD_WEEK_REFRESH_ENABLED=disabled');reject(fn()=>$prepare());
    check($read()['rows'][0]['difference_seconds']===10800,'Read depends on write permission');
    putenv('OFFICE_BASE_PATH=/office');check($read()===null,'Production read enabled');
    check((int)$db->query('SELECT COUNT(*) FROM office_ftd_hours_snapshots')->fetchColumn()===1,'Read or rejection mutated source');
    echo "FTD_WEEK_SOURCE_MARIADB_PASS\n";
}finally{
    foreach(['ftd-hours-scope.json','ftd-projects.json','ftd-people.json'] as $name){
        $path=$root.'/private/'.$name;if(is_file($path))unlink($path);
    }
    rmdir($root.'/private');rmdir($root.'/web');rmdir($root);
}
