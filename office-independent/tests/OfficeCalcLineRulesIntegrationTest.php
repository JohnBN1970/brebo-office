<?php
declare(strict_types=1);

foreach(['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftCollaboration','OfficeCalcDraftPriceSourceSchema','OfficeCalcLineRules','OfficeCalcCommercialRepository'] as $class)
    require_once __DIR__.'/../src/Calculation/'.$class.'.php';
foreach(['OfficeCalculationQuotationDraft','OfficeIssuedQuotationCosts','OfficeIssuedQuotationPdf'] as $class)
    require_once __DIR__.'/../src/Quotation/'.$class.'.php';
use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftPriceSourceSchema,OfficeCalcCommercialRepository,OfficeCalcLineRules};
use Brebo\Office\Quotation\{OfficeCalculationQuotationDraft,OfficeIssuedQuotationCosts,OfficeIssuedQuotationPdf};

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT,relation_id INTEGER,contact_id INTEGER,title TEXT,currency TEXT)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER UNIQUE)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER,PRIMARY KEY(draft_id,operator_id))',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT UNIQUE,title TEXT,status TEXT)',
    "CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT DEFAULT '0',general_cost_pct TEXT DEFAULT '10',risk_pct TEXT DEFAULT '0',profit_pct TEXT DEFAULT '0',commercial_adjustment TEXT DEFAULT '0',sales_price TEXT)",
    "CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT DEFAULT '0',material_unit_cost TEXT DEFAULT '0',equipment_unit_cost TEXT DEFAULT '0',subcontracting_unit_cost TEXT DEFAULT '0',other_unit_cost TEXT DEFAULT '0')",
    'CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(version_id,recipe_instance_id))',
    'CREATE TABLE office_calc_version_headings(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER,parent_heading_id INTEGER,UNIQUE(version_id,code_system,heading_code))',
    'CREATE TABLE office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER PRIMARY KEY)',
    'CREATE TABLE office_quotations(id INTEGER PRIMARY KEY AUTOINCREMENT,relation_id INTEGER,opportunity_id INTEGER,contact_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,quotation_type TEXT,title TEXT,status TEXT,currency TEXT,version INTEGER,created_by INTEGER,amount_ex_vat_cents INTEGER DEFAULT 0,updated_at TEXT,approved_by INTEGER,approved_at TEXT)',
    'CREATE TABLE office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT,created_by INTEGER,PRIMARY KEY(quotation_id,version))',
    'CREATE TABLE office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,opportunity_id INTEGER,draft_id INTEGER,calculation_version INTEGER,cost_json TEXT,cost_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version))',
    'CREATE TABLE office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,calculation_version INTEGER,series_id INTEGER)',
    'CREATE TABLE office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER)',
] as $sql)$db->exec($sql);
foreach(OfficeCalcDraftPriceSourceSchema::columns() as $name=>$definition)
    $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name==='price_source_type'?" TEXT NOT NULL DEFAULT 'manual'":' TEXT'));
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Calculator',1,1),(8,'Reviewer',1,1),(9,'Other',1,1);
    INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open',1,NULL,'Regeltypen ketentest','EUR');
    INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101);
    INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8,7)");
foreach(['OFFICE_CALC_DRAFT_MATERIALS_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED',
    'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
foreach(['OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=');
$repo=new OfficeCalcCrmDraftLineRepository($db);$audit=new OfficeCalcDraftCollaboration($db);
$rights=static fn(PDO $db,int $actor,int $deal):bool=>$deal===11&&in_array($actor,[7,8],true);
$token=static fn():string=>$audit->token($audit->state(1));
$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $run,string $message):void{try{$run();}catch(DomainException){return;}throw new RuntimeException($message);};
$line=static function(string $id)use($repo,$rights):array{return array_column($repo->list(1,7,$rights),null,'line_id')[$id];};
$properties=static function(string $id,array $input)use($repo,$rights,$token):void{$repo->saveLineProperties(1,7,$id,$input,$rights,$token());};
$h1=$repo->addHeading(1,7,'free','A','Eerste werkzaamheden',$rights,$token());
$h2=$repo->addHeading(1,7,'free','B','Tweede werkzaamheden',$rights,$token());
$repo->save(1,7,'base','material','Basis vijf componenten',1,1000,null,$rights,$token(),'Basis toegevoegd','2','10','st',null,null,null,
    ['labor'=>'1','material'=>'10','equipment'=>'2','subcontract'=>'3','other'=>'4']);
foreach([
    ['allowance','other','Stelpost werkzaamheden','1','50'],['option','material','Extra optie','3','100'],
    ['note','other','Toelichting voor uitvoering','4','900'],['adjustable','labor','Montage verrekenbaar','16','45'],
    ['distributed','other','Algemene uitvoering','1','30'],
] as [$id,$kind,$title,$quantity,$cost])$repo->save(1,7,$id,$kind,$title,1,(int)$cost*100,null,$rights,$token(),'Toegevoegd',$quantity,$cost,'st');
$repo->assignHeading(1,7,'base',$h1,$rights,$token());
$repo->assignHeading(1,7,'allowance',$h2,$rights,$token());
$repo->assignHeading(1,7,'adjustable',$h2,$rights,$token());
// Price evidence is independent of the financial role and remains immutable.
$priceEvidence=json_encode(['supplier_article_id'=>77,'price_id'=>3,'price'=>'100.0000'],JSON_THROW_ON_ERROR);
$db->prepare("UPDATE calculation_lines SET price_source_type='article',source_supplier='Fictieve bron',source_reference='Fixture-3',source_unit_price='100.0000',source_details=? WHERE code='M:option'")->execute([$priceEvidence]);
$properties('base',['rule_type'=>'normal','reviewed'=>'1']);
$properties('allowance',['rule_type'=>'allowance','vat_percent'=>'9']);
$properties('option',['rule_type'=>'option','reviewed'=>'1']);
$properties('note',['rule_type'=>'note','vat_percent'=>'0']);
$properties('adjustable',['rule_type'=>'adjustable','actual_quantity'=>'17','vat_percent'=>'0']);
$properties('distributed',['rule_type'=>'distributed','distribution_basis'=>'equal','distribution_targets'=>[$h1,$h2]]);
$summary=$repo->ruleSummary(1,7,$rights);
$expect($summary['direct_total']==='885.00000000'&&$summary['options_total']==='300.00000000','Rule types must determine canonical priced scope');
$expect($summary['vat_total']==='19.20000000'&&count($summary['distributions'])===2,'VAT and distribution projection must be explicit');
$expect($summary['distributions'][0]['amount']==='15.00000000'&&$summary['distributions'][1]['amount']==='15.00000000','Distributed thirty must allocate only once');
$expect($db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn()==='885.00000000','Canonical direct total mismatch');
$expect($db->query('SELECT sales_price FROM calculation_versions')->fetchColumn()==='973.50','Commercial tail must exclude option and note');
$expect($line('adjustable')['quantity_decimal']==='16'&&$line('adjustable')['effective_quantity']==='17.0000','Actual quantity overwrote contract source');
$expect($line('note')['unit_cost_decimal']==='900'&&$line('note')['direct_total']==='0.00000000','Note must be nonfinancial without rewriting source prices');
$stored=json_decode($line('option')['source_details'],true,512,JSON_THROW_ON_ERROR);
$expect($stored['price_id']===3&&$line('option')['source_reference']==='Fixture-3','Type edit erased immutable price evidence');
$old=$token();
$properties('option',['reviewed'=>'0']);
$expect($line('option')['rule_type']==='option'&&$line('option')['vat_percent']==='21.00','Partial property update reset omitted fields');
$reject(fn()=>$repo->saveLineProperties(1,7,'option',['rule_type'=>'normal'],$rights,$old),'Stale revision accepted');
$reject(fn()=>$repo->saveLineProperties(1,9,'option',['rule_type'=>'normal'],$rights,$token()),'Unassigned actor accepted');
$reject(fn()=>$repo->saveLineProperties(1,7,'missing',['rule_type'=>'note'],$rights,$token()),'Missing source accepted');
$beforeInvalid=$token();
$reject(fn()=>$properties('distributed',['distribution_basis'=>'manual','distribution_weights'=>[$h1=>'0',$h2=>'0']]),'Zero manual allocation accepted');
$reject(fn()=>$properties('distributed',['distribution_targets'=>[9999]]),'Foreign distribution target accepted');
$expect($token()===$beforeInvalid,'Rejected distribution partially changed audit or totals');
$properties('distributed',['distribution_basis'=>'direct_cost','distribution_targets'=>[$h1]]);
$beforeInvalid=$token();
$reject(fn()=>$properties('base',['rule_type'=>'option']),'Removing all target basis must be blocked');
$reject(fn()=>$repo->assignHeading(1,7,'base',null,$rights,$token()),'Reclassification invalidated allocation');
$expect($token()===$beforeInvalid,'Invalid allocation was not rolled back');
$properties('distributed',['distribution_basis'=>'equal','distribution_targets'=>[$h1,$h2]]);
$properties('adjustable',['actual_quantity'=>'0']);
$expect($repo->ruleSummary(1,7,$rights)['direct_total']==='120.00000000'&&$line('adjustable')['quantity_decimal']==='16','Explicit actual zero not applied');
$properties('adjustable',['actual_quantity'=>'']);
$expect($repo->ruleSummary(1,7,$rights)['direct_total']==='840.00000000','Clearing actual amount did not restore contract');
$properties('adjustable',['actual_quantity'=>'17']);
$properties('option',['reviewed'=>'1']);
$repo->save(1,7,'option','material','Extra optie aangepast',1,10000,null,$rights,$token(),'Omschrijving gecontroleerd','3','100','st');
$expect(!$line('option')['reviewed']&&$line('option')['rule_type']==='option'&&$line('option')['source_reference']==='Fixture-3','Ordinary edit must invalidate OK while preserving type and price snapshot');
$db->exec("CREATE TRIGGER reject_rule_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
$beforeFailure=$token();$failed=false;
try{$properties('option',['reviewed'=>'1']);}catch(PDOException){$failed=true;}
$expect($failed&&$token()===$beforeFailure,'Properties or financial totals committed without audit');
$db->exec('DROP TRIGGER reject_rule_audit');

// The same projection crosses the commercial quotation and immutable budget
// boundary: five source components survive, option/note never enter the budget.
$db->exec("INSERT INTO calculation_lines(version_id,sort_order,line_type,code,description,unit,quantity,material_unit_cost) VALUES(1,7,'item','M:zero','Tijdelijk nulverbruik','st','0.0000','100.0000')");
$quotation=OfficeCalculationQuotationDraft::create($db,11,1,1,7);
$expect(OfficeCalculationQuotationDraft::create($db,11,1,1,7)===$quotation,'Unchanged quotation is idempotent');
$original=$db->query('SELECT * FROM office_quotation_versions WHERE version=1')->fetch(PDO::FETCH_ASSOC);
$snapshot=json_decode($original['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
$binding=$db->query('SELECT cost_json FROM office_quotation_budget_bindings WHERE quotation_version=1')->fetchColumn();
$costs=json_decode($binding,true,512,JSON_THROW_ON_ERROR);
$expect($snapshot['amount_ex_vat_cents']===97350&&count($costs['lines'])===8,'Quotation costs or commercial sale include excluded rows');
$expect(count($costs['line_properties'])===7&&$snapshot['lines'][2]['rule_type']==='option'&&$snapshot['lines'][3]['rule_type']==='note','Immutable quote loses special or zero line evidence');
$sum='0.00000000';foreach($costs['lines'] as $item)$sum=bcadd($sum,bcmul($item['quantity_decimal'],$item['unit_cost_decimal'],8),8);
$expect($sum==='885.00000000','Budget snapshot differs from priced scope');
$ids=$db->query('SELECT code,id FROM calculation_lines')->fetchAll(PDO::FETCH_KEY_PAIR);
$expect(!in_array((string)$ids['M:option'].'-material',array_column($costs['lines'],'line_id'),true)
    &&!in_array((string)$ids['O:note'].'-other',array_column($costs['lines'],'line_id'),true),'Excluded line present in budget');
$adjusted=array_values(array_filter($costs['lines'],static fn(array $item):bool=>$item['line_id']===(string)$ids['L:adjustable'].'-labor'))[0];
$expect($adjusted['quantity_decimal']==='17.0000'&&$adjusted['unit_cost_decimal']==='45.0000','Budget must use explicit actual quantity and original hourly price');
$render=new ReflectionMethod(OfficeIssuedQuotationPdf::class,'render');
$pdf=$render->invoke(null,['snapshot'=>$snapshot,'deal_id'=>11,'calculation_version'=>1,'quotation_version'=>1,'document_number'=>'O-CI-RULES']);
$expect(str_starts_with($pdf,'%PDF')&&str_contains($pdf,'Optie')&&str_contains($pdf,'niet inbegrepen')&&str_contains($pdf,'Toelichting')&&str_contains($pdf,'973,50'),'PDF omits rule distinctions or exact ex-VAT sale');
$invalid=$snapshot;unset($invalid['lines'][0]['rule_type']);
$reject(fn()=>$render->invoke(null,['snapshot'=>$invalid,'deal_id'=>11,'calculation_version'=>1,'quotation_version'=>1,'document_number'=>'O-CI-RULES']),'Partial new rule properties in PDF accepted');
$db->exec('INSERT INTO office_order_number_series VALUES(1,101)');
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,1,1,1)')->execute([$quotation]);
$readBudget=static function()use($db,$quotation):array{
    $db->beginTransaction();try{$items=OfficeIssuedQuotationCosts::read($db,11,$quotation,1);$db->commit();return $items;}
    catch(Throwable $error){$db->rollBack();throw $error;}
};
$budget=$readBudget();
$expect(count($budget)===8&&array_sum(array_column($budget,'unit_cost_cents'))===88500,'Issued cost reader changed priced work budget');
$properties('option',['rule_type'=>'normal']);
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quotation,1,8),'Changed rule approved without refreshed quotation');
$expect($readBudget()===$budget,'Historical accepted budget followed mutable current rules');
$expect($db->query('SELECT * FROM office_quotation_versions WHERE version=1')->fetch(PDO::FETCH_ASSOC)===$original,'Original quote snapshot was edited');
$expect(OfficeCalculationQuotationDraft::create($db,11,1,1,7)===$quotation&&$db->query('SELECT version FROM office_quotations')->fetchColumn()===2,'Rule change must create a new quotation revision');
$fresh=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=2')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$expect($fresh['amount_ex_vat_cents']===130350,'Explicit inclusion must add option exactly once with existing tail');
$properties('base',['vat_percent'=>'9']);
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quotation,2,8),'VAT edit approved against old snapshot');
OfficeCalculationQuotationDraft::create($db,11,1,1,7);
$properties('base',['reviewed'=>'1']);
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$quotation,3,8),'OK edit escaped exact-source snapshot binding');
OfficeCalculationQuotationDraft::create($db,11,1,1,7);
OfficeCalculationQuotationDraft::approve($db,11,$quotation,4,8);
$expect($db->query('SELECT status FROM office_quotations')->fetchColumn()==='approved','Current source could not be approved by second actor');
$db->exec("UPDATE calculation_versions SET status='accepted'");
$reject(fn()=>$properties('note',['rule_type'=>'normal']),'Accepted calculation properties changed');

// Rule protection also applies when commercial defaults are disabled. Refresh
// keeps an existing manually agreed sale price and creates immutable revisions.
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=');
$db->exec("INSERT INTO calculation_versions(calculation_id,version_no,status,direct_cost) SELECT calculation_id,2,'draft',direct_cost FROM calculation_versions WHERE version_no=1");
$columns=$db->query('PRAGMA table_info(calculation_lines)')->fetchAll(PDO::FETCH_ASSOC);
$names=array_values(array_filter(array_column($columns,'name'),static fn(string $name):bool=>$name!=='id'));
$selection=array_map(static fn(string $name):string=>$name==='version_id'?'2':$name,$names);
$db->exec('INSERT INTO calculation_lines('.implode(',',$names).') SELECT '.implode(',',$selection).' FROM calculation_lines WHERE version_id=1');
$headingMap=[];
foreach($db->query('SELECT * FROM office_calc_version_headings WHERE version_id=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $heading){
    $db->prepare('INSERT INTO office_calc_version_headings(version_id,code_system,heading_code,title,sort_order) VALUES(2,?,?,?,?)')->execute([$heading['code_system'],$heading['heading_code'],$heading['title'],$heading['sort_order']]);
    $headingMap[(int)$heading['id']]=(int)$db->lastInsertId();
}
$q=$db->query("SELECT id,source_details FROM calculation_lines WHERE version_id=2 AND code='O:distributed'");$distributed=$q->fetch(PDO::FETCH_ASSOC);
$metadata=json_decode($distributed['source_details'],true,512,JSON_THROW_ON_ERROR);
$metadata[OfficeCalcLineRules::KEY]['distribution']['targets']=array_map(static fn(int $id):int=>$headingMap[$id],$metadata[OfficeCalcLineRules::KEY]['distribution']['targets']);
$db->prepare('UPDATE calculation_lines SET source_details=? WHERE id=?')->execute([json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$distributed['id']]);
$manualQuote=OfficeCalculationQuotationDraft::create($db,11,1,2,7);
$expect(OfficeCalculationQuotationDraft::setSalePrice($db,11,$manualQuote,1,7,'1500.00')===2,'Manual quote route unavailable');
$properties('base',['vat_percent'=>'0']);
$reject(fn()=>OfficeCalculationQuotationDraft::approve($db,11,$manualQuote,2,8),'Noncommercial quotation accepted changed line metadata');
OfficeCalculationQuotationDraft::create($db,11,1,2,7);
$q=$db->prepare('SELECT snapshot_json FROM office_quotation_versions WHERE quotation_id=? AND version=3');$q->execute([$manualQuote]);
$manual=json_decode($q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$expect($manual['commercial_sale_price_ex_vat']==='1500.00'&&$manual['amount_ex_vat_cents']===150000&&!isset($manual['commercial_breakdown']),'Refresh silently converted or repriced manual quotation');
OfficeCalculationQuotationDraft::approve($db,11,$manualQuote,3,8);
echo "OFFICE_CALC_LINE_RULES_INTEGRATION=PASS\n";
