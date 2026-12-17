<?php
declare(strict_types=1);
foreach (['Quotation/OfficeCalculationQuotationDraft','Quotation/OfficeIssuedQuotationCosts','WorkingBudget/LockedBaselineLines',
    'WorkingBudget/WorkingBudgetKpiProjection','WorkingBudget/ProjectBudgetReadModel','WorkingBudget/ProjectBudgetPanel'] as $class) require_once __DIR__.'/../src/'.$class.'.php';
use Brebo\Office\Quotation\{OfficeCalculationQuotationDraft,OfficeIssuedQuotationCosts};
use Brebo\Office\WorkingBudget\{LockedBaselineLines,ProjectBudgetReadModel,ProjectBudgetPanel};
$expect=static function(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);};
$reject=static function(callable $fn,string $label):void {try{$fn();}catch(DomainException){return;}throw new RuntimeException($label);};
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)',
    'office_crm_opportunities(id INTEGER PRIMARY KEY,relation_id INTEGER,contact_id INTEGER,title TEXT,currency TEXT,status TEXT,stage TEXT)',
    'office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,calculation_id INTEGER,created_by INTEGER,project_id INTEGER)',
    'office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER)',
    'calculations(id INTEGER PRIMARY KEY,office_calculation_id INTEGER,office_project_id INTEGER)',
    'calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,direct_cost TEXT,status TEXT DEFAULT \'draft\')',
    "calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,line_type TEXT DEFAULT 'item',sort_order INTEGER DEFAULT 0,code TEXT,description TEXT,unit TEXT,quantity TEXT,
        labour_unit_cost TEXT DEFAULT '0.0000',material_unit_cost TEXT DEFAULT '0.0000',equipment_unit_cost TEXT DEFAULT '0.0000',subcontracting_unit_cost TEXT DEFAULT '0.0000',other_unit_cost TEXT DEFAULT '0.0000',
        calc_net_quantity TEXT,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,calc_labor_driver TEXT,calc_labor_rate_code TEXT,
        price_source_type TEXT,source_details TEXT,source_supplier TEXT,source_reference TEXT,source_unit_price TEXT,source_price_date TEXT,source_document_id INTEGER)",
    'office_quotations(id INTEGER PRIMARY KEY AUTOINCREMENT,relation_id INTEGER,opportunity_id INTEGER,contact_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,quotation_type TEXT,title TEXT,status TEXT,currency TEXT,version INTEGER,created_by INTEGER,amount_ex_vat_cents INTEGER DEFAULT 0,updated_at TEXT,approved_by INTEGER,approved_at TEXT)',
    'office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT,created_by INTEGER,PRIMARY KEY(quotation_id,version))',
    'office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,opportunity_id INTEGER,draft_id INTEGER,calculation_version INTEGER,cost_json TEXT,cost_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version))',
    'office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER)',
    'office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT)',
    'office_calc_crm_acceptance_transfers(id INTEGER PRIMARY KEY,crm_opportunity_id TEXT,accepted_revision TEXT,calculation_id INTEGER,office_project_id INTEGER)',
    'office_calc_work_budget_baselines(id INTEGER PRIMARY KEY,acceptance_transfer_id INTEGER,version_number INTEGER,locked_at TEXT)',
    'office_calc_work_budget_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,baseline_id INTEGER,source_line_id TEXT,cost_type TEXT,quantity INTEGER,unit_cost_cents INTEGER,budget_cents INTEGER,activity_ref TEXT,quantity_decimal TEXT,unit_cost_decimal TEXT,budget_decimal TEXT)',
] as$table)$db->exec('CREATE TABLE '.$table);
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1);INSERT INTO office_crm_opportunities VALUES(11,1,NULL,'Fixture uitvoering','EUR','open','proposal');
    INSERT INTO office_calc_crm_drafts VALUES(12,11,9001,7,NULL);INSERT INTO calculations VALUES(51,9001,NULL);INSERT INTO calculation_versions(id,calculation_id,version_no,direct_cost) VALUES(61,51,2,'502.46900000');
    INSERT INTO calculation_lines(id,version_id,code,description,unit,quantity,material_unit_cost) VALUES(501,61,'M:article','Fysiek <materiaal>','m','1.2345','2.0000');
    INSERT INTO calculation_lines(id,version_id,code,description,unit,quantity,labour_unit_cost,calc_labor_norm,calc_labor_hours,calc_labor_hourly_rate,calc_labor_driver,calc_labor_rate_code)
    VALUES(502,61,'L:norm','Montage','st','8.0000','62.5000','1.2500','10.0000','50.0000','norm','MONTAGE')");
$details=['contract'=>'office-material-price-v1','supplier_article_id'=>77,'price_id'=>88,'import_id'=>99,'article_code'=>'Code A','supplier'=>'Fictief','unit'=>'m','net_price'=>'2.0000','currency'=>'EUR'];
$db->prepare("UPDATE calculation_lines SET source_details=?,price_source_type='article',source_reference='sales:price:88',source_unit_price='2.0000',source_price_date='2026-12-10',source_supplier='Fictief' WHERE id=501")->execute([json_encode($details)]);
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=disabled');
$quotation=OfficeCalculationQuotationDraft::create($db,11,12,2,7);
$bound=$db->query('SELECT * FROM office_quotation_budget_bindings')->fetch(PDO::FETCH_ASSOC);
$cost=json_decode($bound['cost_json'],true,512,JSON_THROW_ON_ERROR);
$expect(count($cost['lines'])===2&&count($cost['execution_snapshot']['rows'])===2,'New quotation carries physical evidence separately');
$expect(OfficeCalculationQuotationDraft::create($db,11,12,2,7)===$quotation&&(int)$db->query('SELECT COUNT(*) FROM office_quotation_versions')->fetchColumn()===1,'Unchanged build creates no version');
$next=OfficeCalculationQuotationDraft::setSalePrice($db,11,$quotation,1,7,'650.00');
$expect($next===2&&$db->query('SELECT cost_json FROM office_quotation_budget_bindings WHERE quotation_version=2')->fetchColumn()===$bound['cost_json'],'Sale price copies complete immutable execution bytes');
$sha=$db->query('SELECT snapshot_sha256 FROM office_quotation_versions WHERE version=2')->fetchColumn();
$db->exec('INSERT INTO office_order_number_series VALUES(1,9001)');
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,2,1,2,?)')->execute([$quotation,$sha]);
$db->beginTransaction();$mapped=OfficeIssuedQuotationCosts::read($db,11,$quotation,2);$db->commit();
$expect($mapped[0]['execution_source']['physical_quantity']==='1.2345'&&$mapped[1]['execution_source']['labor']['hours']==='10.0000','Issued mapper retains exact execution facts');
$reference='quotation-'.$quotation.'-v2-'.$bound['cost_sha256'];
$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(1,?,?,9001,701)')->execute(['11',$reference]);
$db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(801,1,1,'2026-12-10 00:00:00')");
$insert=$db->prepare('INSERT INTO office_calc_work_budget_lines(baseline_id,source_line_id,cost_type,quantity,unit_cost_cents,budget_cents,activity_ref,quantity_decimal,unit_cost_decimal,budget_decimal) VALUES(801,?,?,?,?,?,?,?,?,?)');
foreach($mapped as$line)$insert->execute([$line['line_id'],$line['cost_type'],$line['quantity'],$line['unit_cost_cents'],$line['unit_cost_cents'],$line['activity_ref'],$line['quantity_decimal'],$line['unit_cost_decimal'],$line['budget_decimal']]);
$reader=new LockedBaselineLines($db);$baseline=$reader->forProject(701);
$expect($baseline['execution_snapshot']===$cost['execution_snapshot']&&$baseline['lines'][0]['execution']['source_row_id']==='501','Locked baseline resolves original exact binding');

require_once __DIR__.'/../src/WorkingBudget/ProjectActualsComparison.php';
require_once __DIR__.'/../src/WorkingBudget/ProjectActualsKnowledge.php';
use Brebo\Office\WorkingBudget\{ProjectActualsComparison,ProjectActualsKnowledge};
$db->exec("CREATE TABLE office_projects(id INTEGER PRIMARY KEY);
    INSERT INTO office_projects VALUES(701),(702);
    CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);
    INSERT INTO office_project_memberships VALUES(701,7,'manage'),(701,8,'read'),(702,7,'manage');
    INSERT INTO office_operator_accounts VALUES(8,1,1);
    CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT);
    INSERT INTO office_module_permissions VALUES(7,'finance','read'),(7,'ai_knowledge','read'),(7,'ai_knowledge','create'),(8,'ai_knowledge','read'),(8,'ai_knowledge','create');
    CREATE TABLE office_onsite_event_inbox(event_id TEXT PRIMARY KEY,person_id INTEGER,project_id INTEGER,zone_id INTEGER,event_kind TEXT,occurred_at_utc TEXT);
    INSERT INTO office_onsite_event_inbox VALUES
        ('i1',10,701,1,'in','2026-12-10 05:55:00'),('o1',10,701,1,'out','2026-12-10 15:12:00'),
        ('i2',11,701,1,'in','2026-12-11 06:00:00'),('o2',11,701,1,'out','2026-12-11 08:30:00'),
        ('i3',10,701,1,'in','2026-12-13 06:00:00'),('o3',10,701,1,'out','2026-12-13 08:00:00'),
        ('i4',12,702,1,'in','2026-12-11 06:00:00'),('o4',12,702,1,'out','2026-12-11 08:00:00');
    CREATE TABLE office_onsite_hours_decisions(in_event_id TEXT,out_event_id TEXT,person_id INTEGER,project_id INTEGER,work_date TEXT,reviewed_seconds INTEGER,status TEXT);
    INSERT INTO office_onsite_hours_decisions VALUES
        ('i1','o1',10,701,'2026-12-10',28800,'approved'),('i2','o2',11,701,'2026-12-11',9000,'approved'),
        ('i3','o3',10,701,'2026-12-13',7200,'approved'),('i4','o4',12,702,'2026-12-11',7200,'approved');
    CREATE TABLE office_ai_knowledge_revisions(knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,status TEXT DEFAULT 'draft',PRIMARY KEY(knowledge_id,revision))");
// The real native reader checks MariaDB's table inventory; emulate only that
// metadata query in the SQLite fixture, not the pairing/approval logic.
$db->exec("ATTACH DATABASE ':memory:' AS information_schema");
$db->exec("CREATE TABLE information_schema.tables(table_schema TEXT,table_name TEXT);
    INSERT INTO information_schema.tables VALUES('main','office_onsite_event_inbox')");
$db->sqliteCreateFunction('DATABASE',static fn():string=>'main',0);
$view=(new ProjectBudgetReadModel($db))->forAuthorizedProject(701);
$clock=\Brebo\Office\Inzet\OfficeInzetActualTime::forProject($db,'7',701,'2026-12-12');
$comparison=ProjectActualsComparison::build($view,$clock,['entries'=>1,'actual_cost_cents'=>15000,'approved_seconds'=>28800],'2026-12-12');
$expect($comparison['budget_hours']==='10.0000'&&$comparison['actual_seconds']===38820&&$comparison['approved_seconds']===37800&&$comparison['approved_entries']===2
    &&$comparison['gross_seconds']===42420&&$comparison['pause_seconds']===3600
    &&$comparison['difference_seconds']==='2820.0000'&&$comparison['budget_labor_cents']===50000
    &&$comparison['posted_labor_cents']===15000&&$comparison['posted_labor_seconds']===28800
    &&$comparison['material_consumption_quantity']===null&&!$comparison['final_performance_proven'],'Reviewed clock pairs exclude future/other project; net, norm and cost coverage remain separate');
$html=ProjectActualsComparison::render($comparison,static fn(int $c):string=>'EUR '.$c,true);
$expect(str_contains($html,'10:47:00')&&str_contains($html,'10:30:00')&&str_contains($html,'Boven totaalbudget: 2820 seconden')&&str_contains($html,'Werkelijk materiaalverbruik')&&str_contains($html,'actuals=1'),'Position and controlled knowledge link');
$empty=ProjectActualsComparison::build($view,array_replace($clock,['entries'=>0,'gross_seconds'=>0,'pause_seconds'=>0,'net_seconds'=>0,'approved_seconds'=>0,'variance_seconds'=>0,'months'=>[]]),null,'2026-12-12');
$expect($empty['approved_entries']===0&&$empty['actual_seconds']===null&&$empty['approved_seconds']===null&&$empty['difference_seconds']===null
    &&ProjectActualsComparison::knowledgeDraft($empty)===null,'Empty ledger is not zero actual productivity');
$unknown=ProjectActualsComparison::build(array_replace($view,['execution_snapshot'=>null]),$clock,null,'2026-12-12');
$expect($unknown['budget_hours']===null&&$unknown['difference_seconds']===null,'Legacy baseline does not invent hours');
$unavailable=ProjectActualsComparison::build($view,null,null,'2026-12-12');
$expect($unavailable['approved_entries']===null&&$unavailable['actual_seconds']===null&&$unavailable['difference_seconds']===null&&ProjectActualsComparison::knowledgeDraft($unavailable)===null,'Unavailable hours distinct from no bookings');
$bad=ProjectActualsComparison::build($view,$clock,['entries'=>3,'actual_cost_cents'=>20000,'approved_seconds'=>50000],'2026-12-12');
$expect($bad['posted_labor_cents']===null,'Inconsistent cost scope suppressed');
$reject(fn()=>ProjectActualsComparison::build($view,$clock,null,'2026-12-11'),'Mismatched date');
foreach(['OFFICE_TEST_AI_KNOWLEDGE_ENABLED','OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED','OFFICE_TEST_WORK_BUDGET_PANEL_ENABLED','OFFICE_ONSITE_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
$service=new ProjectActualsKnowledge($db);$session=str_repeat('a',64);$secret=str_repeat('b',64);$date='2026-12-12';
$draft=$service->prepare('7',701,$date);$csrf=ProjectActualsKnowledge::token($session,$secret,701,$draft['hash']);
$expect($draft===ProjectActualsComparison::knowledgeDraft($comparison)&&!str_contains($draft['content'],'15000')&&!str_contains($draft['content'],'Fictief')&&str_contains($draft['content'],'GEEN arbeidsnorm')&&str_contains($draft['content'],'38820 seconden')&&!str_contains($draft['content'],'37800 seconden'),'No prices or personal records copied');
$reject(fn()=>$service->prepare('8',701,$date),'Reader without finance/manage denied');
$reject(fn()=>$service->save('7',701,$date,$session,$secret,$draft['hash'],$csrf,false),'No implicit confirmation');
$reject(fn()=>$service->save('7',701,$date,str_repeat('c',64),$secret,$draft['hash'],$csrf,true),'Wrong session');
$db->exec("UPDATE office_onsite_event_inbox SET occurred_at_utc='2026-12-10 05:56:00' WHERE event_id='i1';
    UPDATE office_onsite_event_inbox SET occurred_at_utc='2026-12-10 15:13:00' WHERE event_id='o1'");
$changedClock=\Brebo\Office\Inzet\OfficeInzetActualTime::forProject($db,'7',701,$date);
$expect($changedClock['net_seconds']===$clock['net_seconds']&&$changedClock['evidence_sha256']!==$clock['evidence_sha256'],'Changed original pairs invalidate evidence even with equal totals');
$reject(fn()=>$service->save('7',701,$date,$session,$secret,$draft['hash'],$csrf,true),'Stale approved evidence');
$expect((int)$db->query('SELECT COUNT(*) FROM office_ai_knowledge_revisions')->fetchColumn()===0,'Rejected requests do not create knowledge');
$db->exec("UPDATE office_onsite_event_inbox SET occurred_at_utc='2026-12-10 05:55:00' WHERE event_id='i1';
    UPDATE office_onsite_event_inbox SET occurred_at_utc='2026-12-10 15:12:00' WHERE event_id='o1'");
$db->exec("INSERT INTO office_onsite_event_inbox VALUES('overlap',10,701,1,'in','2026-12-10 06:00:00')");
$expect($service->prepare('7',701,$date)===null,'Disputed original pair never falls back to norm hours');
$db->exec("DELETE FROM office_onsite_event_inbox WHERE event_id='overlap'");
putenv('OFFICE_ONSITE_SCHEMA_VERIFIED=disabled');
$expect($service->prepare('7',701,$date)===null,'Missing native schema gate blocks knowledge draft');
putenv('OFFICE_ONSITE_SCHEMA_VERIFIED=enabled');
$id=$service->save('7',701,$date,$session,$secret,$draft['hash'],$csrf,true);
$expect($service->save('7',701,$date,$session,$secret,$draft['hash'],$csrf,true)===$id
    &&(int)$db->query('SELECT COUNT(*) FROM office_ai_knowledge_revisions')->fetchColumn()===1,'Exact replay idempotent');
$stored=$db->query('SELECT * FROM office_ai_knowledge_revisions')->fetch(PDO::FETCH_ASSOC);
$expect($stored['status']==='draft'&&$stored['scope_id']==='701'&&$stored['content']===$draft['content']
    &&$stored['content_sha256']===hash('sha256',$draft['content'])&&$reader->forProject(701)===$baseline,'Draft only; locked baseline unchanged');
echo "OFFICE_PROJECT_ACTUALS_KNOWLEDGE=PASS\n";

