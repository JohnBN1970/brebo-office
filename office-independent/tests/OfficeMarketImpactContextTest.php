<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeMarketImpactContext.php';
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceSchema.php';
use Brebo\Office\Documents\OfficeMarketImpactContext as Context;
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach([
 'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
 'CREATE TABLE office_projects(id INTEGER PRIMARY KEY,code TEXT,title TEXT,status TEXT)',
 'CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
 'CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER)',
 'CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER)',
 'CREATE TABLE office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER)',
 'CREATE TABLE office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,housing_type_id INTEGER,description TEXT,revision INTEGER,quantity TEXT)',
 'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
 'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
 'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER)',
 'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY,draft_id INTEGER)',
 'CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT)',
 'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT)',
 'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,source_details TEXT)',
] as $sql)$db->exec($sql);
foreach(OfficeMaintenanceSchema::statements('sqlite') as $sql)$db->exec($sql);
foreach(['OFFICE_TEST_CRM_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
putenv('OFFICE_CRM_AUTH_MODE=session_only');
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,1),(3,0,1);
 INSERT INTO office_projects VALUES(10,'PRIVATE-CODE','Private customer title','active'),(20,'OTHER','Other project','active');
 INSERT INTO office_project_memberships VALUES(10,1,'manage'),(10,2,'read'),(10,3,'manage');
 INSERT INTO office_project_buildings VALUES(10,100),(20,200);
 INSERT INTO office_buildings VALUES(100,'Private building','Private street','1000AA','City',1),(200,'Other','Other','2000AA','City',1);
 INSERT INTO office_building_elements VALUES(101,100,NULL,'Gevel',1,'10'),(201,200,NULL,'Other building',1,'20');
 INSERT INTO office_crm_opportunities VALUES(1,1,'proposal','open');
 INSERT INTO office_calc_crm_drafts VALUES(1,1,1,NULL,1,1);
 INSERT INTO calculations VALUES(1,NULL,1,'draft');
 INSERT INTO calculation_versions VALUES(1,1,1,'draft','25.00');
 INSERT INTO calculation_lines VALUES(1,1,1,'item','M:line','Kozijn','st','2','0','12.50','0','0','0',NULL)");
$d=['elements'=>[['id'=>'e1','name'=>'Kozijn','replacement_cost_cents'=>50000]],'measures'=>[['id'=>'m1','description'=>'Isoleren','unit_cost_cents'=>12000]],'dmjop_assets'=>['alternative'=>['m1'=>['acquisition_cents'=>100000]]]];
$q=$db->prepare('INSERT INTO office_maintenance_dossiers(building_id,revision,payload,created_by_operator_id,updated_by_operator_id) VALUES(100,1,?,1,1)');$q->execute([json_encode($d,JSON_THROW_ON_ERROR)]);
$c=new Context($db);$n=0;
$check=static function(bool $value,string $message)use(&$n):void{++$n;if(!$value)throw new RuntimeException($message);};
$deny=static function(callable $fn)use($check):void{try{$fn();}catch(DomainException){$check(true,'Denied');return;}throw new RuntimeException('Unexpected access');};
$project=$c->load('1','project',10);
$check(count($project['candidates'])===2&&$project['candidates'][1]['label']==='Gevel','Project membership and building boundary');
$check(!str_contains(json_encode($project['candidates']), 'Private')&&!str_contains(json_encode($project['candidates']),'record_id'),'Provider projection excludes local identity');
$deny(fn()=>$c->load('2','project',10));$deny(fn()=>$c->load('3','project',10));$deny(fn()=>$c->load('1','project',20));
$db->exec("UPDATE office_building_elements SET quantity='12',revision=2 WHERE id=101");
$check($c->load('1','project',10)['local']['context_sha256']!==$project['local']['context_sha256'],'Project revision changes token');
$maintenance=$c->load('1','maintenance',100);
$check(array_column($maintenance['candidates'],'kind')===['element','measure','dmjop_asset'],'MJOP and DMJOP candidates');
$check($maintenance['local']['mapping']['r3']['baseline_cents']===100000,'Existing investment evidence remains local');
$deny(fn()=>$c->load('2','maintenance',100));$deny(fn()=>$c->load('1','maintenance',200));
$db->exec('UPDATE office_maintenance_dossiers SET revision=2 WHERE building_id=100');
$check($c->load('1','maintenance',100)['local']['context_sha256']!==$maintenance['local']['context_sha256'],'Maintenance revision changes token');
$calc=$c->load('1','calculation',1);
$check($calc['local']['mapping']['r1']['baseline_cents']===2500&&$calc['candidates'][0]===['ref'=>'r1','kind'=>'line','label'=>'Kozijn'],'Canonical Calc cost and minimized projection');
$check($calc['local']['mapping']['r1']['component_cents']===['labor'=>0,'material'=>2500,'equipment'=>0,'subcontract'=>0,'other'=>0],'Canonical component cents');
$check(Context::componentCents(['labor'=>'0.005','material'=>'0.005','equipment'=>'0','subcontract'=>'0','other'=>'0'])===['labor'=>1,'material'=>0,'equipment'=>0,'subcontract'=>0,'other'=>0],'Largest remainder reconciles exact rounded total');
$deny(fn()=>$c->load('2','calculation',1));$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(1,2)');
$check($c->load('2','calculation',1)['local']['context_sha256']===$calc['local']['context_sha256'],'Explicit collaborator access');
$db->exec("UPDATE calculation_lines SET material_unit_cost='13.00' WHERE id=1");
$check($c->load('1','calculation',1)['local']['context_sha256']!==$calc['local']['context_sha256'],'Exact Calc revision change');
$db->exec("UPDATE calculation_versions SET status='locked' WHERE id=1");
$deny(fn()=>$c->load('1','calculation',1));
echo "MARKET_IMPACT_CONTEXT_PASS=$n\n";
