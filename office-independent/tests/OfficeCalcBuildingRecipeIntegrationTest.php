<?php
declare(strict_types=1);
foreach (['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration','OfficeCalcDraftPriceSourceSchema','OfficeCalcDraftMaterialSource','OfficeCalcBuildingRecipe'] as $class)
    require_once __DIR__.'/../src/Calculation/'.$class.'.php';
foreach (['MaterialCatalogReadModel','OfficeMaterialAccess'] as $class) require_once __DIR__.'/../src/Materials/'.$class.'.php';

use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftPriceSourceSchema,OfficeCalcDraftMaterialSource,OfficeCalcBuildingRecipe};
use Brebo\Office\Materials\{MaterialCatalogReadModel,OfficeMaterialAccess};

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'CREATE TABLE office_module_permissions(operator_id TEXT,module TEXT,permission TEXT)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'CREATE TABLE office_calc_calculations(id INTEGER PRIMARY KEY,project_id INTEGER)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER UNIQUE)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT UNIQUE,title TEXT,status TEXT)',
    'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost NUMERIC DEFAULT 0)',
    'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity NUMERIC,labour_unit_cost NUMERIC DEFAULT 0,material_unit_cost NUMERIC DEFAULT 0,equipment_unit_cost NUMERIC DEFAULT 0,subcontracting_unit_cost NUMERIC DEFAULT 0,other_unit_cost NUMERIC DEFAULT 0,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,calc_labor_driver TEXT,calc_labor_rate_code TEXT,calc_net_quantity TEXT,calc_material_loss_percent TEXT,calc_extra_labor_hours TEXT,calc_quantity_source TEXT,calc_quantity_source_ref TEXT)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER,PRIMARY KEY(draft_id,operator_id))',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'CREATE TABLE office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,revision INTEGER,quantity TEXT,unit TEXT,description TEXT,classification_code TEXT,housing_type_id INTEGER)',
    'CREATE TABLE office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER)',
    'CREATE TABLE office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER)',
    'CREATE TABLE office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER)',
    'CREATE TABLE office_calc_labor_rates(code TEXT PRIMARY KEY,description TEXT,hourly_rate TEXT,active INTEGER)',
    'CREATE TABLE brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER)',
    'CREATE TABLE brebo_article(id INTEGER PRIMARY KEY,description TEXT,base_unit TEXT,active INTEGER)',
    'CREATE TABLE brebo_supplier_article(id INTEGER PRIMARY KEY,supplier_id INTEGER,article_id INTEGER,supplier_article_no TEXT,use_unit TEXT,active INTEGER)',
    'CREATE TABLE brebo_catalog_import(id INTEGER PRIMARY KEY,status TEXT)',
    'CREATE TABLE brebo_article_price(id INTEGER PRIMARY KEY,supplier_article_id INTEGER,catalog_import_id INTEGER,currency TEXT,quantity_from NUMERIC,valid_from TEXT,valid_until TEXT,net_price TEXT)',
    'CREATE TABLE brebo_material_import_reviews(catalog_import_id INTEGER PRIMARY KEY,actor_id TEXT,reviewed_at INTEGER)',
] as $sql) $db->exec($sql);
foreach (OfficeCalcDraftPriceSourceSchema::columns() as $name => $definition)
    $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name === 'price_source_type' ? " TEXT NOT NULL DEFAULT 'manual'" : ' TEXT NULL'));
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Calculator',1,1),(8,'No rights',1,1);
    INSERT INTO office_module_permissions VALUES('7','materials','read');
    INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open');
    INSERT INTO office_calc_calculations VALUES(101,NULL);
    INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101);
    INSERT INTO office_crm_deal_buildings VALUES(11,4);
    INSERT INTO office_building_elements VALUES(19,4,2,'16.0000','st','Kozijnen','31',NULL),(20,5,2,'16.0000','st','Ander gebouw','31',NULL);
    INSERT INTO office_calc_labor_rates VALUES('MONTEUR','Montage','45.0000',1);
    INSERT INTO brebo_supplier VALUES(1,'Fictieve leverancier',1);
    INSERT INTO brebo_article VALUES(1,'Kozijn','st',1);
    INSERT INTO brebo_supplier_article VALUES(1,1,1,'FRAME','st',1);
    INSERT INTO brebo_catalog_import VALUES(1,'actief');
    INSERT INTO brebo_article_price VALUES(1,1,1,'EUR',1,'2020-01-01',NULL,'80.0000');
    INSERT INTO brebo_material_import_reviews VALUES(1,'7',1700000000)");
foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_MATERIALS_ENABLED',
    'OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED',
    'OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_RATES_SCHEMA_VERIFIED',
    'OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=');
$repo = new OfficeCalcCrmDraftLineRepository($db);
$audit = new OfficeCalcDraftCollaboration($db);
$materials = new OfficeCalcDraftMaterialSource(new MaterialCatalogReadModel($db), new OfficeMaterialAccess($db));
$rights = static fn(PDO $db, int $actor, int $opportunity): bool => $actor === 7 && $opportunity === 11;
$token = static fn(): string => $audit->token($audit->state(1));
$expect = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reject = static function(callable $action, string $message): void {
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
};
$input = ['recipe_instance_id' => 'windows', 'recipe_name' => 'Kozijnen plaatsen', 'recipe_quantity' => '', 'width_m' => '1.2', 'height_m' => '1.5', 'lines' => [
    ['key' => 'frame', 'description' => 'Kozijnen', 'cost_type' => 'material', 'unit' => 'st', 'basis' => 'item', 'factor' => '1', 'unit_cost' => '999', 'supplier_article_id' => '1', 'price_id' => '1'],
    ['key' => 'band', 'description' => 'Compriband', 'cost_type' => 'material', 'unit' => 'm', 'basis' => 'perimeter_m', 'factor' => '1', 'unit_cost' => '2.5', 'loss_pct' => '10', 'package_size' => '10'],
    ['key' => 'screws', 'description' => 'Schroeven', 'cost_type' => 'material', 'unit' => 'st', 'basis' => 'item', 'factor' => '8', 'unit_cost' => '15', 'package_size' => '100', 'price_basis' => 'package'],
    ['key' => 'labor', 'description' => 'Montage', 'cost_type' => 'labor', 'unit' => 'uur', 'basis' => 'item', 'factor' => '1.5', 'unit_cost' => '999', 'rate_code' => 'MONTEUR', 'norm_source' => 'Fictieve norm revisie 1'],
]];
$initial = $token();
$reject(fn() => $repo->saveBuildingRecipe(1,8,19,2,$input,$rights,$initial,$materials), 'Unauthorized recipe mutation');
$reject(fn() => $repo->saveBuildingRecipe(1,7,20,2,$input,$rights,$initial,$materials), 'Cross-building recipe accepted');
$reject(fn() => $repo->saveBuildingRecipe(1,7,19,1,$input,$rights,$initial,$materials), 'Stale building revision accepted');
$expect($token() === $initial, 'Rejected recipe changed draft');
$forged=$input;$forged['library_origin']=['selector'=>'approved:1:1','instance_id'=>'other','recipe_hash'=>str_repeat('a',64),'source_hash'=>str_repeat('b',64),'confirmed'=>'1'];
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$forged,$rights,$initial,$materials),'Unavailable approved-reference source cannot be forged into recipe');
$expect($token()===$initial&&!$db->inTransaction(),'Failed source verification rolls back target transaction');
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$initial,$materials);
$group = $repo->recipeGroups(1,7,$rights)[0];
$expect($group['quantity'] === '16.0000' && $group['labor_hours'] === '24.0000' && $group['direct_cost'] === '2640.00000000', '16 element persisted total');
$expect($group['lines'][1]['required_quantity'] === '95.0400' && $group['lines'][1]['purchase_quantity'] === '100.0000', 'Consumption and packaging distinct');
$expect($group['canonical_lines'][0]['unit_cost_decimal'] === '80', 'Browser price ignored for selected catalogue source');
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources')->fetchColumn() === 4, 'Every line linked to building source');
$oldRevision = $token();
$oldAudit = $audit->detail(1,7,(int)$audit->history(1,7,$rights)[0]['id'],$rights);
$db->exec("UPDATE brebo_article_price SET net_price='90.0000' WHERE id=1; UPDATE office_calc_labor_rates SET hourly_rate='60.0000' WHERE code='MONTEUR'");
$input['recipe_quantity'] = '17';
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$oldRevision,$materials);
$group = $repo->recipeGroups(1,7,$rights)[0];
$expect($group['quantity'] === '17.0000' && $group['labor_hours'] === '25.5000' && $group['direct_cost'] === '2812.50000000', '17 elements reprice only quantities and preserve rate snapshots');
$expect($group['source_quantity'] === '16.0000' && $db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn() === '16.0000', 'Calculation override must not rewrite building');
$expect(count($group['canonical_lines']) === 4 && (int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn() === 4, 'Regeneration does not duplicate lines');
$expect($audit->detail(1,7,(int)$oldAudit['id'],$rights)['content_hash'] === $oldAudit['content_hash'], 'Earlier calculation snapshot immutable');
$reject(fn() => $repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$oldRevision,$materials), 'Stale calculation revision accepted');

// Updating a generated line is an explicit override and survives a later recipe quantity change.
$repo->save(1,7,'rcp-windows-band','material','Afwijkende bandhoeveelheid',1,250,null,$rights,$token(),'Gecontroleerde afwijking','190','2.5','m');
$input['recipe_quantity'] = '18';
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$token(),$materials);
$group = $repo->recipeGroups(1,7,$rights)[0];
$expect($group['lines'][1]['manual_quantity'] === '190.0000' && $group['lines'][1]['purchase_quantity'] === '190.0000', 'Manual quantity override retained');
$input['lines'][1]['manual_quantity'] = '';
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$token(),$materials);
$group = $repo->recipeGroups(1,7,$rights)[0];
$expect($group['lines'][1]['manual_quantity'] === null && $group['lines'][1]['purchase_quantity'] === '110.0000', 'Explicit reset restores recipe factor');

// Same-name prefix cannot overwrite a distinct instance.
$second = $input;
$second['recipe_instance_id'] = 'windows-other';
$second['recipe_name'] = 'Afzonderlijk recept';
$repo->saveBuildingRecipe(1,7,19,2,$second,$rights,$token(),$materials);
$input['recipe_quantity'] = '17';
$repo->saveBuildingRecipe(1,7,19,2,$input,$rights,$token(),$materials);
$expect(count($repo->recipeGroups(1,7,$rights)) === 2 && (int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn() === 8, 'Recipe identifiers remain isolated');

// A row deletion edits the recipe definition too: recalculation must not resurrect it.
$repo->remove(1,7,'rcp-windows-screws',$token(),'Geen schroeven in deze scope',$rights);
$groups = $repo->recipeGroups(1,7,$rights);
$current = array_values(array_filter($groups, static fn(array $g): bool => $g['instance_id'] === 'windows'))[0]['input'];
$expect(count($current['lines']) === 3, 'Recipe definition follows explicit deletion');
$repo->saveBuildingRecipe(1,7,19,2,$current,$rights,$token(),$materials);
$expect((int)$db->query("SELECT COUNT(*) FROM calculation_lines WHERE code='M:rcp-windows-screws'")->fetchColumn() === 0, 'Removed recipe line resurrected');

// Audit failure leaves every existing financial line and source relation unchanged.
$beforeFailure = $token();
$db->exec("CREATE TRIGGER reject_recipe_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
$failed = false;
try { $current['recipe_quantity'] = '22'; $repo->saveBuildingRecipe(1,7,19,2,$current,$rights,$beforeFailure,$materials); }
catch (PDOException) { $failed = true; }
$expect($failed && $token() === $beforeFailure, 'Recipe and audit must commit atomically');
$db->exec('DROP TRIGGER reject_recipe_audit');

// Replacing a reviewed material preserves net quantity, loss and all other canonical components.
require_once __DIR__.'/../src/Calculation/OfficeCalcRecipeMaterialWriter.php';
$writer = new \Brebo\Office\Calculation\OfficeCalcRecipeMaterialWriter($repo, $materials);
$repo->save(1,7,'adjusted','material','Materiaal met verlies',1,200,null,$rights,$token(),'Verlies vastgesteld','11','2','st',null,
    ['net_quantity'=>'10','material_loss_percent'=>'10','extra_labor_hours'=>null],null,
    ['labor'=>'1','material'=>'2','equipment'=>'0','subcontract'=>'0','other'=>'0']);
$writer->save(1,7,'adjusted',$token(),$rights,1,1,'2026-12-09','11','st');
$adjusted = array_values(array_filter($repo->list(1,7,$rights), static fn(array $line): bool => $line['line_id'] === 'adjusted'))[0];
$expect($adjusted['net_quantity_decimal'] === '10' && $adjusted['material_loss_percent'] === '10'
    && $adjusted['quantity_decimal'] === '11' && $adjusted['cost_components']['labor'] === '1', 'Material replacement retained correction and mixed cost components');
$repo->save(1,7,'wrongunit','material','Band per meter',1,100,null,$rights,$token(),'Eenheid meter','1','1','m');
$beforeUnitMismatch = $token();
$reject(fn() => $writer->save(1,7,'wrongunit',$beforeUnitMismatch,$rights,1,1,'2026-12-09','1','st'), 'Article unit mismatch silently converted quantities');
$expect($token() === $beforeUnitMismatch, 'Rejected unit change mutated financial lines');

// Ordinary grid component edits must remain effective after recipe recalculation.
$parts = ['labor'=>'0.25','material'=>'2.5','equipment'=>'0.1','subcontract'=>'0','other'=>'0'];
$repo->save(1,7,'rcp-windows-band','material','Band inclusief hulpmiddelen',1,250,null,$rights,$token(),'Gemengde receptafwijking','110','2.5','m',null,null,null,$parts);
$mixedGroup = array_values(array_filter($repo->recipeGroups(1,7,$rights), static fn(array $group): bool => $group['instance_id'] === 'windows'))[0];
$repo->saveBuildingRecipe(1,7,19,2,$mixedGroup['input'],$rights,$token(),$materials);
$mixedLine = array_values(array_filter($repo->list(1,7,$rights), static fn(array $line): bool => $line['line_id'] === 'rcp-windows-band'))[0];
$expect($mixedLine['cost_components']['labor'] === '0.25' && $mixedLine['cost_components']['equipment'] === '0.1', 'Regeneration erased manually reviewed components');

$repo->save(1,7,'rcp-windows-labor','labor','Montage afwijkende uren',1,5294,null,$rights,$token(),'Uren gecontroleerd',
    '25.5','52.9411','uur',null,null,['driver'=>'hours','input'=>'30','hourly_rate'=>'45','rate_code'=>'MONTEUR']);
$editedLabor = array_values(array_filter($repo->list(1,7,$rights), static fn(array $line): bool => $line['line_id'] === 'rcp-windows-labor'))[0];
$expect($editedLabor['quantity_decimal'] === '30' && $editedLabor['unit_cost_decimal'] === '45' && $editedLabor['labor_hours'] === '30.0000', 'Recipe labor grid edit must store actual hours and original hourly price');
$editedGroup = array_values(array_filter($repo->recipeGroups(1,7,$rights), static fn(array $group): bool => $group['instance_id'] === 'windows'))[0];
$repo->saveBuildingRecipe(1,7,19,2,$editedGroup['input'],$rights,$token(),$materials);
$editedGroup = array_values(array_filter($repo->recipeGroups(1,7,$rights), static fn(array $group): bool => $group['instance_id'] === 'windows'))[0];
$expect($editedGroup['labor_hours'] === '30.0000', 'Manual hours override must survive recipe recalculation');
$refresh = $editedGroup['input'];
$refresh['refresh_prices'] = '1';
$repo->saveBuildingRecipe(1,7,19,2,$refresh,$rights,$token(),$materials);
$refreshed = array_values(array_filter($repo->recipeGroups(1,7,$rights), static fn(array $group): bool => $group['instance_id'] === 'windows'))[0];
$refreshedPrices = array_column($refreshed['lines'], 'unit_cost', 'key');
$expect($refreshedPrices['frame'] === '90.0000' && $refreshedPrices['labor'] === '60.0000', 'Explicit price refresh must reread the selected catalogue and labor rates');

// Reapplying a recipe preserves explicit financial classification and VAT,
// invalidates the manual OK, and reads group totals from the canonical projection.
$repo->saveLineProperties(1,7,'rcp-windows-band',['rule_type'=>'option','vat_percent'=>'9','reviewed'=>'1'],$rights,$token());
$reapply=$refreshed['input'];$reapply['recipe_quantity']='18';
$repo->saveBuildingRecipe(1,7,19,2,$reapply,$rights,$token(),$materials);
$classified=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']==='windows'))[0];
$classifiedBand=array_values(array_filter($classified['canonical_lines'],static fn(array $line):bool=>$line['line_id']==='rcp-windows-band'))[0];
$expect($classifiedBand['rule_type']==='option'&&$classifiedBand['vat_percent']==='9.00'&&!$classifiedBand['reviewed'],'Recipe regeneration lost classification or retained obsolete OK');
$actualGroup='0.00000000';foreach($classified['canonical_lines'] as $line)$actualGroup=bcadd($actualGroup,$line['direct_total'],8);
$expect($actualGroup===$classified['direct_cost']&&$classifiedBand['direct_total']==='0.00000000','Recipe group included an excluded option');
$db->exec("UPDATE calculation_lines SET quantity='17.9999' WHERE code='M:rcp-windows-frame'");
$drift=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']==='windows'))[0];
$driftFrame=array_values(array_filter($drift['lines'],static fn(array $line):bool=>$line['key']==='frame'))[0];
$expect($drift['requires_recalculation']&&$driftFrame['required_quantity']==='17.9999'&&$driftFrame['cost_total']==='1619.99100000','Read model silently substituted a recalculated formula for persisted quantity');
$expect((string)$db->query("SELECT quantity FROM calculation_lines WHERE code='M:rcp-windows-frame'")->fetchColumn()==='17.9999','Reading recipe rewrote stored source');
$db->exec("UPDATE calculation_lines SET quantity='18' WHERE code='M:rcp-windows-frame'");

// A dependent line follows its parent's required quantity. Single-row changes
// cannot leave it behind, while the recipe form updates both atomically.
$linked=['recipe_instance_id'=>'dependent','recipe_name'=>'Gekoppeld voorbeeld','lines'=>[
    ['key'=>'parent','description'=>'Bronmateriaal','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'1','unit_cost'=>'1'],
    ['key'=>'child','description'=>'Arbeid per materiaal','cost_type'=>'labor','unit'=>'uur','basis'=>'line','parent_line_key'=>'parent','factor'=>'0.5','unit_cost'=>'2'],
]];
$repo->saveBuildingRecipe(1,7,19,2,$linked,$rights,$token(),$materials);
$beforeDependent=$token();
$reject(fn()=>$repo->save(1,7,'rcp-dependent-parent','material','Bronmateriaal',1,100,null,$rights,$token(),'Losse wijziging','17','1','st'),'Parent quantity changed without dependent recalculation');
$reject(fn()=>$repo->remove(1,7,'rcp-dependent-parent',$token(),'Ouder vervallen',$rights),'Parent deleted while dependency remains');
$reject(fn()=>$repo->saveLineProperties(1,7,'rcp-dependent-parent',['rule_type'=>'adjustable','actual_quantity'=>'17'],$rights,$token()),'Actual quantity bypassed recipe dependency');
$expect($token()===$beforeDependent,'Rejected dependent edit partially changed recipe');
$linked['lines'][0]['manual_quantity']='17';
$repo->saveBuildingRecipe(1,7,19,2,$linked,$rights,$token(),$materials);
$linkedGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']==='dependent'))[0];
$expect($linkedGroup['labor_hours']==='8.5000'&&$linkedGroup['direct_cost']==='34.00000000','Parent override did not recalculate child');
$linked['lines'][0]['manual_quantity']='0';
$repo->saveBuildingRecipe(1,7,19,2,$linked,$rights,$token(),$materials);
$linkedGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']==='dependent'))[0];
$expect(count($linkedGroup['canonical_lines'])===2&&$linkedGroup['direct_cost']==='0.00000000','Explicit zero erased the re-editable recipe and dependency');
$leafOnly=$linked;$leafOnly['lines']=[$linked['lines'][0]];
$repo->saveBuildingRecipe(1,7,19,2,$leafOnly,$rights,$token(),$materials);
$repo->saveLineProperties(1,7,'rcp-dependent-parent',['rule_type'=>'adjustable','actual_quantity'=>'17'],$rights,$token());
$beforeDependent=$token();
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$linked,$rights,$token(),$materials),'Adding dependency ignored preexisting actual quantity');
$expect($token()===$beforeDependent,'Dependency insertion failed nonatomically');
$repo->saveLineProperties(1,7,'rcp-dependent-parent',['actual_quantity'=>''],$rights,$token());
$repo->saveBuildingRecipe(1,7,19,2,$linked,$rights,$token(),$materials);

// Packaged templates can be added to the canonical calculation before a building exists.
require_once __DIR__.'/../src/Calculation/OfficeCalcStandardRecipeCatalog.php';
$templates=\Brebo\Office\Calculation\OfficeCalcStandardRecipeCatalog::all();
$expect(count($templates)>=4,'Packaged standard recipe library is present');
$templateCodes=array_column($templates,'code');
$expect(count($templateCodes)===count(array_unique($templateCodes)),'Packaged recipe codes are unique');
foreach($templates as $template){
    $expect($template['version']===1&&$template['lines']!==[],'Versioned template has calculation rules');
    foreach($template['lines'] as $line){
        $expect(in_array($line['cost_type'],['labor','material','equipment','subcontract','other'],true)
            &&$line['basis']==='source'&&$line['unit_cost']==='0.0000','Template line has a typed parameter and no invented price');
    }
}
$standalone=\Brebo\Office\Calculation\OfficeCalcStandardRecipeCatalog::editorInput('kozijn-vervangen');
$standalone['recipe_quantity']='16';
$linksBefore=(int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources')->fetchColumn();
$repo->saveBuildingRecipe(1,7,0,0,$standalone,$rights,$token(),$materials);
$standaloneGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']===$standalone['recipe_instance_id']))[0];
$standaloneCount=(int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn();
$expect($standaloneGroup['source']['id']===0&&$standaloneGroup['source']['building_id']===0
    &&$standaloneGroup['quantity']==='16.0000'&&$standaloneGroup['labor_hours']==='32.0000'
    &&$standaloneGroup['template_origin']['code']==='kozijn-vervangen'
    &&count($standaloneGroup['canonical_lines'])===7,'Standard recipe saved and parametrically calculated without a building');
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources')->fetchColumn()===$linksBefore,
    'Unbound template does not invent a building source');
$standalone['recipe_quantity']='17';
$repo->saveBuildingRecipe(1,7,0,0,$standalone,$rights,$token(),$materials);
$standaloneGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']===$standalone['recipe_instance_id']))[0];
$expect($standaloneGroup['quantity']==='17.0000'&&$standaloneGroup['labor_hours']==='34.0000'
    &&(int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn()===$standaloneCount,
    'Changing standalone template quantity recalculates without duplicate canonical lines');
$standalone['recipe_quantity']='';
$repo->saveBuildingRecipe(1,7,19,2,$standalone,$rights,$token(),$materials);
$standaloneGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']===$standalone['recipe_instance_id']))[0];
$linksAfter=(int)$db->query('SELECT COUNT(*) FROM office_calc_line_building_sources')->fetchColumn();
$expect($standaloneGroup['source']['id']===19&&$standaloneGroup['quantity']==='16.0000'
    &&$standaloneGroup['labor_hours']==='32.0000'&&$linksAfter===$linksBefore+7,
    'Existing standalone recipe binds to a matching building element and follows its quantity');

// Glass handoff exercises the existing source-module exporter and the native canonical writer.
foreach (['Contract/GlassPositionPersistenceInterface','Contract/GlassPriceRepositoryInterface','Service/GlassApprovalPolicy','Service/GlassPositionRepository','Service/GlassPriceResolver','Service/GlassNativeCalculationHandoff'] as $class)
    require_once __DIR__.'/../../web/modules/custom/brebo_glass/src/'.$class.'.php';
foreach (['Contract/CalculationNormRepositoryInterface','Service/CalculationNormLibrary'] as $class)
    require_once __DIR__.'/../../web/modules/custom/brebo_calculation/src/'.$class.'.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcGlassHandoff.php';
$glassRecord=['position_code'=>'G-01','application_type'=>'kozijn','composition'=>'TEST','width_mm'=>1200,'height_mm'=>1500,'quantity'=>3,
    'design_wind_pressure_kpa'=>'0.5','glass_wind_resistance_kpa'=>'1.0','wind_utilization'=>'0.5','wind_standard_ref'=>'TEST','wind_calculation_ref'=>'TEST','recommended_glass_ref'=>'GLASS — test'];
$glassRecord['approval_checksum']=hash('sha256',json_encode($glassRecord,JSON_THROW_ON_ERROR));
$glassRecord+=['technical_status'=>'approved','technical_check_state'=>'passed','measurement_verified'=>1,'wind_verified'=>1,
    'approved_at'=>1,'approved_by'=>9,'approval_reference'=>'TEST','project_nid'=>10,'building_nid'=>11,'area_m2'=>'5.400'];
$glassPersistence=new class($glassRecord) implements \Drupal\brebo_glass\Contract\GlassPositionPersistenceInterface {
    public function __construct(public array $position){}
    public function currentTime():int{return 1;}
    public function isNodeBundle(int $nid,string $bundle):bool{return true;}
    public function insert(array $values):int{throw new LogicException('read only');}
    public function findAll(string $search,string $status,string $column,string $order,int $limit):array{return [];}
    public function countByStatus():array{return [];}
    public function find(int $id):?array{return $id===17?$this->position:null;}
    public function approveMeasured(int $id,array $values):int{throw new LogicException('read only');}
};
$glassNorms=new class implements \Drupal\brebo_calculation\Contract\CalculationNormRepositoryInterface {
    public bool $missing=false;
    public function activeNorms(string $domain,string $normKey):array {
        if($this->missing)return [];
        $value=['material_waste_factor'=>'1.0500','installation_hours_per_m2'=>'0.7500','handling_hours_per_piece'=>'0.1000','labour_cost_per_hour'=>'60.0000'][$normKey]??null;
        return $value===null?[]:[['id'=>1,'value'=>$value,'conditions_json'=>'{}']];
    }
};
$glassPrices=new class implements \Drupal\brebo_glass\Contract\GlassPriceRepositoryInterface {
    public float $quantity=0;
    public function catalogAvailable():bool{return true;}
    public function findMaterialPrice(string $productCode,float $quantity,string $date):?array{
        $this->quantity=$quantity;
        return ['id'=>6,'code'=>'GLASS','supplier_article_id'=>6,'price_id'=>7,'catalog_import_id'=>1,'net_price'=>'45.0000',
            'supplier_name'=>'Fictieve leverancier','supplier_article_no'=>'GLASS-STOCK','description'=>'Testglas','use_unit'=>'m2','base_unit'=>'m2','currency'=>'EUR','valid_from'=>'2020-01-01'];
    }
    public function snapshotAvailable():bool{return false;}
    public function snapshotExists(int $calculationLineId):bool{return false;}
    public function insertSnapshot(array $values):void{throw new LogicException('read only');}
};
$legacyGlassNorms=new \Drupal\brebo_calculation\Service\CalculationNormLibrary($glassNorms);
$exporter=new \Drupal\brebo_glass\Service\GlassNativeCalculationHandoff(
    new \Drupal\brebo_glass\Service\GlassPositionRepository($glassPersistence,new \Drupal\brebo_glass\Service\GlassApprovalPolicy()),
    $legacyGlassNorms,new \Drupal\brebo_glass\Service\GlassPriceResolver($glassPrices,$legacyGlassNorms));
$glassLink=['position_id'=>17,'legacy_project_id'=>10,'legacy_building_id'=>11,'target_building_id'=>4,'target_element_id'=>29,'target_element_revision'=>2,'scope'=>'supply_install'];
$glassDate=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
$oldTz=date_default_timezone_get();date_default_timezone_set('Europe/Amsterdam');
$raw=$exporter->export(7,1,[$glassLink]);
$expect(abs($glassPrices->quantity-5.67)<0.00001,'Source glass total must not multiply count twice');
$glassNorms->missing=true;$reject(fn()=>$exporter->export(7,1,[$glassLink]),'Missing source norms accepted');$glassNorms->missing=false;
$glassPersistence->position['width_mm']=1400;$reject(fn()=>$exporter->export(7,1,[$glassLink]),'Changed technical approval accepted');$glassPersistence->position=$glassRecord;
$reject(fn()=>$exporter->export(7,1,[$glassLink,$glassLink]),'Duplicate approved position in export');
date_default_timezone_set($oldTz);
$batch=\Brebo\Office\Calculation\OfficeCalcGlassHandoff::parse($raw,7,1,$glassDate);
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcGlassHandoff::parse($raw,8,1,$glassDate),'Wrong owner accepted');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcGlassHandoff::parse($raw,7,2,$glassDate),'Wrong draft accepted');
$expect($batch['positions'][17]['area_total_m2']==='5.4000','Source total area preserved');
$db->exec("INSERT INTO office_building_elements VALUES(29,4,2,'3.0000','st','Testglas','31',NULL);
    INSERT INTO brebo_article VALUES(6,'Testglas','m2',1);
    INSERT INTO brebo_supplier_article VALUES(6,1,6,'GLASS-STOCK','m2',1);
    INSERT INTO brebo_article_price VALUES(6,6,1,'EUR',1,'2020-01-01',NULL,'50.0000');
    INSERT INTO brebo_article_price VALUES(7,6,1,'EUR',5,'2020-01-01',NULL,'45.0000')");
$tierCatalog=new MaterialCatalogReadModel($db);
$expect((int)$tierCatalog->currentArticle(6,$glassDate)['price_id']===6,'Generic base price changed');
$expect((int)$tierCatalog->currentArticle(6,$glassDate,'4.9999')['price_id']===6,'Wrong below-tier price');
$expect((int)$tierCatalog->currentArticle(6,$glassDate,'5.0000')['price_id']===7,'Wrong exact tier price');
$expect((int)$tierCatalog->search('GLASS-STOCK',null,$glassDate,0,true,'5.6700')[0]['price_id']===7,'Wrong search tier');
$glassRequest=['material_choice'=>'6:7','rate_code'=>'MONTEUR'];
$writeGlass=new ReflectionMethod($repo,'writeGlassPosition');
$applyGlass=static function(array $batch,array $request)use($db,$writeGlass,$repo,$rights,$token,$materials):string {
    $db->beginTransaction();
    try{
        $result=$writeGlass->invoke($repo,1,7,$batch,17,$request,$rights,$token(),$materials);
        $db->commit();return $result;
    }catch(Throwable $e){$db->rollBack();throw $e;}
};
$glassToken=$token();
$reject(fn()=>$repo->applyGlassPosition(1,7,['confirmed'=>'1','position_id'=>'17','batch_sha256'=>$batch['sha256']],$rights,$glassToken,$materials),'Unstaged handoff accepted');
$reject(fn()=>$applyGlass($batch,['material_choice'=>'1:1','rate_code'=>'MONTEUR']),'Unrelated catalogue price accepted');
$reject(fn()=>$applyGlass($batch,['material_choice'=>'6:6','rate_code'=>'MONTEUR']),'Base price accepted instead of eligible tier');
$wrongBuilding=$batch;$wrongBuilding['positions'][17]['target_building_id']=5;
$reject(fn()=>$applyGlass($wrongBuilding,$glassRequest),'Wrong target building accepted');
$expect($token()===$glassToken,'Rejected handoff changed draft');
$glassInstance=$applyGlass($batch,$glassRequest);
$glassGroup=array_values(array_filter($repo->recipeGroups(1,7,$rights),static fn(array $g):bool=>$g['instance_id']===$glassInstance))[0];
$expect(count($glassGroup['canonical_lines'])===3&&$glassGroup['geometry']['area_total_m2']==='5.4000'
    &&$glassGroup['labor_hours']==='4.3500'&&$glassGroup['direct_cost']==='516.15000000'
    &&$glassGroup['glass_origin']['position']['approval_checksum']===$glassRecord['approval_checksum'],'Glass canonical quantity, prices, hours and source snapshot');
$glassToken=$token();
$reject(fn()=>$applyGlass($batch,$glassRequest),'Repeat handoff duplicated rows');
$reject(fn()=>$repo->saveBuildingRecipe(1,7,29,2,$glassGroup['input'],$rights,$glassToken,$materials),'Untrusted glass edit accepted');
$reject(fn()=>$repo->remove(1,7,'rcp-'.$glassInstance.'-glass',$glassToken,'delete',$rights),'Partial source deletion accepted');
$expect($token()===$glassToken,'Rejected glass modification changed draft');
echo "OFFICE_CALC_GLASS_HANDOFF=PASS\n";
require_once __DIR__.'/../src/Calculation/OfficeGlassSupplierKnowledge.php';
require_once __DIR__.'/../src/Documents/OfficeAiKnowledgeStore.php';
$reference=\Brebo\Office\Calculation\OfficeGlassSupplierKnowledge::class;
$sourceContent=json_decode($reference::content(),true,32,JSON_THROW_ON_ERROR);
$models=$reference::models();
$expect(count($models)===48&&$models[1]['historical_surcharge_percent']===40&&$models[25]['historical_surcharge_percent']===160
    &&$models[53]['historical_surcharge_percent']===200&&$models[53]['conflicting_source']&&$models[54]['conflicting_source']
    &&$models[20]['source_angle_degrees']===60&&!isset($models[24]),'Supplier models, source conflict and sparse numbering');
$expect($sourceContent['status']==='historical_review_only'&&$sourceContent['auto_price']===false
    &&array_reduce($models,static fn(bool $ok,array $m):bool=>$ok&&$m['auto_price']===false&&$m['technical_approval_required'],true),'Historical prices must never activate');
$terms=array_column($reference::terms(),null,0);
$expect($terms['minimum_insulated'][2]==='0.65'&&$terms['minimum_single'][2]==='0.50'
    &&$terms['route_delivery'][3]==='EUR/adres'&&$terms['rack_rental'][3]==='EUR/bok/kalenderdag'
    &&$terms['delivery_boundary'][2]===null,'Supplier charge scope, minimum and ambiguous boundary');
$expect($reference::appliesTo('Vandaglas B.V.')&&!$reference::appliesTo('Other Vandaglas supplier'),'Supplier exact identification');
$expect($reference::token('session',str_repeat('s',32),'4')!==$reference::token('session',str_repeat('s',32),'5'),'Project-bound supplier CSRF');
$knowledgeDb=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$knowledgeDb->exec("CREATE TABLE office_ai_knowledge_revisions(knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,status TEXT DEFAULT 'draft',PRIMARY KEY(knowledge_id,revision))");
$knowledgeStore=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($knowledgeDb,static fn(string $actor,string $type,string $scope,string $action):bool=>$actor==='7'&&$type==='project'&&$scope==='4'&&in_array($action,['read','create'],true));
$storeReference=static fn(string $actor,string $scope)=>$knowledgeStore->createReferenceOnce($actor,'project',$scope,'calculation',$reference::TITLE,$reference::content(),$reference::SOURCE);
$refId=$storeReference('7','4');
$expect($storeReference('7','4')===$refId&&(int)$knowledgeDb->query('SELECT COUNT(*) FROM office_ai_knowledge_revisions')->fetchColumn()===1
    &&$knowledgeDb->query('SELECT status FROM office_ai_knowledge_revisions')->fetchColumn()==='draft','Reference idempotent and draft only');
foreach([['8','4'],['7','5']] as [$badActor,$badScope]){
    $denied=false;try{$storeReference($badActor,$badScope);}catch(RuntimeException $e){$denied=$e->getMessage()==='knowledge_access_denied';}
    $expect($denied,'Reference accepted unauthorized actor or scope');
}
echo "OFFICE_CALC_GLASS_SUPPLIER_REFERENCE=PASS\n";


// Locked accepted versions cannot be regenerated, and incomplete labor edits cannot erase norms.
$reject(fn() => $repo->save(1,7,'rcp-windows-labor','labor','Montage',1,4500,null,$rights,$token(),'Ontbrekende uren','99','45','uur'), 'Labor metadata silently discarded');
$db->exec("UPDATE calculation_versions SET status='accepted'");
$reject(fn() => $repo->saveBuildingRecipe(1,7,19,2,$current,$rights,$token(),$materials), 'Accepted calculation altered');
echo "OFFICE_CALC_BUILDING_RECIPE_INTEGRATION=PASS\n";
