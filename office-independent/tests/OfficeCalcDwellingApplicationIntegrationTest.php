<?php
declare(strict_types=1);
foreach(['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration','OfficeCalcDraftPriceSourceSchema','OfficeCalcDwellingSource'] as $name)
    require_once __DIR__.'/../src/Calculation/'.$name.'.php';
use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftPriceSourceSchema,OfficeCalcDwellingSource};
$dsn=getenv('OFFICE_CALC_DWELLING_TEST_DSN')?:'sqlite::memory:';
if($dsn!=='sqlite::memory:'&&!preg_match('/^mysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=calc_dwelling_ci(?:;charset=utf8mb4)?$/D',$dsn))
    throw new RuntimeException('An explicit isolated loopback dwelling fixture is required');
$db=new PDO($dsn,getenv('OFFICE_CALC_DWELLING_TEST_USER')?:null,getenv('OFFICE_CALC_DWELLING_TEST_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$mysql=$db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
if($mysql&&((string)$db->query('SELECT DATABASE()')->fetchColumn()!=='calc_dwelling_ci'
    ||(int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0))
    throw new RuntimeException('Empty calc_dwelling_ci database required');
foreach([
    'office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'office_calc_calculations(id INTEGER PRIMARY KEY,project_id INTEGER)',
    'office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT,title TEXT,status TEXT)',
    'calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost NUMERIC DEFAULT 0)',
    'calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity NUMERIC,labour_unit_cost NUMERIC DEFAULT 0,material_unit_cost NUMERIC DEFAULT 0,equipment_unit_cost NUMERIC DEFAULT 0,subcontracting_unit_cost NUMERIC DEFAULT 0,other_unit_cost NUMERIC DEFAULT 0)',
    'office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER)',
    'office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,active INTEGER)',
    'office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,revision INTEGER,quantity TEXT,unit TEXT,description TEXT,classification_code TEXT,housing_type_id INTEGER)',
    'office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER,code TEXT,name TEXT)',
    'office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER)',
    'office_building_register_grants(building_id INTEGER,operator_id INTEGER)',
    'office_building_dwellings(id INTEGER PRIMARY KEY,building_id INTEGER,housing_type_id INTEGER,dwelling_code TEXT,house_number TEXT,floor_label TEXT,active INTEGER)',
    'office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER)',
] as $schema)$db->exec('CREATE TABLE '.($mysql?str_replace('direct_cost DECIMAL(18,4)','direct_cost DECIMAL(22,8)',
    str_replace(['AUTOINCREMENT','NUMERIC'],['AUTO_INCREMENT','DECIMAL(18,4)'],$schema)):$schema));
foreach(OfficeCalcDraftPriceSourceSchema::columns() as $name=>$definition)
    $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name==='price_source_type'?" VARCHAR(24) NOT NULL DEFAULT 'manual'":' TEXT NULL'));
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Calculator',1,1),(8,'Zonder gebouwgrant',1,1),(9,'Inactief',0,1);
    INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open'),(22,1,'proposal','open');
    INSERT INTO office_calc_calculations VALUES(101,NULL),(102,NULL);
    INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101),(2,22,1,NULL,8,102);
    INSERT INTO calculations VALUES(51,NULL,101,'C-TEST','Fictief woningrecept','draft');
    INSERT INTO calculation_versions VALUES(61,51,1,'draft',0);
    INSERT INTO office_buildings VALUES(4,'Blok A',1),(5,'Ander blok',1);
    INSERT INTO office_housing_types VALUES(401,4,'A','Woningtype A'),(402,4,'B','Woningtype B'),(501,5,'A','Ander woningtype');
    INSERT INTO office_crm_deal_buildings VALUES(11,4),(22,5);
    INSERT INTO office_building_register_grants VALUES(4,7),(5,8);
    INSERT INTO office_building_elements VALUES(19,4,2,'16.0000','st','Kozijnen','31',401),(20,4,1,'12','st','Ongetypeerd','31',NULL),(21,5,1,'99','st','Ander gebouw','31',501);
    INSERT INTO office_building_dwellings VALUES
      (7001,4,401,'A01','1','0',1),(7002,4,401,'A02','2','0',1),(7003,4,401,'A03','3','0',1),
      (7004,4,402,'B01','4','1',1),(7005,5,501,'X01','1','0',1),(7006,4,401,'A06','6','2',0),(7007,4,NULL,'N01','7','2',1)");
foreach(['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_MATERIALS_ENABLED',
    'OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
foreach(['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED',
    'OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=');
$repo=new OfficeCalcCrmDraftLineRepository($db);$audit=new OfficeCalcDraftCollaboration($db);$source=new OfficeCalcDwellingSource($db);
$rights=static fn(PDO $db,int $actor,int $deal):bool=>in_array($actor,[7,8],true)&&$deal===11;
$token=static fn():string=>$audit->token($audit->state(1));
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$deny=static function(callable $fn):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException('Expected refused dwelling mutation');};
$choices=$source->choicesForElement(1,7,19,$rights);
$assert(array_column($choices['dwellings'],'id')===[7001,7002,7003],'Choices must be active same-building same-type native dwellings only');
$assert(!str_contains(json_encode($choices),'house_number'),'Dwelling choice payload must not copy addresses');
foreach([[1,8,19],[1,9,19],[1,7,20],[1,7,21],[2,7,21]] as [$draft,$actor,$element])$deny(fn()=>$source->choicesForElement($draft,$actor,$element,$rights));
$input=['recipe_instance_id'=>'type-a','recipe_name'=>'Woningtype A plaatsen','recipe_quantity'=>'','dwelling_application'=>[
    'mode'=>'selection','source_hash'=>$choices['source_hash'],'quantity_per_dwelling'=>'2','objects'=>[
        7001=>['selected'=>'1','quantity'=>''],7002=>['selected'=>'1','quantity'=>'3','line_quantities'=>['labor'=>'0'],'reason'=>'Plaatsen elders'],7003=>['selected'=>'1','quantity'=>'0'],
    ]],'lines'=>[
        ['key'=>'frames','description'=>'Materiaal','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'1','unit_cost'=>'80','package_size'=>'10','loss_pct'=>'10'],
        ['key'=>'labor','description'=>'Montage','cost_type'=>'labor','unit'=>'uur','basis'=>'item','factor'=>'1.5','unit_cost'=>'45'],
    ]];
$initial=$token();
foreach([7004,7005,7006,7007,9999] as $wrong){$bad=$input;$bad['dwelling_application']['objects'][$wrong]=['selected'=>'1'];$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial));}
$bad=$input;$bad['dwelling_application']['source_hash']=str_repeat('0',64);$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial));
$bad=$input;$bad['dwelling_application']['form_contract']='1';$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial));
$bad=$input;$bad['dwelling_application']['form_contract']='1';$bad['dwelling_application']['form_complete']='0';$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial));
$deny(fn()=>$repo->saveBuildingRecipe(1,8,19,2,$input,$rights,$initial));
$assert($token()===$initial&&(int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn()===0,'Rejected source/grant must preserve calc, audit and native identity');
$callback=false;
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$initial,null,function(PDO $connection,string $instance,int $version)use(&$callback,$assert):void{
    $assert($connection->inTransaction()&&$instance==='type-a'&&$version===61,'Existing trusted apply hook must remain inside the canonical transaction');$callback=true;
});
$group=$repo->recipeGroups(1,7,$rights)[0];
$assert($callback&&$group['quantity']==='5.0000'&&$group['labor_hours']==='3.0000'&&$group['direct_cost']==='935.00000000','Saved concrete application must use canonical monetary rows once');
$snapshot=$group['input']['dwelling_application'];
$assert($snapshot['objects'][7001]['quantity']===null&&$snapshot['objects'][7003]['quantity']==='0.0000'
    &&$snapshot['objects'][7002]['line_quantities']['labor']==='0.0000','Persisted snapshot must distinguish inherit from explicit zero');
$assert($snapshot['objects'][7001]['dwelling_revision']===$choices['dwellings'][0]['revision']&&$snapshot['source_hash']===$choices['source_hash'],'Persisted source identity/revisions must be server verified');
$assert((int)$db->query('SELECT calculation_id FROM calculation_versions WHERE id=61')->fetchColumn()===51
    &&(int)$db->query('SELECT office_calculation_id FROM calculations WHERE id=51')->fetchColumn()===101,'Office 101, local calc 51, version 61 and dwelling IDs must remain separate');
$assert($db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn()==='16.0000','Selection must not rewrite the building total');
$event=$db->query('SELECT * FROM office_calc_crm_draft_changes ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$state=json_decode($event['after_json'],true,512,JSON_THROW_ON_ERROR);
$stored=json_decode($state['lines'][0]['source_details'],true,512,JSON_THROW_ON_ERROR)['_office_recipe_v1']['input']['dwelling_application'];
$assert($stored===$snapshot,'Canonical audit must contain the exact immutable dwelling snapshot');
$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$initial));
$deny(fn()=>$repo->save(1,7,'rcp-type-a-frames','material','Los gewijzigd',10,8000,null,$rights,$token(),'Losse wijziging','10','80','st'));
$deny(fn()=>$repo->remove(1,7,'rcp-type-a-labor',$token(),'Los verwijderen',$rights));
$deny(fn()=>$repo->saveLineProperties(1,7,'rcp-type-a-labor',['rule_type'=>'adjustable','actual_quantity'=>'0'],$rights,$token()));
$repo->saveLineProperties(1,7,'rcp-type-a-labor',['reviewed'=>true],$rights,$token());
$assert($repo->recipeGroups(1,7,$rights)[0]['input']['dwelling_application']===$snapshot,'Control status must not rewrite dwelling snapshot');
$again=$group['input'];$repo->saveBuildingRecipe(1,7,19,2,$again,$rights,$token());
$assert(count($repo->recipeGroups(1,7,$rights)[0]['canonical_lines'])===2,'Regenerating must preserve one canonical row per recipe line');
$noField=$again;unset($noField['dwelling_application']);$repo->saveBuildingRecipe(1,7,19,2,$noField,$rights,$token());
$assert($repo->recipeGroups(1,7,$rights)[0]['input']['dwelling_application']===$snapshot,'Omitted edit field must preserve application, never silently reset it');
$nullField=$again;$nullField['dwelling_application']=null;$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$nullField,$rights,$token()));
$before=$token();$db->exec($mysql
    ?"CREATE TRIGGER reject_dwelling_audit BEFORE INSERT ON office_calc_crm_draft_changes FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fictitious audit failure'"
    :"CREATE TRIGGER reject_dwelling_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'fictitious audit failure'); END");
$changed=$again;$changed['dwelling_application']['objects'][7002]['quantity']='4';
try{$repo->saveBuildingRecipe(1,7,19,2,$changed,$rights,$before);throw new RuntimeException('Audit failure not raised');}catch(PDOException){}
$db->exec('DROP TRIGGER reject_dwelling_audit');
$assert($token()===$before,'Audit failure must roll back quantities and source snapshot atomically');
$db->exec('UPDATE office_building_dwellings SET housing_type_id=402 WHERE id=7002');
$assert($source->choicesForElement(1,7,19,$rights)['source_hash']!==$choices['source_hash'],'Changed native assignment must change the source fingerprint');
$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$again,$rights,$token()));
$assert($repo->recipeGroups(1,7,$rights)[0]['direct_cost']==='935.00000000','Source changes must not rewrite the frozen calculation');
$changed['dwelling_application']['source_hash']=$source->choicesForElement(1,7,19,$rights)['source_hash'];
$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$changed,$rights,$token()));
unset($changed['dwelling_application']['objects'][7002]);
$repo->saveBuildingRecipe(1,7,19,2,$changed,$rights,$token());
$assert($repo->recipeGroups(1,7,$rights)[0]['quantity']==='2.0000','Explicitly reviewed current selection must replace the old snapshot');
$current=$repo->recipeGroups(1,7,$rights)[0]['input'];
$db->exec('DELETE FROM office_building_register_grants WHERE building_id=4 AND operator_id=7');
$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$current,$rights,$token()));
$db->exec('INSERT INTO office_building_register_grants VALUES(4,7)');
$db->exec("UPDATE calculation_versions SET status='approved' WHERE id=61");
$deny(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$current,$rights,$token()));
$db->exec("UPDATE calculation_versions SET status='draft' WHERE id=61");
$empty=$current;$empty['dwelling_application']['objects']=[];
$repo->saveBuildingRecipe(1,7,19,2,$empty,$rights,$token());
$assert($repo->recipeGroups(1,7,$rights)[0]['direct_cost']==='0.00000000'&&(int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn()===2,'Explicit zero selection must retain canonical zero lines and metadata');
$reset=$current;$reset['dwelling_application']=['mode'=>'source'];
$repo->saveBuildingRecipe(1,7,19,2,$reset,$rights,$token());
$normal=$repo->recipeGroups(1,7,$rights)[0];
$assert($normal['quantity']==='16.0000'&&!isset($normal['input']['dwelling_application']),'Explicit reset must restore the ordinary building-source recipe');
$assert($db->query('SELECT after_json FROM office_calc_crm_draft_changes WHERE id='.(int)$event['id'])->fetchColumn()===$event['after_json'],'Historical selection evidence must remain byte-identical');
echo 'OFFICE_CALC_DWELLING_APPLICATION_INTEGRATION_'.($mysql?'MARIADB':'SQLITE')."_PASS\n";
