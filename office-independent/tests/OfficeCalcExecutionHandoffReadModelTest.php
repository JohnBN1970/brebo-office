<?php
declare(strict_types=1);
$fixtureDirectory=null;
if($argc>1){
    if($argc!==3||$argv[1]!=='--fixtures')throw new InvalidArgumentException('Usage: php OfficeCalcExecutionHandoffReadModelTest.php [--fixtures DIRECTORY]');
    if(!is_dir($argv[2])&&!mkdir($argv[2],0700,true))throw new RuntimeException('Cannot create execution browser fixture directory');
    $fixtureDirectory=realpath($argv[2]);
    if($fixtureDirectory===false||!is_writable($fixtureDirectory))throw new RuntimeException('Execution browser fixture directory is not writable');
}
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
require_once __DIR__.'/../src/WorkingBudget/OfficeProjectMaterialPreparation.php';
$db->exec("CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);
    CREATE TABLE office_project_wbs_nodes(id INTEGER PRIMARY KEY,project_id INTEGER,revision INTEGER,code TEXT DEFAULT 'WP',title TEXT DEFAULT 'Werkpakket');
    INSERT INTO office_operator_accounts VALUES(8,1,1),(9,0,1);
    INSERT INTO office_project_memberships VALUES(701,7,'manage'),(701,8,'read'),(701,9,'manage'),(702,7,'manage');
    INSERT INTO office_project_wbs_nodes(id,project_id,revision) VALUES(11,701,2),(12,702,1),(13,701,1)");
$preparation=new \Brebo\Office\WorkingBudget\OfficeProjectMaterialPreparation($db);
$prep=$preparation->forWorkPackage(7,701,11,2);
$expect($prep['baseline_id']===801&&$prep['material_count']===1&&$prep['materials'][0]['source_row_id']==='501'
    &&$prep['materials'][0]['physical_quantity']==='1.2345'&&$prep['materials'][0]['article_code']==='Code A'
    &&$prep['materials'][0]['cutting_basis']===null&&$prep['approved_for_execution']===false
    &&$prep['scope']==='whole_project_not_allocated_to_work_package','Authorized accepted preparation uses frozen quantities without claiming allocation or cutting approval');
$expect(!isset($prep['materials'][0]['unit_price'])&&!isset($prep['materials'][0]['price_source'])&&!isset($prep['materials'][0]['budget_cents']),'Preparation omits financial values');
$reject(fn()=>$preparation->forWorkPackage(8,701,11,2),'Read-only operator gained preparation manager rights');
$reject(fn()=>$preparation->forWorkPackage(9,701,11,2),'Inactive operator gained preparation access');
$reject(fn()=>$preparation->forWorkPackage(7,701,12,1),'Cross-project node used');
$reject(fn()=>$preparation->forWorkPackage(7,701,11,1),'Old WBS revision used');
$expect($preparation->forWorkPackage(7,702,12,1)===null,'No accepted baseline is not an invented zero budget');
echo "OFFICE_PROJECT_MATERIAL_PREPARATION=PASS\n";
$view=(new ProjectBudgetReadModel($db))->forAuthorizedProject(701);
$html=ProjectBudgetPanel::render($view);
$expect(str_contains($html,'1,2345')&&str_contains($html,'Fysiek &lt;materiaal&gt;')&&!str_contains($html,'Fysiek <materiaal>'),'Real budget panel shows exact escaped physical evidence');
$expect($view['execution_snapshot']['labor_summary']['hours']==='10.0000','Real project view receives frozen hours');
require_once __DIR__.'/../src/Project/OfficeProjectDashboardSources.php';
$budgetHours=\Brebo\Office\Project\OfficeProjectDashboardSources::budgetHours($view['execution_snapshot']);
$expect($budgetHours==='10.0000','Dashboard takes hours from the immutable accepted execution snapshot');
if($fixtureDirectory!==null){
    // Export this exact native read-model render, before the tampering checks.
    // The test shell mirrors the project's nested budget context; it is not an
    // authenticated HTTP fixture and does not replace project ACL acceptance.
    require_once __DIR__.'/../src/Intake/OfficeNavigation.php';
    putenv('OFFICE_BASE_PATH=/office-test');
    require_once __DIR__.'/../src/Project/OfficeProjectWorkspace.php';
    $workspace=\Brebo\Office\Project\OfficeProjectWorkspace::class;
    $available=array_fill_keys(['overzicht','gebouwen','werkvoorbereiding','wbs-rbs','uitvoering','werkbegroting','arbeid-inzet','inkoop','verkoop','dossier','vgm','extra-werk','planning','oplevering'],true);
    $base='/office-test/projecten/detail?id=701';
    $heading=$workspace::heading('Fictief renovatieproject','TEST-701',701,'Voorbereiding');
    $shell=static fn(string $content):string=>'<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Fictief project</title><link rel="stylesheet" href="/office-test/assets/office-project.css"></head><body class="office-project-page"><div class="office-shell"><aside class="office-sidebar"><div class="office-brand">BREBO Office</div><nav aria-label="Hoofdnavigatie"></nav></aside><main><section>'.$content.'</section></main></div></body></html>';
    $fixture=$shell($heading.$workspace::navigation($base,'werkbegroting',$available).$html);
    $fixture=\Brebo\Office\Intake\OfficeNavigation::decorate($fixture,'/office-test/projecten',['tab'=>'werkbegroting'],200,'text/html');
    $annotation="<!-- COMPANYCONTROL TEST FIXTURE: native project budget render; fictitious data; no live account or credentials. -->\n";
    if(file_put_contents($fixtureDirectory.'/project-execution.html',$annotation.$fixture)===false)throw new RuntimeException('Cannot save execution browser fixture');
    // Real dashboard renderer, fictional cent amounts, never a live financial record.
    require_once __DIR__.'/../src/Project/OfficeProjectDashboardView.php';
    $dashboard=\Brebo\Office\Project\OfficeProjectDashboardView::class;
    $position=['as_of'=>'2026-12-10','invoice_count'=>2,'mixed_count'=>0,'booked_cents'=>1240000,'net_cents'=>1024793,
        'paid_cents'=>750000,'open_cents'=>490000,'months'=>[
            ['month'=>'2026-10','booked_cents'=>350000,'paid_cents'=>150000,'open_cents'=>200000],
            ['month'=>'2026-11','booked_cents'=>800000,'paid_cents'=>500000,'open_cents'=>300000],
            ['month'=>'2026-12','booked_cents'=>1240000,'paid_cents'=>750000,'open_cents'=>490000],
        ]];
    $kpis='<div class="project-metrics project-dashboard-kpis">';
    foreach(['Opdrachtsom'=>'€ 25.000,00','Werkbegroting'=>'€ 20.000,00','Verwacht resultaat'=>'—','Geboekte kosten'=>'€ 15.247,93','Gefactureerd'=>'€ 15.000,00','Activiteiten afgerond'=>'1 / 4'] as $label=>$value) $kpis.=$dashboard::metric($label,$value);
    $kpis.='</div>';
    $hourHistory=['as_of'=>'2026-12-10','entries'=>2,'seconds'=>9000,'months'=>[
        ['period'=>'2026-11','seconds'=>5400,'cumulative_seconds'=>5400],
        ['period'=>'2026-12','seconds'=>3600,'cumulative_seconds'=>9000],
    ]];
    $planStatus=['as_of'=>'2026-12-10','counts'=>['draft'=>1,'planned'=>1,'ready'=>1,'in_progress'=>1,'done'=>1,'cancelled'=>1],
        'active'=>4,'overdue'=>1,'undated'=>1];
    foreach(['project-dashboard','project-dashboard-hours','project-dashboard-progress'] as $fixtureName){
        $over=$fixtureName==='project-dashboard-hours';
        $chart=$dashboard::chartGrid(
            $dashboard::costSummary($over?1000000:2000000,['purchase_cents'=>1024793,'manual_cents'=>0,'manual_labor_entries'=>0,'legacy_hours_entries'=>0],['cents'=>500000],1524793),
            $dashboard::hours(10800,9000,$base,$over?'2.0000':$budgetHours,$hourHistory,5400),
            $dashboard::finance($position,null,$base,null,null,null,false),
            $dashboard::progress('<p>Fictieve planning</p>',$base,$planStatus)
        );
        $page=$shell($heading.$workspace::navigation($base,'overzicht',$available)
            .$dashboard::layout($kpis,$dashboard::details($chart),'<p>01-10-2026 t/m 18-12-2026</p>','<p>Werkvoorbereiding controleren</p>',
                '<p><a href="/office-test/gebouwen?id=71">Fictief gebouw</a></p>','<p>Fictief projectteam</p>'));
        $page=\Brebo\Office\Intake\OfficeNavigation::decorate($page,'/office-test/projecten',['tab'=>'overzicht'],200,'text/html');
        if(file_put_contents($fixtureDirectory.'/'.$fixtureName.'.html',$annotation.$page)===false)throw new RuntimeException('Cannot save project dashboard fixture');
    }
    // Same production heading/navigation and count renderer, isolated fixture (not live HTTP).
    $handover=$shell($heading.$workspace::navigation($base,'oplevering',$available)
        .'<section class="project-panel project-handover-panel"><h2>Oplevering</h2>'.$workspace::handoverSummary(0,0,0,0,0).'</section>');
    $handover=\Brebo\Office\Intake\OfficeNavigation::decorate($handover,'/office-test/projecten',['tab'=>'oplevering'],200,'text/html');
    if(file_put_contents($fixtureDirectory.'/project-handover.html',$annotation.$handover)===false)throw new RuntimeException('Cannot save handover layout fixture');
    $packages=$workspace::packages([
        ['id'=>11,'project_id'=>701,'code'=>'WP-001','title'=>'Kozijnen vervangen','description'=>'Demonteren en monteren in blok A.'],
        ['id'=>12,'project_id'=>701,'code'=>'WP-002','title'=>'Afwerking','description'=>'Aansluitingen controleren.']
    ],$base,'fixture-only',true,true);
    $packagePage=$shell($heading.$workspace::navigation($base,'wbs-rbs',$available).'<section class="project-panel"><h2>Werkpakketten</h2>'.$packages.'</section>');
    $packagePage=\Brebo\Office\Intake\OfficeNavigation::decorate($packagePage,'/office-test/projecten',['tab'=>'wbs-rbs'],200,'text/html');
    if(file_put_contents($fixtureDirectory.'/project-packages.html',$annotation.$packagePage)===false)throw new RuntimeException('Cannot save package layout fixture');
    require_once __DIR__.'/../src/Project/OfficeProjectDossier.php';
    $dossier=\Brebo\Office\Project\OfficeProjectDossier::class;
    $register=$dossier::categoryNavigation(701,'dossier','werkplan').$dossier::render(701,'dossier','fixture-only',true,[
        ['id'=>31,'category'=>'werkplan','title'=>'Fictief werkplan','created_at'=>'2026-12-10 10:00:00','original_filename'=>'werkplan.txt','mime_type'=>'text/plain']
    ],'werkplan');
    $dossierPage=$shell($heading.$workspace::navigation($base,'dossier',$available).'<section class="project-panel"><h2>Dossier</h2>'.$register.'</section>');
    $dossierPage=\Brebo\Office\Intake\OfficeNavigation::decorate($dossierPage,'/office-test/projecten',['tab'=>'dossier'],200,'text/html');
    if(file_put_contents($fixtureDirectory.'/project-dossier.html',$annotation.$dossierPage)===false)throw new RuntimeException('Cannot save dossier layout fixture');
}
$db->exec("UPDATE office_quotations SET version=99,status='draft';DELETE FROM calculation_lines");
$expect($reader->forProject(701)===$baseline,'Current quotation header or deleted current source rows do not replace history');
$expect($preparation->forWorkPackage(7,701,11,2)===$prep,'Project material preparation reads immutable acceptance even after deleting current Calc rows');
// Existing release/document contracts on the same accepted-source fixture.
require_once __DIR__.'/../src/Inzet/OnSiteDeviceTokenRepository.php';
require_once __DIR__.'/../src/Inzet/OnSiteWorkPackageRepository.php';
$db->sqliteCreateFunction('UTC_TIMESTAMP',static fn():string=>'2026-12-12 00:00:00',0);
foreach([
    'office_projects(id INTEGER PRIMARY KEY)',
    'office_inzet_people(id INTEGER PRIMARY KEY,display_name TEXT,active INTEGER)',
    'office_inzet_project_team(project_id INTEGER,person_id INTEGER,role_label TEXT)',
    'office_onsite_device_tokens(token_hash TEXT,person_id INTEGER,revoked_at TEXT,expires_at TEXT)',
    'office_document_originals(id INTEGER PRIMARY KEY,sha256 TEXT,storage_provider TEXT,storage_key TEXT)',
    'office_documents(id INTEGER PRIMARY KEY,original_id INTEGER,title TEXT,original_filename TEXT,mime_type TEXT,lifecycle_status TEXT)',
    'office_document_contexts(document_id INTEGER,context_type TEXT,context_id TEXT)',
    'office_document_sources(document_id INTEGER,source_system TEXT,source_external_id TEXT)',
    'office_onsite_package_releases(project_id INTEGER,wbs_node_id INTEGER,release_revision INTEGER,wbs_revision INTEGER,instructions TEXT,released_by INTEGER,released_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(project_id,wbs_node_id,release_revision))',
    'office_onsite_package_recipients(project_id INTEGER,wbs_node_id INTEGER,release_revision INTEGER,person_id INTEGER,acknowledged_at TEXT)',
    'office_onsite_package_documents(project_id INTEGER,wbs_node_id INTEGER,release_revision INTEGER,document_id INTEGER,original_id INTEGER,category TEXT)'
] as $table)$db->exec('CREATE TABLE '.$table);
$db->exec("INSERT INTO office_projects VALUES(701),(702);
    INSERT INTO office_inzet_people VALUES(101,'Fictief A',1),(102,'Fictief B',1);
    INSERT INTO office_inzet_project_team VALUES(701,101,'monteur'),(701,102,'monteur')");
$tokenA=str_repeat('A',43);$tokenB=str_repeat('B',43);
foreach([101=>$tokenA,102=>$tokenB] as $person=>$token)$db->prepare('INSERT INTO office_onsite_device_tokens(token_hash,person_id) VALUES(?,?)')->execute([hash('sha256',$token),$person]);
foreach([1,2,3,4] as $document){
    $db->prepare("INSERT INTO office_document_originals VALUES(?,?,'office_private',?)")->execute([$document,str_repeat(dechex($document),64),'fixture/'.$document]);
    $db->prepare("INSERT INTO office_documents VALUES(?,?,?,?,'application/pdf','active')")->execute([$document,$document,'Fictieve zaaglijst '.$document,'fixture-'.$document.'.pdf']);
    $db->prepare("INSERT INTO office_document_contexts VALUES(?,'project',?)")->execute([$document,$document===4?'702':'701']);
}
$packages=new \Brebo\Office\Inzet\OnSiteWorkPackageRepository($db);
$review=['confirmed'=>true,'baseline_id'=>801,'source_row_id'=>'501','source_sha256'=>$prep['source_sha256'],
    'document_id'=>1,'document_sha256'=>str_repeat('1',64)];
$release=static fn(array $r,int $node=11,int $rev=2,int $previous=0,int $doc=1):int=>$packages->release(7,701,$node,$rev,$previous,'Controleer de vrijgegeven stuklijst.',[101],[$doc=>'instruction'],$r);
$reject(fn()=>$release(array_replace($review,['confirmed'=>false])),'Unconfirmed technical release');
$reject(fn()=>$release(array_replace($review,['source_sha256'=>str_repeat('0',64)])),'Stale accepted source');
$reject(fn()=>$release(array_replace($review,['document_sha256'=>str_repeat('0',64)])),'Changed technical attachment');
$reject(fn()=>$release(array_replace($review,['source_row_id'=>'502'])),'Labor row cannot allocate as material');
$reject(fn()=>$release(array_replace($review,['document_id'=>4,'document_sha256'=>str_repeat('4',64)]),11,2,0,4),'Foreign technical document');
$expect($release($review)===1,'Existing OnSite release records exact manually reviewed file');
$expect($reader->forProject(701)===$baseline,'Technical release never changes work budget');
$expect(count($packages->forDevice($tokenA))===1&&$packages->forDevice($tokenB)===[],'Only selected person sees technical release');
$expect($packages->authorizedDocument($tokenA,701,11,1,1)['category']==='instruction','Exact reviewed attachment downloadable');
$reject(fn()=>$packages->authorizedDocument($tokenB,701,11,1,1),'Non-recipient cannot read technical document');
$packages->acknowledge($tokenA,701,11,1);
$expect($db->query('SELECT acknowledged_at FROM office_onsite_package_recipients')->fetchColumn()!==null,'Exact technical release acknowledgement');
$reject(fn()=>$packages->release(7,701,11,2,1,'Without renewed review',[101],[1=>'instruction']),'Technical file cannot be silently republished');
$second=array_replace($review,['document_id'=>2,'document_sha256'=>str_repeat('2',64)]);
$reject(fn()=>$release($second,13,1,0,2),'One accepted material row cannot allocate to a second WBS node');
$expect($release($second,11,2,1,2)===2,'New exact technical revision on same assigned work package');
$reject(fn()=>$packages->authorizedDocument($tokenA,701,11,1,1),'Superseded technical revision no longer downloadable');
$db->exec('UPDATE office_documents SET original_id=3 WHERE id=2');
$expect($packages->forDevice($tokenA)===[],'Changed technical document hides entire package');
$reject(fn()=>$packages->acknowledge($tokenA,701,11,2),'Changed original cannot be acknowledged');
$db->exec('UPDATE office_documents SET original_id=2 WHERE id=2');
$db->exec("INSERT INTO office_document_contexts VALUES(2,'personnel','101')");
$expect($packages->forDevice($tokenA)===[],'Additional private context hides technical package');
$db->exec("DELETE FROM office_document_contexts WHERE document_id=2 AND context_type='personnel'");
$db->exec("INSERT INTO office_calc_work_budget_baselines VALUES(802,1,2,'2026-12-12 00:00:00')");
$expect($packages->forDevice($tokenA)===[],'New baseline requires renewed technical review');
$reject(fn()=>$packages->authorizedDocument($tokenA,701,11,2,2),'Stale baseline technical download denied');
$db->exec('DELETE FROM office_calc_work_budget_baselines WHERE id=802');
$expect(count($packages->forDevice($tokenA))===1&&$reader->forProject(701)===$baseline,'Reconciled exact source restores visibility without modifying budget');
$expect($packages->release(7,701,11,2,2,'',[],[2=>'instruction'])===3&&$packages->forDevice($tokenA)===[],'Withdrawal allowed without re-review');
$expect((int)$db->query("SELECT COUNT(*) FROM office_document_sources WHERE source_system='office_cutting_review_v1'")->fetchColumn()===2,'Immutable review provenance, rejected writes leave no receipt');
echo "OFFICE_ONSITE_TECHNICAL_DOCUMENT_RELEASE=PASS\n";
$db->prepare('UPDATE office_calc_crm_acceptance_transfers SET accepted_revision=?')->execute(['quotation-'.$quotation.'-v2-'.str_repeat('a',64)]);
$reject(fn()=>$reader->forProject(701),'Accepted hash mismatch blocks');
$db->prepare('UPDATE office_calc_crm_acceptance_transfers SET accepted_revision=?')->execute([$reference]);
$changed=$cost;$changed['execution_snapshot']['rows'][0]['price_source']['price_id']='900';$encoded=json_encode($changed,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=?,cost_sha256=? WHERE quotation_version=2')->execute([$encoded,hash('sha256',$encoded)]);
$reject(fn()=>$reader->forProject(701),'Rehashed cost metadata cannot change accepted historical source');
$db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=?,cost_sha256=? WHERE quotation_version=2')->execute([$bound['cost_json'],$bound['cost_sha256']]);
$db->exec("UPDATE office_calc_work_budget_lines SET quantity_decimal='1.2344' WHERE source_line_id='501-material'");
$reject(fn()=>$reader->forProject(701),'Baseline decimal mismatch blocks');
$db->exec("UPDATE office_calc_work_budget_lines SET quantity_decimal='1.2345' WHERE source_line_id='501-material'");
$without=$cost;unset($without['execution_snapshot']);$json=json_encode($without,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$hash=hash('sha256',$json);
$db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=?,cost_sha256=? WHERE quotation_version=2')->execute([$json,$hash]);
$db->prepare('UPDATE office_calc_crm_acceptance_transfers SET accepted_revision=?')->execute(['quotation-'.$quotation.'-v2-'.$hash]);
$reject(fn()=>$reader->forProject(701),'New snapshot marker prevents silent missing metadata fallback');
$oldQuote=json_decode($db->query('SELECT snapshot_json FROM office_quotation_versions WHERE version=2')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);unset($oldQuote['execution_snapshot_schema']);
$json=json_encode($oldQuote,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$hash=hash('sha256',$json);
$db->prepare('UPDATE office_quotation_versions SET snapshot_json=?,snapshot_sha256=? WHERE version=2')->execute([$json,$hash]);
$db->prepare('UPDATE office_order_quotation_numbers SET snapshot_sha256=?')->execute([$hash]);
$legacy=$reader->forProject(701);
$expect($legacy['execution_snapshot']===null&&$legacy['lines'][0]['execution']===null&&$legacy['lines'][0]['quantity_decimal']==='1.2345','Historical cost without execution remains financially exact and explicitly unknown');
echo "OFFICE_CALC_EXECUTION_HANDOFF_READ_MODEL=PASS\n";
