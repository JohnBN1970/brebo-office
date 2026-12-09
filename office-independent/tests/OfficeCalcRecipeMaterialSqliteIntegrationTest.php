<?php
declare(strict_types=1);
foreach(['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration','OfficeCalcDraftMaterialSource','OfficeCalcDraftPriceSourceSchema','OfficeCalcRecipeMaterialWriter']as$class)require_once __DIR__.'/../src/Calculation/'.$class.'.php';
foreach(['MaterialCatalogReadModel','OfficeMaterialAccess']as$class)require_once __DIR__.'/../src/Materials/'.$class.'.php';
use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftMaterialSource,OfficeCalcDraftConflict,OfficeCalcDraftPriceSourceSchema};
use Brebo\Office\Materials\{MaterialCatalogReadModel,OfficeMaterialAccess};
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach([
 'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
 'CREATE TABLE office_module_permissions(operator_id TEXT,module TEXT,permission TEXT)',
 'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
 'CREATE TABLE office_calc_calculations(id INTEGER PRIMARY KEY,project_id INTEGER)',
 'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER UNIQUE)',
 'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT UNIQUE,title TEXT,status TEXT)',
 'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost NUMERIC DEFAULT 0)',
 'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity NUMERIC,labour_unit_cost NUMERIC DEFAULT 0,material_unit_cost NUMERIC DEFAULT 0,equipment_unit_cost NUMERIC DEFAULT 0,subcontracting_unit_cost NUMERIC DEFAULT 0,other_unit_cost NUMERIC DEFAULT 0)',
 'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id TEXT,granted_by TEXT,PRIMARY KEY(draft_id,operator_id))',
 'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id TEXT,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
 'CREATE TABLE brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER)',
 'CREATE TABLE brebo_article(id INTEGER PRIMARY KEY,description TEXT,base_unit TEXT,active INTEGER)',
 'CREATE TABLE brebo_supplier_article(id INTEGER PRIMARY KEY,supplier_id INTEGER,article_id INTEGER,supplier_article_no TEXT,use_unit TEXT,active INTEGER)',
 'CREATE TABLE brebo_catalog_import(id INTEGER PRIMARY KEY,status TEXT)',
 'CREATE TABLE brebo_article_price(id INTEGER PRIMARY KEY,supplier_article_id INTEGER,catalog_import_id INTEGER,currency TEXT,quantity_from NUMERIC,valid_from TEXT,valid_until TEXT,net_price TEXT)',
 'CREATE TABLE brebo_material_import_reviews(catalog_import_id INTEGER PRIMARY KEY,actor_id TEXT,reviewed_at INTEGER)'
]as$sql)$db->exec($sql);
foreach(OfficeCalcDraftPriceSourceSchema::columns()as$name=>$definition)$db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name==='price_source_type'?" TEXT NOT NULL DEFAULT 'manual'":' TEXT NULL'));
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Owner',1,1),(8,'No catalogue access',1,1); INSERT INTO office_module_permissions VALUES('7','materials','read'); INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open'); INSERT INTO office_calc_calculations VALUES(101,NULL); INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101); INSERT INTO brebo_supplier VALUES(1,'Supplier',1); INSERT INTO brebo_article VALUES(1,'Schroeven','st',1); INSERT INTO brebo_supplier_article VALUES(1,1,1,'000123','st',1); INSERT INTO brebo_catalog_import VALUES(1,'actief'); INSERT INTO brebo_article_price VALUES(1,1,1,'EUR',1,'2026-11-14',NULL,'0.4050')");
putenv('OFFICE_CALC_DRAFT_COLLABORATION_ENABLED=enabled');putenv('OFFICE_CALC_DRAFT_MATERIALS_ENABLED=enabled');
$catalog=new MaterialCatalogReadModel($db);$sourceAdapter=new OfficeCalcDraftMaterialSource($catalog,new OfficeMaterialAccess($db));$repo=new OfficeCalcCrmDraftLineRepository($db);$collab=new OfficeCalcDraftCollaboration($db);$rights=static fn(PDO $db,int $actor,int $opportunity):bool=>$actor===7&&$opportunity===11;
$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};

$writer=new \Brebo\Office\Calculation\OfficeCalcRecipeMaterialWriter($repo,$sourceAdapter);
$db->exec("INSERT INTO brebo_material_import_reviews VALUES(1,'7',1794600000)");
$token=$collab->read(1,7,$rights,$repo)['token'];
$writer->save(1,7,'recipe_band_1',$token,$rights,1,1,'2026-11-14','16.0000','st');
$row=$db->query("SELECT code,quantity,material_unit_cost,price_source_type,source_reference FROM calculation_lines WHERE code='M:recipe_band_1'")->fetch(PDO::FETCH_ASSOC);
$expect(is_array($row)&&$row['code']==='M:recipe_band_1'&&(float)$row['quantity']===16.0&&(float)$row['material_unit_cost']===0.405&&$row['price_source_type']==='article'&&$row['source_reference']==='sales:price:1','Stored supplier price snapshot');
$loaded=$repo->list(1,7,$rights);
$expect(count($loaded)===1&&(string)$loaded[0]['line_id']==='recipe_band_1','Canonical reload');
$reject=static function(callable $attempt,string $message):void{
    try{$attempt();}catch(DomainException){return;}
    throw new RuntimeException($message);
};
$reject(fn()=>$writer->save(1,7,'recipe_band_1',$token,$rights,1,1,'2026-11-14','17.0000','st'),'Stale revision accepted');
$expect((float)$db->query("SELECT quantity FROM calculation_lines WHERE code='M:recipe_band_1'")->fetchColumn()===16.0,'Stale write changed quantity');
$fresh=$collab->read(1,7,$rights,$repo)['token'];
$writer->save(1,7,'recipe_band_1',$fresh,$rights,1,1,'2026-11-14','17.0000','st');
$expect((int)$db->query("SELECT COUNT(*) FROM calculation_lines WHERE code='M:recipe_band_1'")->fetchColumn()===1,'Duplicate line on update');
$expect((float)$db->query("SELECT quantity FROM calculation_lines WHERE code='M:recipe_band_1'")->fetchColumn()===17.0,'Quantity update missing');
$reject(fn()=>$writer->save(1,8,'recipe_band_2',$collab->read(1,7,$rights,$repo)['token'],$rights,1,1,'2026-11-14','1','st'),'Unauthorized actor accepted');
$expect((int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn()===1,'Rejected write created line');
// Exercise the real material catalog read model through the recipe bridge,
// not the fake source adapter used by the standalone bridge contract test.
require_once __DIR__.'/../src/Calculation/OfficeCalcRecipeCatalogPriceBridge.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcWindowMaterialTakeoff.php';
$bridge=new \\Brebo\\Office\\Calculation\\OfficeCalcRecipeCatalogPriceBridge($sourceAdapter);
$recipe=[['code'=>'SCREW','basis'=>'item','unit'=>'st','per_basis'=>'8',
    'loss_pct'=>'0','package_size'=>'100']];
$type=['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2','height_m'=>'1.5'];
$selections=['SCREW'=>['supplier_article_id'=>1,'price_id'=>1]];
foreach([16,17] as $count){
    $takeoff=\\Brebo\\Office\\Calculation\\OfficeCalcWindowMaterialTakeoff::preview(
        $type,[['housing_type_id'=>1,'homes'=>$count,'items_per_home'=>1]],$recipe);
    $priced=$bridge->preview('7','2026-11-14',$takeoff['lines'],$selections);
    $expect($takeoff['lines'][0]['package_count']===2,'Supplier packaging rounding');
    $expect($priced['purchase_cost_cents']===8100,'Actual SQLite catalog price not applied');
    $expect($priced['lines'][0]['source_reference']==='sales:price:1','Supplier source not retained');
}
echo "OFFICE_CALC_RECIPE_MATERIAL_SQLITE=PASS\n";
