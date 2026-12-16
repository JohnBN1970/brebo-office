<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Inzet/OfficeFtdPersonLinkStore.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_ftd_person_link_migration.php';
use Brebo\Office\Inzet\OfficeFtdPersonLinkStore as Store;

function checkLink(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function rejectLink(callable $fn):void {try{$fn();}catch(DomainException|InvalidArgumentException $e){return;}throw new RuntimeException('Unsafe FTD person link accepted');}
$db=new PDO((string)getenv('OFFICE_FTD_PERSON_CI_DSN'),(string)getenv('OFFICE_FTD_PERSON_CI_USER'),
    (string)getenv('OFFICE_FTD_PERSON_CI_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
checkLink($db->query('SELECT DATABASE()')->fetchColumn()==='office_ftd_person_ci','Non-fixture database');
foreach([
 'CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE office_test_site_administrators(operator_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB',
 'CREATE TABLE office_projects(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB',
 'CREATE TABLE office_project_memberships(project_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,permission VARCHAR(10),PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB',
 'CREATE TABLE office_inzet_people(id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(200) NOT NULL,active TINYINT NOT NULL) ENGINE=InnoDB',
 'CREATE TABLE office_inzet_project_team(project_id BIGINT UNSIGNED,person_id BIGINT UNSIGNED,PRIMARY KEY(project_id,person_id)) ENGINE=InnoDB',
 'INSERT INTO office_operator_accounts VALUES(7,1),(8,1),(9,1)',
 'INSERT INTO office_test_site_administrators VALUES(7),(8)',
 'INSERT INTO office_projects VALUES(1),(2)',
 "INSERT INTO office_project_memberships VALUES(1,7,'manage'),(2,8,'manage'),(1,9,'manage'),(1,8,'read')",
 "INSERT INTO office_inzet_people VALUES(51,'Medewerker A',1),(52,'Medewerker A',1),(53,'Historisch',0),(54,'Verborgen',1),(55,'Zonder team',1)",
 'INSERT INTO office_inzet_project_team VALUES(1,51),(1,52),(1,53),(2,54)'
] as $sql)$db->exec($sql);
officeTestMigrateFtdPersonLinks($db,dirname(__DIR__));
officeTestMigrateFtdPersonLinks($db,dirname(__DIR__));
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_VERIFIED=enabled');putenv('OFFICE_FTD_PERSON_CI=enabled');
$now=strtotime('2026-12-12T12:01:00+00:00');
$rows=[
 ['id'=>1,'generation'=>101,'name'=>'Medewerker A','archived'=>false],
 ['id'=>2,'generation'=>102,'name'=>'Medewerker A','archived'=>false],
 ['id'=>3,'generation'=>103,'name'=>'Historisch','archived'=>true],
 ['id'=>4,'generation'=>104,'name'=>'Onbekend','archived'=>false],
];
$export=static fn(array $people,string $instance='ftd-test')=>json_encode(['schema'=>'ftd-person-export/v1','source_instance'=>$instance,
 'exported_at'=>'2026-12-12T12:00:00.123456+00:00','person_count'=>count($people),'people'=>$people],JSON_THROW_ON_ERROR);
$json=$export($rows);$store=new Store($db);
$link=static fn(int $actor,int $project,int $id,int $gen,int $target,?string $raw=null,?string $sha=null,?int $at=null,string $instance='ftd-test')
 => $store->link($actor,$project,$raw??$json,$instance,$sha??hash('sha256',$raw??$json),$id,$gen,$target,'Herkomst gecontroleerd',$at??$now,120);
$p=$store->preview(7,1,$json,'ftd-test',$now,120);
checkLink(count($p['people'][0]['candidates'])===2,'Name candidates wrong');
rejectLink(fn()=>$link(9,1,1,101,51));rejectLink(fn()=>$link(8,1,1,101,51));
rejectLink(fn()=>$link(7,1,1,101,54));rejectLink(fn()=>$link(7,1,1,101,55));rejectLink(fn()=>$link(7,1,1,101,53));
rejectLink(fn()=>$link(7,1,3,103,51));rejectLink(fn()=>$link(7,1,1,101,51,null,str_repeat('0',64)));
rejectLink(fn()=>$link(7,1,1,101,51,null,null,$now+1000));
checkLink($link(7,1,1,101,51)===51&&$link(7,1,1,101,51)===51,'Idempotent explicit link failed');
rejectLink(fn()=>$link(7,1,1,101,52));rejectLink(fn()=>$link(7,1,2,102,51));
rejectLink(fn()=>$link(7,1,1,101,51,$export($rows,'other'),null,null,'other'));
$reused=$export([array_replace($rows[0],['generation'=>105])]);
rejectLink(fn()=>$link(7,1,1,105,52,$reused));
checkLink($link(7,1,2,102,52)===52,'Second distinct identity not linked');
$hidden=$store->preview(8,2,$json,'ftd-test',$now,120);
checkLink($hidden['people'][0]['state']==='mapping_target_unavailable'&&$hidden['people'][0]['office_person']===null,'Hidden employee disclosed');
checkLink(count($store->activeMappingsForProject(7,1,'ftd-test'))===2,'Active mapping projection failed');
$db->exec('UPDATE office_inzet_people SET active=0 WHERE id=51');
checkLink(count($store->activeMappingsForProject(7,1,'ftd-test'))===1,'Inactive person scope');
rejectLink(fn()=>$link(7,1,1,101,51));
$db->exec('DELETE FROM office_inzet_project_team WHERE project_id=1 AND person_id=52');
checkLink($store->activeMappingsForProject(7,1,'ftd-test')===[],'Removed team member scope');
checkLink((int)$db->query('SELECT COUNT(*) FROM office_ftd_person_links')->fetchColumn()===2,'Mapping duplicated');
checkLink((int)$db->query('SELECT COUNT(*) FROM office_inzet_people')->fetchColumn()===5,'New person created');
checkLink((int)$db->query('SELECT COUNT(*) FROM office_project_memberships')->fetchColumn()===4,'Access granted');
putenv('OFFICE_BASE_PATH=/office');rejectLink(fn()=>$store->preview(7,1,$json,'ftd-test',$now,120));
putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_FTD_PERSON_LINK_SCHEMA_VERIFIED=disabled');
rejectLink(fn()=>$store->preview(7,1,$json,'ftd-test',$now,120));
echo "FTD_PERSON_LINK_STORE_MARIADB_PASS\n";
