<?php
declare(strict_types=1);

use Brebo\Office\Buildings\OfficeBuildingModel;
use Brebo\Office\Buildings\OfficeBuildingModelView;

require_once __DIR__.'/../src/Buildings/OfficeBuildingModel.php';
require_once __DIR__.'/../src/Buildings/OfficeBuildingModelView.php';
require_once dirname(__DIR__,2).'/scripts/deployment/office_test_building_model_migration.php';

$dsn=getenv('OFFICE_BUILDING_MODEL_CI_DSN');
if (PHP_SAPI!=='cli'||$dsn!=='mysql:host=127.0.0.1;port=3306;dbname=office_building_model_ci;charset=utf8mb4') {
    throw new RuntimeException('DISPOSABLE_BUILDING_MODEL_DB_REQUIRED');
}
$db=new PDO($dsn,(string)getenv('OFFICE_BUILDING_MODEL_CI_USER'),(string)getenv('OFFICE_BUILDING_MODEL_CI_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,
]);
function check(bool $value,string $label): void {
    if (!$value) throw new RuntimeException('BUILDING_MODEL_CHECK_FAILED='.$label);
}
function reject(callable $fn,string $label): void {
    try {$fn();} catch (DomainException $ex) {return;}
    throw new RuntimeException('BUILDING_MODEL_UNEXPECTEDLY_ACCEPTED='.$label);
}
check($db->query('SELECT DATABASE()')->fetchColumn()==='office_building_model_ci','database_boundary');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0,'database_empty');
foreach ([
    'CREATE TABLE office_buildings (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_project_buildings (project_id BIGINT UNSIGNED,building_id BIGINT UNSIGNED,PRIMARY KEY(project_id,building_id)) ENGINE=InnoDB',
    'CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,permission VARCHAR(20),PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB',
    'CREATE TABLE office_housing_types (id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB',
    'CREATE TABLE office_building_elements (id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED NOT NULL,housing_type_id BIGINT UNSIGNED NULL,revision BIGINT UNSIGNED NOT NULL,classification_code VARCHAR(20),element_code VARCHAR(20),description VARCHAR(100),quantity DECIMAL(18,4),unit VARCHAR(10)) ENGINE=InnoDB',
    'CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB',
    'INSERT INTO office_buildings VALUES (10,1),(20,1),(30,0)',
    'INSERT INTO office_operator_accounts VALUES (1,1),(2,1),(3,1),(4,0)',
    'INSERT INTO office_project_buildings VALUES (100,10),(200,20),(100,30)',
    "INSERT INTO office_project_memberships VALUES (100,1,'manage'),(100,2,'read'),(100,4,'manage'),(200,3,'manage')",
    "INSERT INTO office_building_elements VALUES (7,10,NULL,1,'31','K01','Kozijn & deur',16.0000,'st'),(8,20,NULL,1,'31','K02','Ander gebouw',4.0000,'st')",
] as $statement) $db->exec($statement);

$service=new OfficeBuildingModel($db);
check(!OfficeBuildingModel::schemaReady($db),'not_registered_initially');
$empty=['unit'=>'mm','envelope'=>['width'=>10000,'depth'=>5000,'height'=>3000],'positions'=>[]];
reject(fn()=>$service->save(1,10,0,json_encode($empty,JSON_THROW_ON_ERROR)),'no_schema_save');
officeTestMigrateBuildingModel($db,dirname(__DIR__));
officeTestMigrateBuildingModel($db,dirname(__DIR__)); // identical registered schema is idempotent
check(OfficeBuildingModel::schemaReady($db),'registered_schema');
check($service->canAccess(1,10,true)&&$service->canAccess(2,10)&&!$service->canAccess(2,10,true),'manager_reader');
check(!$service->canAccess(3,10)&&!$service->canAccess(4,10)&&!$service->canAccess(1,30),'scope_inactive');
check($service->latest(10)['revision']===0,'blank_revision');
$positions=[
    ['position'=>'K01-01','element_id'=>7,'element_revision'=>1,'x'=>0,'y'=>0,'z'=>500,'width'=>1200,'depth'=>80,'height'=>1300,'measure'=>null,'placement_source'=>'manual','source_label'=>'FICTIEVE TEKENING'],
    ['position'=>'K01-02','element_id'=>7,'element_revision'=>1,'x'=>2000,'y'=>0,'z'=>500,'width'=>1200,'depth'=>80,'height'=>1300,'measure'=>null,'placement_source'=>'image_proposal','source_label'=>'FICTIEVE TEKENING'],
];
$model=array_replace($empty,['positions'=>$positions]);
$json=static fn(array $value):string=>json_encode($value,JSON_THROW_ON_ERROR);
reject(fn()=>$service->save(2,10,0,$json($model)),'reader_save');
reject(fn()=>$service->save(3,10,0,$json($model)),'foreign_actor');
reject(fn()=>$service->save(1,20,0,$json($model)),'foreign_building');
reject(fn()=>$service->save(4,10,0,$json($model)),'inactive_actor');
$wrong=$model;$wrong['positions'][0]['element_id']=8;
reject(fn()=>$service->save(1,10,0,$json($wrong)),'foreign_element');
$missingImageSource=$model;$missingImageSource['positions'][1]['source_label']='';
reject(fn()=>$service->save(1,10,0,$json($missingImageSource)),'missing_image_source');
check($service->save(1,10,0,$json($model))===1,'first_save');
check($service->latest(10)===['revision'=>1,'model'=>$model],'save_read_roundtrip');
reject(fn()=>$service->save(1,10,0,$json($model)),'stale_model_revision');
$updated=$model;$updated['positions'][1]['x']=2500;
$updated['positions'][]=array_replace($positions[1],['position'=>'K01-RECHTS','x'=>9850,'y'=>500,'width'=>150,'depth'=>1200,'source_label'=>'FICTIEVE RECHTERGEVEL','source_face'=>'right']);
$invalidFace=$updated;$invalidFace['positions'][2]['source_face']='top';
reject(fn()=>$service->save(1,10,1,$json($invalidFace)),'invalid_source_face');
check($service->save(1,10,1,$json($updated))===2,'second_revision');
check($service->latest(10)===['revision'=>2,'model'=>$updated],'latest_revision');
check((int)$db->query('SELECT COUNT(*) FROM office_building_model_revisions WHERE building_id=10')->fetchColumn()===2,'history_count');
$original=$db->query('SELECT model_json FROM office_building_model_revisions WHERE building_id=10 AND revision=1')->fetchColumn();
check(json_decode((string)$original,true,16,JSON_THROW_ON_ERROR)===$model,'immutable_history');
check($db->query('SELECT quantity FROM office_building_elements WHERE id=7')->fetchColumn()==='16.0000','unchanged_quantity');
$db->exec('UPDATE office_building_elements SET revision=2 WHERE id=7');
reject(fn()=>$service->save(1,10,2,$json($updated)),'outdated_element');
foreach ($updated['positions'] as &$position) $position['element_revision']=2;
unset($position);
check($service->save(1,10,2,$json($updated))===3,'rebind_source_revision');
$front=['face'=>'front','source_label'=>'front.png','image_width_px'=>320,'image_height_px'=>240,'reference_axis'=>'horizontal','reference_mm'=>2000,'reference'=>[20,15,80,15],'bounds'=>[10,30,310,120]];
$side=['face'=>'right','source_label'=>'right.png','image_width_px'=>320,'image_height_px'=>240,'reference_axis'=>'vertical','reference_mm'=>2000,'reference'=>[10,40,10,120],'bounds'=>[20,40,220,160]];
$updated['envelope_source']=['method'=>'orthogonal_image_reference','width_view'=>$front,'depth_view'=>$side];
$badSource=$updated;$badSource['envelope']['width']=10001;
reject(fn()=>$service->save(1,10,3,$json($badSource)),'envelope_source_mismatch');
check($service->save(1,10,3,$json($updated))===4,'envelope_evidence_revision');
check($service->latest(10)===['revision'=>4,'model'=>$updated],'envelope_evidence_roundtrip');
check($db->query('SELECT quantity FROM office_building_elements WHERE id=7')->fetchColumn()==='16.0000','unchanged_quantity_after_envelope');


$paneA=['code'=>'GL-A','parent'=>'K01-01','face'=>'front','u'=>80,'v'=>100,'width'=>450,'height'=>1000];
$paneB=['code'=>'GL-B','parent'=>'K01-01','face'=>'front','u'=>600,'v'=>100,'width'=>450,'height'=>1000];
$updated['glass_panes']=[$paneA,$paneB];
$invalidPane=$updated;$invalidPane['glass_panes'][1]['u']=300;
reject(fn()=>$service->save(1,10,4,$json($invalidPane)),'overlapping_glass_panes');
check($service->save(1,10,4,$json($updated))===5,'glass_panes_revision');
check($service->latest(10)===['revision'=>5,'model'=>$updated],'glass_panes_roundtrip');
check($db->query('SELECT quantity FROM office_building_elements WHERE id=7')->fetchColumn()==='16.0000','unchanged_quantity_after_panes');
$db->exec("UPDATE office_project_memberships SET permission='read' WHERE project_id=100 AND operator_id=1");
reject(fn()=>$service->save(1,10,5,$json($updated)),'revoked_manage');
check($service->latest(10)['revision']===5&&$service->latest(20)['revision']===0,'no_failed_write');
$render=OfficeBuildingModelView::render(10,$service->latest(10),$service->elements(10),false,true,'');
check(str_contains($render,'data-manage="0"')&&!str_contains($render,'data-model-save')&&!str_contains($render,'data-detect-openings')&&!str_contains($render,'data-envelope-capture')&&str_contains($render,'data-envelope-source-summary')&&str_contains($render,'data-pane-list')&&!str_contains($render,'data-pane-apply'),'reader_view');
$render=OfficeBuildingModelView::render(10,$service->latest(10),$service->elements(10),true,true,str_repeat('a',64));
check(str_contains($render,'data-model-save')&&str_contains($render,'data-detect-openings')&&str_contains($render,'data-reference-face')&&str_contains($render,'value="right"')&&str_contains($render,'Kozijn &amp; deur')&&str_contains($render,'data-envelope-capture')&&str_contains($render,'data-envelope-proposal-apply')&&str_contains($render,'data-view="front"')&&str_contains($render,'data-view="back"')&&str_contains($render,'data-view="left"')&&str_contains($render,'data-view="right"')&&str_contains($render,'data-view="top"')&&str_contains($render,'data-view-status')&&str_contains($render,'data-pane-apply')&&str_contains($render,'data-pane-context-json'),'manager_view_html');
echo "BUILDING_MODEL_MARIADB=PASS\n";
