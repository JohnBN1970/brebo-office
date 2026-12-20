<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftComparison.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcApprovedRecipeLibrary.php';
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceKnowledge.php';
require_once __DIR__.'/../src/Maintenance/OfficeMaintenanceView.php';
require_once __DIR__.'/../src/Quotation/OfficeCalculationQuotationDraft.php';
use Brebo\Office\Calculation\{OfficeCalcApprovedRecipeLibrary,OfficeCalcApprovedReferenceReader,OfficeCalcDraftComparison,OfficeCalcDraftCollaboration};
use Brebo\Office\Quotation\OfficeCalculationQuotationDraft;
use Brebo\Office\Crm\OfficeOrderNumbers;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT,relation_id INTEGER,contact_id INTEGER,title TEXT,currency TEXT)',
    'office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER)',
    'calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT)',
    'calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT,general_cost_pct TEXT,risk_pct TEXT,profit_pct TEXT,commercial_adjustment TEXT,sales_price TEXT)',
    'calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,source_details TEXT)',
    'office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT)',
    'office_quotations(id INTEGER PRIMARY KEY AUTOINCREMENT,relation_id INTEGER,opportunity_id INTEGER,contact_id INTEGER,calculation_id INTEGER,calculation_version INTEGER,quotation_type TEXT,title TEXT,status TEXT,currency TEXT,version INTEGER,created_by INTEGER,amount_ex_vat_cents INTEGER DEFAULT 0,updated_at TEXT,approved_by INTEGER,approved_at TEXT)',
    'office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT,created_by INTEGER,PRIMARY KEY(quotation_id,version))',
    'office_quotation_budget_bindings(quotation_id INTEGER,quotation_version INTEGER,opportunity_id INTEGER,draft_id INTEGER,calculation_version INTEGER,cost_json TEXT,cost_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version))',
    'office_order_number_series(id INTEGER PRIMARY KEY,calculation_id INTEGER)',
    'office_order_quotation_numbers(quotation_id INTEGER,quotation_version INTEGER,series_id INTEGER,offer_revision INTEGER,calculation_version INTEGER,snapshot_sha256 TEXT,PRIMARY KEY(quotation_id,quotation_version))',
    'office_projects(id INTEGER PRIMARY KEY,code TEXT,title TEXT)',
    'office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
    'office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER)',
    'office_project_buildings(project_id INTEGER,building_id INTEGER)',
    'office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT)',
    'office_ai_knowledge_revisions(knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,authored_at TEXT,status TEXT DEFAULT \'draft\',approved_by TEXT,approved_at TEXT,PRIMARY KEY(knowledge_id,revision))',
    'office_ai_knowledge_withdrawals(knowledge_id TEXT,revision INTEGER,actor_id TEXT,reason TEXT,withdrawn_at TEXT,withdrawn_by TEXT,withdrawal_reason TEXT,PRIMARY KEY(knowledge_id,revision))',
    'office_calc_crm_acceptance_transfers(id INTEGER PRIMARY KEY,office_project_id INTEGER,crm_opportunity_id INTEGER UNIQUE,calculation_id INTEGER,accepted_revision TEXT NOT NULL)',
    'office_deal_accepted_quotation_basis(transfer_id INTEGER PRIMARY KEY,quotation_id INTEGER,quotation_version INTEGER,calculation_id INTEGER,calculation_version INTEGER,accepted_sale_cents INTEGER,currency TEXT)',
] as $table) $db->exec('CREATE TABLE '.$table);
foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED',
    'OFFICE_QUOTATIONS_SCHEMA_VERIFIED','OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_CALC_CRM_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED=disabled');
putenv('OFFICE_TEST_AI_KNOWLEDGE_ENABLED=enabled');
putenv('OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED=enabled');
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Target owner',1,1),(8,'Reference owner',1,1),(9,'Independent reviewer',1,1),(10,'Outsider',1,1),(11,'Inactive',0,1),(12,'MJOP author',1,0);
    INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open',1,NULL,'Actuele calculatie','EUR'),(12,1,'proposal','open',1,NULL,'Referentie <script>alert(1)</script>','EUR'),(13,1,'proposal','open',2,NULL,'Verborgen dossier','EUR'),(14,1,'proposal','open',1,NULL,'Gegund referentieproject','EUR');
    INSERT INTO office_calc_crm_drafts VALUES(1,11,1,NULL,7,101),(2,12,1,NULL,8,102),(3,13,1,NULL,10,103),(4,14,1,NULL,8,104);
    INSERT INTO office_calc_crm_draft_collaborators VALUES(2,7,8),(2,9,8),(3,9,10),(4,9,8);
    INSERT INTO calculations VALUES(501,NULL,101,'draft'),(502,NULL,102,'draft'),(503,NULL,103,'draft'),(504,NULL,104,'draft');
    INSERT INTO calculation_versions VALUES(601,501,1,'draft','1657.50000000','10','5','20','0',NULL),(602,502,1,'draft','1264.00000000','10','5','20','0',NULL),(603,503,1,'draft','1264.00000000','10','5','20','0',NULL),(604,504,1,'draft','1264.00000000','10','5','20','0',NULL);
    INSERT INTO office_order_number_series VALUES(2,102),(3,103),(4,104)");
$article=json_encode(['contract'=>'office-material-price-v1','supplier_article_id'=>41,'price_id'=>100],JSON_THROW_ON_ERROR);
$insert=$db->prepare('INSERT INTO calculation_lines VALUES(?,?,1,\'item\',?,\'Kozijnen\',\'st\',?,?,?,?,?,?,?,?,?,?)');
$insert->execute([701,601,'M:local-current','17','82.5','2.1','3.2','4.3','5.4','1.5','25.5','55',$article]);
foreach ([2,3,4] as $source) $insert->execute([700+$source,600+$source,'M:local-reference','16','65','2','3','4','5','1.25','20','52',$article]);
// An exact approved reference with versioned recipe metadata. Historical amounts remain unchanged.
$libraryMetadata=['instance_id'=>'fixture','name'=>'FICTIEF herbruikbaar recept',
    'source'=>['id'=>991,'building_id'=>88,'housing_type_id'=>17,'revision'=>3,'quantity'=>'16','unit'=>'st'],
    'input'=>['recipe_instance_id'=>'fixture','recipe_name'=>'FICTIEF herbruikbaar recept','recipe_quantity'=>'16','width_m'=>'','height_m'=>'',
        'lines'=>[['key'=>'cost','description'=>'FICTIEF kozijn','cost_type'=>'material','unit'=>'st','basis'=>'source','parent_line_key'=>null,'factor'=>'1.0000','unit_cost'=>'2.0000','cost_components'=>['labor'=>'65.0000','material'=>'2.0000','equipment'=>'3.0000','subcontract'=>'4.0000','other'=>'5.0000'],'norm_source'=>'FICTIEF norm revisie 3','rate_code'=>'','loss_pct'=>'0','package_size'=>'0','price_basis'=>'consumption_unit','manual_quantity'=>'','supplier_article_id'=>'41','price_id'=>'100']]],
    'price_snapshots'=>[],'rate_snapshots'=>[],'reviewed_by'=>8,'reviewed_at'=>'2026-12-11T00:00:00Z'];
$libraryMetadata['snapshot_hash']=hash('sha256',json_encode($libraryMetadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$libraryDetails=json_decode($article,true,64,JSON_THROW_ON_ERROR);
$libraryDetails['_office_recipe_v1']=$libraryMetadata;
$db->prepare("UPDATE calculation_lines SET code='M:rcp-fixture-cost',source_details=? WHERE id=704")->execute([json_encode($libraryDetails,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
// Separate normal single-component reference; remains inaccessible to actor 7 until the explicit grant test.
$normalMetadata=$libraryMetadata;unset($normalMetadata['snapshot_hash']);$normalMetadata['reviewed_by']=10;
$normalMetadata['input']['lines'][0]['unit_cost']='79.0000';unset($normalMetadata['input']['lines'][0]['cost_components']);
$normalMetadata['snapshot_hash']=hash('sha256',json_encode($normalMetadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$normalDetails=$libraryDetails;$normalDetails['_office_recipe_v1']=$normalMetadata;
$db->prepare("UPDATE calculation_lines SET code='M:rcp-fixture-cost',labour_unit_cost='0',material_unit_cost='79',equipment_unit_cost='0',subcontracting_unit_cost='0',other_unit_cost='0',calc_labor_norm=NULL,calc_labor_hours=NULL,calc_labor_hourly_rate=NULL,source_details=? WHERE id=703")->execute([json_encode($normalDetails,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
// A second independent recipe in the same historical housing type, forming a full typed reference group.
$secondMeta=$normalMetadata;unset($secondMeta['snapshot_hash']);
$secondMeta['instance_id']='paint';$secondMeta['name']='FICTIEF schilderwerk';
$secondMeta['source']['id']=992;$secondMeta['source']['quantity']='32';$secondMeta['source']['unit']='m²';
$secondMeta['input']['recipe_instance_id']='paint';$secondMeta['input']['recipe_name']='FICTIEF schilderwerk';$secondMeta['input']['recipe_quantity']='32';
$secondMeta['input']['lines'][0]=array_replace($secondMeta['input']['lines'][0],['description'=>'Schilderwerk','unit'=>'m²','basis'=>'area_m2','factor'=>'1.0000','unit_cost'=>'5.0000','supplier_article_id'=>'','price_id'=>'']);
$secondMeta['snapshot_hash']=hash('sha256',json_encode($secondMeta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$secondDetails=json_encode(['_office_recipe_v1'=>$secondMeta],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$db->prepare("INSERT INTO calculation_lines VALUES(705,603,2,'item','M:rcp-paint-cost','Schilderwerk','m²','32','0','5','0','0','0',NULL,NULL,NULL,?)")->execute([$secondDetails]);
$db->exec("UPDATE calculation_versions SET direct_cost='1424.00000000' WHERE id=603");
$audit=new OfficeCalcDraftCollaboration($db);
$quotes=[];$events=[];
foreach ([2=>8,3=>10,4=>8] as $source=>$owner) {
    $quotes[$source]=OfficeCalculationQuotationDraft::create($db,10+$source,$source,1,$owner);
    $state=$audit->state($source);$db->beginTransaction();$audit->record($source,$owner,'revision_saved','Bron voor offerte',$state,$state);$db->commit();$events[$source]=(int)$db->lastInsertId();
    OfficeCalculationQuotationDraft::approve($db,10+$source,$quotes[$source],1,9);
    $db->beginTransaction();OfficeOrderNumbers::reserveQuotation($db,$quotes[$source],1,10+$source);$db->commit();
}
$db->exec("INSERT INTO office_projects VALUES(901,'P-901','Fictief project');INSERT INTO office_project_memberships VALUES(901,7,'read'),(901,12,'manage');
    INSERT INTO office_buildings VALUES(1,'Fictief gebouw','','','',1);INSERT INTO office_project_buildings VALUES(901,1);
    INSERT INTO office_module_permissions VALUES(12,'ai_knowledge','read'),(12,'ai_knowledge','create');
    UPDATE office_calc_crm_drafts SET project_id=901 WHERE id=4;
    UPDATE office_crm_opportunities SET stage='won',status='closed' WHERE id=14");
$q2=$quotes[2];$q3=$quotes[3];$q4=$quotes[4];
$acceptedHash=$db->query('SELECT cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_id='.$q4.' AND quotation_version=1')->fetchColumn();
$acceptedRevision='quotation-'.$q4.'-v1-'.$acceptedHash;
$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(1,901,14,104,?)')->execute([$acceptedRevision]);
$db->prepare("INSERT INTO office_deal_accepted_quotation_basis SELECT 1,id,version,calculation_id,calculation_version,amount_ex_vat_cents,currency FROM office_quotations WHERE id=?")->execute([$q4]);
$db->prepare("UPDATE office_quotations SET status='accepted' WHERE id=?")->execute([$q4]);
putenv('OFFICE_DEAL_ACCEPTED_QUOTATION_BASIS_SCHEMA_VERIFIED=enabled');

$db->exec("UPDATE calculation_lines SET quantity='19',calc_labor_hours='23.75' WHERE id=702;
    UPDATE calculation_versions SET direct_cost='1501.00000000' WHERE id=602;
    UPDATE office_quotations SET status='draft',approved_by=NULL,approved_at=NULL WHERE id=$q2");
OfficeCalculationQuotationDraft::create($db,12,2,1,8);
$expect=static function(bool $ok,string $why):void { if (!$ok) throw new RuntimeException($why); };
$reject=static function(callable $fn,string $why)use($expect):void {$failed=false;try{$fn();}catch(DomainException){$failed=true;}$expect($failed,$why);};
$rights=static fn(PDO $db,int $actor,int $deal):bool=>$deal===11;
$comparison=new OfficeCalcDraftComparison($db);
$read=static fn(string $from,int $actor=7)=>$comparison->read(1,$actor,$rights,$from,'current');
$reference='approved:'.$q2.':1';
$before=$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC);
$model=$read($reference);
$expect($model['from']['state']['lines'][0]['quantity']==='16','Exact historical source quantity is recovered after the canonical source changed to nineteen');
$expect($model['from']['state']['version']['direct_cost']==='1264.00000000','Approved historical total remains exact');
$expect($model['from']['reference']['approval']==='Eerder goedgekeurd; exacte offerteversie uitgegeven','Historical issue proves approval without borrowing the newer draft status');
$expect(str_contains($model['from']['reference']['evidence'],'registratie #'.$events[2]),'Exact matching audit evidence is identified');
$expect($model['counts']===['added'=>0,'removed'=>0,'changed'=>1,'unchanged'=>0],'Unique catalog business identity matches across unrelated canonical row IDs and codes');
$expect($model['unit_summary'][0]['before']['quantity']==='16.00000000'&&$model['unit_summary'][0]['after']['quantity']==='17.00000000','Regel quantities compare separately by exact unit');
$expect($model['unit_summary'][0]['before']['hours']==='20.00000000'&&$model['unit_summary'][0]['after']['hours']==='25.50000000','Captured source hours are available for both calculations');
$expect($model['unit_summary'][0]['before']['component_average']['labor']==='65.00000000'&&$model['unit_summary'][0]['after']['component_average']['labor']==='82.50000000','Five exact unit-component averages support useful reference comparison');
$expect(!array_key_exists('headings',$model['from']['state'])&&!isset($model['from']['state']['version']['status']),'Unbound heading links and canonical approval status are never backfilled');
$expect($model['from']['state']['version']['general_cost_pct']==='10.00000000','Commercial defaults come from the approved immutable snapshot');
$expect($before===$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC),'Comparison never changes quotation snapshots');
$options=array_column($model['references']['options'],'selector');
$expect(in_array('approved:'.$q4.':1',$options,true)&&!in_array('approved:'.$q3.':1',$options,true),'Only independently authorized project/source references are listed');
$expect($model['references']['count']===2,'Newer unapproved draft version is not a candidate');
$filtered=$comparison->read(1,7,$rights,$reference,'current',1,1,'O-000002-01');
$expect($filtered['references']['count']===1&&$filtered['references']['options'][0]['selector']===$reference,'Exact issued number finds the authorized reference');
$filtered=$comparison->read(1,7,$rights,$reference,'current',1,1,'Verborgen dossier');
$expect($filtered['references']['count']===0,'Search cannot reveal another operator\'s dossier');
$project=$read('approved:'.$q4.':1');
$expect($project['from']['reference']['project_id']===901&&str_starts_with($project['from']['reference']['evidence'],'Bestaande bronregels'),'Read project membership authorizes verified transferred source; unchanged rows prove exact source without inventing an audit');
$projectReader=new OfficeCalcApprovedReferenceReader($db);
$projectSources=$projectReader->projectOptions(901,7);
$projectSelectors=array_column($projectSources['options'],'selector');
$expect($projectSources['count']===1&&$projectSelectors===['approved:'.$q4.':1'],
    'Project source list contains only exact approved quotations transferred to this project.');
$projectPoint=$projectReader->readForProject(901,7,'approved:'.$q4.':1');
$expect($projectPoint['verified']===true&&$projectPoint['reference']['project_id']===901
    &&$projectPoint['reference']['currency']==='EUR'&&$projectPoint['reference']['source_hash']===$project['from']['reference']['source_hash'],
    'Project-scoped read returns the same exact verified quotation source and immutable hash.');
$projectLibrary=OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($projectPoint);
$expect($projectLibrary['unavailable_count']===0&&count($projectLibrary['recipes'])===1
    &&$projectLibrary['recipes'][0]['name']==='FICTIEF herbruikbaar recept'
    &&$projectLibrary['recipes'][0]['source_unit']==='st',
    'Existing recipe parser reconstructs the approved source recipe without a target calculation draft.');
$calcKnowledge=new \Brebo\Office\Maintenance\OfficeMaintenanceKnowledge($db);
$calcRecipe=$projectLibrary['recipes'][0];
$beforeQuote=$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC);
$calcEvidenceId=$calcKnowledge->createCalcRecipeEvidence(12,1,901,'construction','approved:'.$q4.':1','fixture',
    $calcRecipe['recipe_snapshot_hash'],$calcRecipe['reference_source_hash']);
$calcEvidenceRow=$db->query("SELECT status,content,source_reference,content_sha256 FROM office_ai_knowledge_revisions WHERE knowledge_id='".$calcEvidenceId."'")->fetch(PDO::FETCH_ASSOC);
$calcEvidence=json_decode($calcEvidenceRow['content'],true,64,JSON_THROW_ON_ERROR);
$expect($calcEvidenceRow['status']==='draft'&&$calcEvidence['schema']==='mjop_calc_recipe_evidence_v1'
    &&$calcEvidence['source_type']==='approved_calc_recipe'&&$calcEvidence['project_id']===901
    &&$calcEvidence['recipe_snapshot_sha256']===$calcRecipe['recipe_snapshot_hash']
    &&$calcEvidence['quotation_source_sha256']===$calcRecipe['reference_source_hash']
    &&!str_contains($calcEvidenceRow['content'],'historical_direct_cost')
    &&!str_contains($calcEvidenceRow['content'],'unit_cost')
    &&!str_contains($calcEvidenceRow['content'],'quantity'),
    'MJOP stores only exact approved recipe norms/structure; historical quantities and prices are excluded.');
$expect($beforeQuote===$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC),
    'Creating Calc knowledge evidence never mutates quotation snapshots.');
$db->exec("UPDATE office_ai_knowledge_revisions SET status='approved',approved_by='9',approved_at='2026-12-19' WHERE knowledge_id='".$calcEvidenceId."'");
$calcCatalogue=$calcKnowledge->catalogue(12,1,901,'construction');
$calcCatalogueRows=array_values(array_filter($calcCatalogue,static fn(array $row):bool=>$row['id']===$calcEvidenceId));
$expect(count($calcCatalogueRows)===1&&isset($calcCatalogueRows[0]['calc_recipe_evidence'])
    &&!isset($calcCatalogueRows[0]['suggestion']),
    'Approved Calc recipe evidence is visible as knowledge, never as an MJOP advice suggestion.');
$calcKnowledgeToken=$calcEvidenceId.':1:'.hash('sha256',$calcEvidenceRow['content']);
$calcWorkspace=$calcKnowledge->workspace(12,1,['knowledge_project'=>'901','knowledge_domain'=>'construction',
    'calc_browse'=>'1','calc_reference'=>'approved:'.$q4.':1','calc_recipe'=>'fixture','knowledge_source'=>$calcKnowledgeToken]);
$expect(($calcWorkspace['calc_reference_data']['selector']??null)==='approved:'.$q4.':1'
    &&($calcWorkspace['calc_selected']['recipe']['instance_id']??null)==='fixture'
    &&($calcWorkspace['selected']['id']??null)===$calcEvidenceId,
    'MJOP workspace can browse, resolve and reopen exact approved Calc recipe evidence by knowledge revision/hash.');
$calcWorkspaceJson=json_encode($calcWorkspace,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
$expect(str_contains($calcWorkspaceJson,'norm_source')&&!str_contains($calcWorkspaceJson,'historical_direct_cost')
    &&!str_contains($calcWorkspaceJson,'unit_costs')&&!str_contains($calcWorkspaceJson,'effective_quantity'),
    'MJOP workspace JSON exposes only norm structure, never historical Calc quantities or cost components.');

$viewMethod=new ReflectionMethod(\Brebo\Office\Maintenance\OfficeMaintenanceView::class,'knowledgeWorkspace');
$viewMethod->setAccessible(true);
$viewHtml=$viewMethod->invoke(null,['knowledge_workspace'=>$calcWorkspace,'building'=>['id'=>1],
    'scenario_id'=>'basis','revision'=>1,'csrf'=>'ci-csrf','tab'=>'inspection','scope'=>[],'edit'=>'']);
$expect(str_contains($viewHtml,'Goedgekeurde calculatierecepten als kennisbron')
    &&str_contains($viewHtml,'Calc-recept als kennisconcept opslaan')
    &&str_contains($viewHtml,'Normbron')&&!str_contains($viewHtml,'historical_direct_cost')
    &&!str_contains($viewHtml,'1264.00000000'),
    'MJOP UI exposes approved Calc norm evidence but never historical quotation totals.');

// Synthetic copies of the exact source on one project and shared title exercise real 25-row pagination.
// The transaction is rolled back so the following source-revocation and quotation tests remain unchanged.
$db->beginTransaction();
try{
    $originalQuote=$db->query('SELECT * FROM office_quotation_versions WHERE quotation_id='.$q4.' AND version=1')->fetch(PDO::FETCH_ASSOC);
    $originalCost=$db->query('SELECT * FROM office_quotation_budget_bindings WHERE quotation_id='.$q4.' AND quotation_version=1')->fetch(PDO::FETCH_ASSOC);
    for($i=1001;$i<=1025;$i++){
        // Each candidate belongs to a distinct accepted deal/transfer, preserving the real unique Deal rule.
        $db->prepare("INSERT INTO office_crm_opportunities SELECT ?,revision,stage,status,relation_id,contact_id,title,currency FROM office_crm_opportunities WHERE id=14")->execute([$i]);
        $db->prepare("INSERT INTO office_calc_crm_drafts SELECT ?,?,crm_revision,project_id,created_by,? FROM office_calc_crm_drafts WHERE id=4")->execute([$i,$i,$i]);
        $db->prepare("INSERT INTO calculations VALUES(?,901,?,'draft')")->execute([$i,$i]);
        $db->prepare("INSERT INTO calculation_versions SELECT ?,?,version_no,status,direct_cost,general_cost_pct,risk_pct,profit_pct,commercial_adjustment,sales_price FROM calculation_versions WHERE id=604")->execute([$i,$i]);
        $db->prepare("INSERT INTO office_quotations SELECT ?,relation_id,?,contact_id,?,calculation_version,quotation_type,title,'accepted',currency,version,created_by,amount_ex_vat_cents,updated_at,9,approved_at FROM office_quotations WHERE id=?")->execute([$i,$i,$i,$q4]);
        $snapshot=json_decode($originalQuote['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
        $snapshot['source']['deal_id']=$i;$snapshot['source']['draft_id']=$i;
        $cost=json_decode($originalCost['cost_json'],true,64,JSON_THROW_ON_ERROR);
        $cost['native_calculation_id']=$i;$cost['native_version_id']=$i;
        $snapshotJson=json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $costJson=json_encode($cost,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $snapshotHash=hash('sha256',$snapshotJson);$costHash=hash('sha256',$costJson);
        $db->prepare('INSERT INTO office_quotation_versions VALUES(?,1,?,?,8)')->execute([$i,$snapshotJson,$snapshotHash]);
        $db->prepare('INSERT INTO office_quotation_budget_bindings VALUES(?,1,?,?,1,?,?)')->execute([$i,$i,$i,$costJson,$costHash]);
        $db->prepare('INSERT INTO office_order_number_series VALUES(?,?)')->execute([$i,$i]);
        $db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,1,?,1,1,?)')->execute([$i,$i,$snapshotHash]);
        $db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(?,901,?,?,?)')->execute([$i,$i,$i,'quotation-'.$i.'-v1-'.$costHash]);
        $db->prepare("INSERT INTO office_deal_accepted_quotation_basis SELECT ?,id,version,calculation_id,calculation_version,amount_ex_vat_cents,currency FROM office_quotations WHERE id=?")->execute([$i,$i]);
    }
    $browse=['knowledge_project'=>'901','knowledge_domain'=>'construction','calc_browse'=>'1','calc_search'=>'Gegund referentieproject'];
    $first=$calcKnowledge->workspace(12,1,$browse);
    $last=$calcKnowledge->workspace(12,1,$browse+['calc_page'=>'2']);
    $expect($first['calc_sources']['page']===1&&$first['calc_sources']['pages']===2&&$first['calc_sources']['count']===26
        &&count($first['calc_sources']['options'])===25&&$last['calc_sources']['page']===2
        &&array_column($last['calc_sources']['options'],'selector')===['approved:'.$q4.':1'],
        'MJOP exposes every matching project quotation across real source pages.');
    $ctx=['building'=>['id'=>1],'scenario_id'=>'basis','revision'=>1,'csrf'=>'ci-csrf','tab'=>'inspection',
        'plan'=>['scope'=>['year_from'=>2026,'year_to'=>2030]],'edit'=>'fixture','part'=>'p1'];
    $firstHtml=$viewMethod->invoke(null,$ctx+['knowledge_workspace'=>$first]);
    $lastHtml=$viewMethod->invoke(null,$ctx+['knowledge_workspace'=>$last]);
    $expect(str_contains($firstHtml,'Pagina 1 van 2')&&str_contains($firstHtml,'Volgende pagina')
        &&str_contains($firstHtml,'calc_page=2')&&!str_contains($firstHtml,'Vorige pagina')
        &&str_contains($lastHtml,'Pagina 2 van 2')&&str_contains($lastHtml,'Vorige pagina')
        &&!str_contains($lastHtml,'Volgende pagina')&&str_contains($lastHtml,'value="approved:'.$q4.':1"'),
        'Page navigation reaches the older selectable exact quotation.');
    $expect(str_contains($lastHtml,'name="calc_page" value="2"')&&str_contains($lastHtml,'name="building_id" value="1"')
        &&str_contains($lastHtml,'calc_search=Gegund+referentieproject')&&str_contains($lastHtml,'edit=fixture'),
        'Selection retains the page, project, search and building context.');
    $opened=$calcKnowledge->workspace(12,1,$browse+['calc_page'=>'2','calc_reference'=>'approved:'.$q4.':1','calc_recipe'=>'fixture']);
    $expect(($opened['calc_selected']['recipe']['instance_id']??null)==='fixture'&&$opened['calc_sources']['page']===2,
        'An older exact approved reference remains selectable and independently verified.');
    foreach(['0','-1','1.5','01','100001', ['2']] as $invalidPage)
        $reject(fn()=>$calcKnowledge->workspace(12,1,$browse+['calc_page'=>$invalidPage]),'Invalid source page rejected');
}finally{$db->rollBack();}

$reject(fn()=>$calcKnowledge->createCalcRecipeEvidence(7,1,901,'construction','approved:'.$q4.':1','fixture',
    $calcRecipe['recipe_snapshot_hash'],$calcRecipe['reference_source_hash']),
    'Project read access alone cannot create Calc knowledge evidence without project manage and knowledge-create permission.');
$transfer=$db->query('SELECT * FROM office_calc_crm_acceptance_transfers WHERE office_project_id=901')->fetch(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM office_calc_crm_acceptance_transfers WHERE office_project_id=901");
$revokedCatalogue=$calcKnowledge->catalogue(12,1,901,'construction');
$expect(array_values(array_filter($revokedCatalogue,static fn(array $row):bool=>$row['id']===$calcEvidenceId))===[],
    'Approved Calc knowledge evidence is hidden immediately when its exact project acceptance transfer is revoked.');
$reject(fn()=>$projectReader->readForProject(901,12,'approved:'.$q4.':1'),
    'Revoked project acceptance transfer blocks later source reads.');
$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(?,?,?,?,?)')
    ->execute(array_values($transfer));
$restoredCatalogue=$calcKnowledge->catalogue(12,1,901,'construction');
$expect(count(array_filter($restoredCatalogue,static fn(array $row):bool=>$row['id']===$calcEvidenceId))===1,
    'Restoring the exact verified transfer restores the historical evidence without changing it.');
$sharedAccess=new \Brebo\Office\Documents\OfficeAiKnowledgeAccess($db);
$sharedValidator=new \Brebo\Office\Documents\OfficeAiKnowledgeSourceValidator($db,$db);
$sharedStore=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($db,Closure::fromCallable($sharedAccess),Closure::fromCallable($sharedValidator));
$sharedHistory=$sharedStore->history('12','project','901',$calcEvidenceId);
$sharedContext=$sharedStore->approvedSelected('12','project','901','construction',[$calcEvidenceId]);
$expect(count($sharedHistory)===1&&count($sharedContext)===1,
    'Shared knowledge history and AI context expose an approved Calc evidence source while its transfer is valid.');
$db->prepare('UPDATE office_calc_crm_acceptance_transfers SET accepted_revision=? WHERE id=1')->execute(['quotation-'.$q4.'-v1-'.str_repeat('f',64)]);
$expect($projectReader->projectOptions(901,12)['count']===0&&$sharedStore->history('12','project','901',$calcEvidenceId)===[],
    'An altered acceptance binding never exposes project sources or previously approved knowledge.');
$reject(fn()=>$projectReader->readForProject(901,12,'approved:'.$q4.':1'),'Invalid acceptance binding fails closed.');
$db->prepare('UPDATE office_calc_crm_acceptance_transfers SET accepted_revision=? WHERE id=1')->execute([$acceptedRevision]);
$db->exec('UPDATE office_deal_accepted_quotation_basis SET quotation_version=2 WHERE transfer_id=1');
$expect($projectReader->projectOptions(901,12)['count']===0,'Verified commercial basis must identify the same accepted source.');
$db->exec('UPDATE office_deal_accepted_quotation_basis SET quotation_version=1 WHERE transfer_id=1');
$expect($projectReader->projectOptions(901,12)['count']===1,'Only restored matching acceptance and commercial basis are usable.');

$db->exec("DELETE FROM office_calc_crm_acceptance_transfers WHERE office_project_id=901");
$expect($sharedStore->history('12','project','901',$calcEvidenceId)===[],
    'Shared knowledge history hides revoked Calc evidence before rendering its full content.');
$expect($sharedStore->catalogue('12','project','901','construction')===[],
    'Shared knowledge catalogue hides revoked Calc evidence.');
$selectionRejected=false;
try{$sharedStore->approvedSelected('12','project','901','construction',[$calcEvidenceId]);}
catch(RuntimeException $error){$selectionRejected=$error->getMessage()==='knowledge_selection_unavailable';}
$expect($selectionRejected,'AI knowledge context cannot select revoked Calc evidence.');
// The first raw catalogue page contains revoked evidence; valid later entries must remain reachable.
$hiddenId=str_repeat('0',32);
$db->prepare("INSERT INTO office_ai_knowledge_revisions SELECT ?,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by,authored_at,status,approved_by,approved_at FROM office_ai_knowledge_revisions WHERE knowledge_id=?")->execute([$hiddenId,$calcEvidenceId]);
$genericIds=[];
$genericInsert=$db->prepare("INSERT INTO office_ai_knowledge_revisions (knowledge_id,revision,scope_type,scope_id,domain_code,title,content,source_reference,content_sha256,authored_by,authored_at,status,approved_by,approved_at) VALUES (?,1,'project','901','construction','CI knowledge',?,'CI source',?,'8','2026-12-19','approved','9','2026-12-19')");
for($i=1;$i<=100;$i++){
    $genericId=str_repeat('a',24).sprintf('%08x',$i);$genericIds[]=$genericId;
    $genericContent='CI pagination '.$i;$genericInsert->execute([$genericId,$genericContent,hash('sha256',$genericContent)]);
}
$pageOne=$sharedStore->cataloguePage('12','project','901','construction',0);
$pageTwo=$sharedStore->cataloguePage('12','project','901','construction',100);
$expect(count($pageOne['rows'])<100&&$pageOne['has_more']===true,
    'Filtered first page still advertises later raw catalogue entries.');
$visibleIds=array_column(array_merge($pageOne['rows'],$pageTwo['rows']),'knowledge_id');sort($visibleIds);sort($genericIds);
$expect($visibleIds===$genericIds&&$pageTwo['has_more']===false,
    'Both pages together expose all valid entries exactly once and never revoked evidence.');
$denyAll=new \Brebo\Office\Documents\OfficeAiKnowledgeStore($db,Closure::fromCallable($sharedAccess),static fn()=>false);
$emptyPage=$denyAll->cataloguePage('12','project','901','construction',0);
$expect($emptyPage['rows']===[]&&$emptyPage['has_more']===true,
    'A fully filtered page preserves forward navigation without exposing hidden rows.');
$expect($sharedStore->catalogue('12','project','901','construction')===$pageOne['rows'],
    'Existing list-only callers preserve their catalogue contract.');
$deleteGeneric=$db->prepare('DELETE FROM office_ai_knowledge_revisions WHERE knowledge_id=?');
foreach([...$genericIds,$hiddenId] as $deleteId)$deleteGeneric->execute([$deleteId]);
$db->prepare('INSERT INTO office_calc_crm_acceptance_transfers VALUES(?,?,?,?,?)')->execute(array_values($transfer));



$reject(fn()=>$projectReader->projectOptions(901,10),'Project source list rejects an operator without project membership.');
$reject(fn()=>$projectReader->readForProject(901,10,'approved:'.$q4.':1'),'Project source read rejects an operator without project membership.');
$reject(fn()=>$projectReader->readForProject(902,7,'approved:'.$q4.':1'),'Project source read rejects another project.');

$projectNumber=$db->query('SELECT * FROM office_order_quotation_numbers WHERE quotation_id='.$q4)->fetch(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM office_order_quotation_numbers WHERE quotation_id=$q4;UPDATE calculation_versions SET general_cost_pct='99' WHERE id=604");
$reject(fn()=>$read('approved:'.$q4.':1'),'Project comparison requires an issued accepted source, not a mutable current approval.');
$reject(fn()=>$projectReader->readForProject(901,12,'approved:'.$q4.':1'),'Project knowledge requires exact issued source.');
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,?,?,?,?,?)')->execute(array_values($projectNumber));
$expect($read('approved:'.$q4.':1')['from']['state']['version']['general_cost_pct']==='10.00000000','Restored issued source never substitutes later commercial settings.');

$reject(fn()=>$read('approved:'.$q3.':1'),'Broad target callback cannot expose a foreign reference');
$reject(fn()=>$read('approved:'.$q2.':2'),'Unapproved current quotation version cannot masquerade as an approved reference');
$reject(fn()=>$read('approved:1:1 OR 1=1'),'Only strict identities accepted');
$reject(fn()=>$read($reference,11),'Inactive target/source reader is rejected');
$reject(fn()=>$comparison->read(1,7,static fn()=>false,$reference),'Independent source access never bypasses target authorization');

// Current approved headers must never approve an older, unissued quotation version retroactively.
$number=$db->query('SELECT * FROM office_order_quotation_numbers WHERE quotation_id='.$q2)->fetch(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM office_order_quotation_numbers WHERE quotation_id=$q2;UPDATE office_quotations SET status='approved',approved_by=9,approved_at=CURRENT_TIMESTAMP WHERE id=$q2");
$reject(fn()=>$read($reference),'Approval of version two does not prove approval of unissued version one');
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,?,?,?,?,?)')->execute(array_values($number));
$db->exec("UPDATE office_quotations SET status='draft',approved_by=NULL,approved_at=NULL WHERE id=$q2");

$saved=$db->query('SELECT * FROM office_quotation_budget_bindings WHERE quotation_id='.$q2.' AND quotation_version=1')->fetch(PDO::FETCH_ASSOC);
$writeCost=static function(array $cost)use($db,$q2):void{$raw=json_encode($cost,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=?,cost_sha256=? WHERE quotation_id=? AND quotation_version=1')->execute([$raw,hash('sha256',$raw),$q2]);};
$bad=json_decode($saved['cost_json'],true,64,JSON_THROW_ON_ERROR);$bad['native_version_id']=603;$writeCost($bad);
$reject(fn()=>$read($reference),'A recomputed snapshot hash does not bypass native version identity');
$bad=json_decode($saved['cost_json'],true,64,JSON_THROW_ON_ERROR);$bad['source_hash']=str_repeat('f',64);$writeCost($bad);
$reject(fn()=>$read($reference),'Mismatched historical source hash is never replaced with current values');
$bad=json_decode($saved['cost_json'],true,64,JSON_THROW_ON_ERROR);unset($bad['source_hash']);$writeCost($bad);
$reject(fn()=>$read($reference),'Legacy cost-only snapshot cannot invent missing norms or quantities');
$legacy=$comparison->read(1,7,$rights);
$expect(array_values(array_filter($legacy['references']['options'],static fn($r)=>$r['selector']===$reference))[0]['unavailable'],'Unsupported legacy reference remains visibly unavailable');
$db->prepare('UPDATE office_quotation_budget_bindings SET cost_json=?,cost_sha256=? WHERE quotation_id=? AND quotation_version=1')->execute([$saved['cost_json'],$saved['cost_sha256'],$q2]);
$event=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes WHERE id='.$events[2])->fetch(PDO::FETCH_ASSOC);
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=? WHERE id=?')->execute([$event['after_json'].' ',$events[2]]);
$reject(fn()=>$read($reference),'Invalid audited snapshot cannot supply an obsolete calculation');
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=? WHERE id=?')->execute([$event['after_json'],$events[2]]);
$db->exec("UPDATE office_order_quotation_numbers SET snapshot_sha256='".str_repeat('0',64)."' WHERE quotation_id=$q2");
$reject(fn()=>$read($reference),'Registered version hash is independently checked');
$db->prepare('UPDATE office_order_quotation_numbers SET snapshot_sha256=? WHERE quotation_id=?')->execute([$number['snapshot_sha256'],$q2]);
$db->exec("UPDATE office_crm_opportunities SET currency='USD' WHERE id=11");
$reject(fn()=>$read($reference),'Different currencies are not silently subtracted or converted');
$db->exec("UPDATE office_crm_opportunities SET currency='EUR' WHERE id=11");

$unlinked=$model['to']['state'];$unlinked['lines'][0]['source_details']='{}';$unlinked['lines'][0]['code']=$model['from']['state']['lines'][0]['code'];
$diff=OfficeCalcDraftComparison::compareStates($model['from']['state'],$unlinked);
$expect($diff['counts']['added']===1&&$diff['counts']['removed']===1&&$diff['unit_summary']!==[],'Equal descriptions and local codes do not invent cross-calculation line identity; unit comparison remains useful');
$unlinked['lines'][0]['calc_labor_hours']=null;
$diff=OfficeCalcDraftComparison::compareStates($model['from']['state'],$unlinked);
$expect($diff['unit_summary'][0]['after']['missing_hours']===1,'Missing historical hours are explicitly incomplete, not implicitly known zero');
$duplicate=$model['to']['state'];$duplicate['lines'][]=$duplicate['lines'][0];$duplicate['lines'][1]['id']=999;
$diff=OfficeCalcDraftComparison::compareStates($model['from']['state'],$duplicate);
$expect($diff['counts']['changed']===0&&$diff['counts']['added']===2,'Repeated article sources are ambiguous and cannot be paired');

require_once __DIR__.'/../src/Calculation/OfficeCalcApprovedRecipeLibrary.php';
$libraryPoint=$read('approved:'.$q4.':1');
$libraryBefore=$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$library=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($libraryPoint['from']);
$expect(count($library['recipes'])===1&&$library['unavailable_count']===0,'Exactly approved reference provides one complete recipe');
$candidate=$library['recipes'][0];
$expect($candidate['recipe_snapshot_hash']===$libraryMetadata['snapshot_hash']&&$candidate['reference_source_hash']===$libraryPoint['from']['reference']['source_hash'],'Both historical source hashes are retained');
$expect($candidate['historical_direct_cost']==='1264.00000000'&&$candidate['historical_component_totals']['labor']==='1040.00000000','Historical mixed financial components reconcile exactly');
$expect($candidate['lines'][0]['factor']==='1.0000'&&$candidate['lines'][0]['norm_source']==='FICTIEF norm revisie 3'&&$candidate['lines'][0]['historical']['price_id']==='100','Formula, norm and historical price version remain distinct');
$expect(!isset($candidate['source'],$candidate['dwelling_application'],$candidate['recipe_quantity'])&&count($candidate['review_notes'])===2,'Project identity and absolute quantity are not offered as reusable inputs; mixed costs and quantity are flagged');
$expect($libraryBefore===$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'Recipe library reads without changing source or target');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($libraryPoint['to']),'Own unapproved current draft is not an approved recipe source');
$corrupt=$libraryPoint['from'];$details=json_decode($corrupt['state']['lines'][0]['source_details'],true);$details['_office_recipe_v1']['input']['lines'][0]['factor']='2.0000';$corrupt['state']['lines'][0]['source_details']=json_encode($details);
$invalid=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($corrupt);
$expect($invalid['recipes']===[]&&$invalid['unavailable_count']===1,'Changed recipe payload without matching version hash is excluded');
$comparison=$libraryPoint;$draft=1;$workbenchUrl='/office-test/calculatie/samenwerken';
$h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
ob_start();require __DIR__.'/../public/office-calc-approved-recipe-library-panel.php';$libraryHtml=ob_get_clean();
$expect(str_contains($libraryHtml,'FICTIEF herbruikbaar recept')&&str_contains($libraryHtml,'FICTIEF norm revisie 3')&&str_contains($libraryHtml,'alleen-lezen'),'Existing workbench library renders historical recipe and norm');
$expect(!str_contains($libraryHtml,'save_building_recipe')&&!str_contains($libraryHtml,'name="element_id"'),'Library preview cannot mutate a new project');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::editorInput($candidate),'Mixed components cannot silently disappear on transfer');
$normal=$candidate;
foreach($normal['lines'][0]['historical']['unit_costs'] as $kind=>$cost)if($kind!=='material')$normal['lines'][0]['historical']['unit_costs'][$kind]='0.0000';
$seed=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::editorInput($normal);
$expect($seed['recipe_quantity']===''&&$seed['width_m']===''&&$seed['height_m']===''&&!isset($seed['dwelling_application']),'New editor does not reuse historical geometry, quantities or dwellings');
$expect($seed['lines'][0]['unit_cost']===''&&$seed['lines'][0]['supplier_article_id']===''&&$seed['lines'][0]['price_id']===''&&$seed['lines'][0]['rate_code']==='','All target prices must be explicitly selected anew');
$expect($seed['lines'][0]['factor']==='1.0000'&&$seed['library_origin']['recipe_hash']===$normal['recipe_snapshot_hash']&&$seed['recipe_instance_id']!==$normal['instance_id'],'Formula and immutable origin are carried into a new instance');
$comparisonModel=$model;$comparison=$comparisonModel;$comparisonError='';$draft=1;$workbenchUrl='/office-test/calculatie/samenwerken';
$h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');$_GET=[];
ob_start();require __DIR__.'/../public/office-calc-crm-comparison-panel.php';$html=ob_get_clean();
$expect(str_contains($html,'Andere goedgekeurde calculaties')&&str_contains($html,'Regelhoeveelheden per eenheid')&&str_contains($html,'geen fysieke aantallen bouwdelen'),'Reference picker and meaningful unit comparison render with physical-quantity distinction');
$expect(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>'),'Historical source labels remain escaped');
$expect(!str_contains($html,'change_id='.$events[2]),'Foreign audit event is never linked through the current draft detail route');
$comparison=new OfficeCalcDraftComparison($db);
$read=static fn(string $from,int $actor=7)=>$comparison->read(1,$actor,$rights,$from,'current');
$db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=2 AND operator_id=7');
$reject(fn()=>$read($reference),'Revocation immediately removes historical source access');
$db->exec('DELETE FROM office_project_memberships WHERE project_id=901 AND operator_id=7');
$reject(fn()=>$read('approved:'.$q4.':1'),'Former collaboration does not replace revoked project membership');
$db->exec("INSERT INTO office_project_memberships VALUES(901,7,'read');UPDATE office_calc_crm_acceptance_transfers SET calculation_id=103 WHERE id=1");
$reject(fn()=>$read('approved:'.$q4.':1'),'Project scope must match the exact transferred calculation');
putenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED=disabled');
$expect($comparison->read(1,7,$rights)['references_available']===false,'Optional reference gate does not break existing own-draft comparison');
$reject(fn()=>$read($reference),'A direct selector cannot bypass disabled source schema gates');

// Integrated transfer: exact independently approved historical quote -> new native dwelling scope -> current catalogue -> canonical lines and audit.
putenv('OFFICE_QUOTATIONS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=disabled');
foreach(['OFFICE_CALC_DRAFT_MATERIALS_ENABLED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED',
    'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED',
    'OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
foreach(['OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=disabled');
foreach(['OfficeCalcCrmDraftLineRepository','OfficeCalcDraftPriceSourceSchema','OfficeCalcDwellingSource','OfficeCalcDraftMaterialSource'] as $class)
    require_once __DIR__.'/../src/Calculation/'.$class.'.php';
foreach(['MaterialCatalogReadModel','OfficeMaterialAccess'] as $class)require_once __DIR__.'/../src/Materials/'.$class.'.php';
$db->exec('ALTER TABLE calculation_lines ADD COLUMN parent_id INTEGER NULL');
foreach(\Brebo\Office\Calculation\OfficeCalcDraftPriceSourceSchema::columns() as $name=>$definition)
    if($name!=='source_details')$db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name==='price_source_type'?" TEXT NOT NULL DEFAULT 'manual'":' TEXT NULL'));
foreach([
    'office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,active INTEGER)',
    'office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,revision INTEGER,quantity TEXT,unit TEXT,description TEXT,classification_code TEXT,housing_type_id INTEGER)',
    'office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER,code TEXT,name TEXT)',
    'office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER)',
    'office_building_register_grants(building_id INTEGER,operator_id INTEGER)',
    'office_building_dwellings(id INTEGER PRIMARY KEY,building_id INTEGER,housing_type_id INTEGER,dwelling_code TEXT,house_number TEXT,floor_label TEXT,active INTEGER)',
    'office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER)',
    'office_module_permissions(operator_id TEXT,module TEXT,permission TEXT)',
    'brebo_supplier(id INTEGER PRIMARY KEY,name TEXT,active INTEGER)',
    'brebo_article(id INTEGER PRIMARY KEY,description TEXT,base_unit TEXT,active INTEGER)',
    'brebo_supplier_article(id INTEGER PRIMARY KEY,supplier_id INTEGER,article_id INTEGER,supplier_article_no TEXT,use_unit TEXT,active INTEGER)',
    'brebo_catalog_import(id INTEGER PRIMARY KEY,status TEXT)',
    'brebo_article_price(id INTEGER PRIMARY KEY,supplier_article_id INTEGER,catalog_import_id INTEGER,currency TEXT,quantity_from NUMERIC,valid_from TEXT,valid_until TEXT,net_price TEXT)',
    'brebo_material_import_reviews(catalog_import_id INTEGER PRIMARY KEY,actor_id TEXT,reviewed_at INTEGER)'
] as $schema){
    $table=explode('(',$schema,2)[0];
    $exists=$db->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name=?");$exists->execute([$table]);
    if($exists->fetchColumn()===false)$db->exec('CREATE TABLE '.$schema);
}
$db->exec("INSERT INTO office_buildings(id,building_name,active) VALUES(4,'FICTIEF nieuw blok',1);
    INSERT INTO office_housing_types VALUES(401,4,'B','FICTIEF nieuw type B'),(402,4,'C','FICTIEF type C');
    INSERT INTO office_crm_deal_buildings VALUES(11,4);
    INSERT INTO office_building_register_grants VALUES(4,7);
    INSERT INTO office_building_elements VALUES(19,4,2,'40','st','Kozijnen type B','31',401),(20,4,1,'10','m','Ander meettype','31',402);
    INSERT INTO office_building_dwellings VALUES(7001,4,401,'B01','1','0',1),(7002,4,401,'B02','2','0',1),(7003,4,402,'C01','3','0',1);
    INSERT INTO office_module_permissions VALUES('7','materials','read');
    INSERT INTO brebo_supplier VALUES(1,'FICTIEF leverancier',1);
    INSERT INTO brebo_article VALUES(1,'Kozijn','st',1);
    INSERT INTO brebo_supplier_article VALUES(41,1,1,'FRAME','st',1);
    INSERT INTO brebo_catalog_import VALUES(1,'actief');
    INSERT INTO brebo_article_price VALUES(501,41,1,'EUR',1,'2020-01-01',NULL,'83.0000');
    INSERT INTO brebo_material_import_reviews VALUES(1,'7',1700000000)");
$normalSelector='approved:'.$q3.':1';
$reject(fn()=>$read($normalSelector),'A normal reusable recipe does not bypass independent source access');
$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(3,7,10)');
$normalPoint=$read($normalSelector)['from'];
$normalCandidate=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::select($normalPoint,'fixture');
$expect($normalCandidate['historical_direct_cost']==='1264.00000000'&&$normalCandidate['lines'][0]['historical']['unit_costs']['material']==='79.0000','Approved historical price remains 79');
$expect(\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::applicationBlockers($normalCandidate)===[],'Normal recipe can be transferred');
$new=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::editorInput($normalCandidate);
$new['library_origin']['confirmed']='1';
$new['lines'][0]['supplier_article_id']='41';$new['lines'][0]['price_id']='501';$new['lines'][0]['unit_cost']='999';
$dwellingReader=new \Brebo\Office\Calculation\OfficeCalcDwellingSource($db);
$choices=$dwellingReader->choicesForElement(1,7,19,$rights);
$new['dwelling_application']=['mode'=>'selection','source_hash'=>$choices['source_hash'],'quantity_per_dwelling'=>'2','objects'=>[
    7001=>['selected'=>'1','quantity'=>''],7002=>['selected'=>'1','quantity'=>'3','reason'=>'FICTIEF adresafwijking']
]];
$repo=new \Brebo\Office\Calculation\OfficeCalcCrmDraftLineRepository($db);
$materials=new \Brebo\Office\Calculation\OfficeCalcDraftMaterialSource(new \Brebo\Office\Materials\MaterialCatalogReadModel($db),new \Brebo\Office\Materials\OfficeMaterialAccess($db));
$targetToken=static fn():string=>$audit->token($audit->state(1));
$initial=$targetToken();
$sourceRows=$db->query('SELECT * FROM calculation_lines WHERE version_id=603')->fetchAll(PDO::FETCH_ASSOC);
$sourceQuotes=$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC);
$bad=$new;$bad['library_origin']['recipe_hash']=str_repeat('f',64);
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial,$materials),'Forged recipe revision rejected');
$bad=$new;unset($bad['library_origin']['confirmed']);
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial,$materials),'Missing new-scope confirmation rejected');
$bad=$new;$bad['lines'][0]['unit']='m';
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial,$materials),'Different pricing unit rejected');
$bad=$new;$bad['dwelling_application']['objects'][7003]=['selected'=>'1'];
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial,$materials),'Different housing type rejected');
$bad=$new;$bad['lines'][0]['price_id']='100';
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$bad,$rights,$initial,$materials),'Historical price id cannot be used as current catalogue price');
$reject(fn()=>$repo->saveBuildingRecipe(1,7,20,1,$new,$rights,$initial,$materials),'Different building source unit rejected');
$db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=3 AND operator_id=7');
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$new,$rights,$initial,$materials),'Source access revoked after preview rejects write');
$expect($targetToken()===$initial&&!$db->inTransaction(),'All rejected transfers preserve target rows and audit');
$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(3,7,10)');
$instance=$repo->saveBuildingRecipe(1,7,19,2,$new,$rights,$initial,$materials);
$q=$db->prepare('SELECT * FROM calculation_lines WHERE version_id=601 AND code=?');$q->execute(['M:rcp-'.$instance.'-cost']);$newRow=$q->fetch(PDO::FETCH_ASSOC);
$expect(is_array($newRow)&&bccomp((string)$newRow['quantity'],'5',4)===0&&bccomp((string)$newRow['material_unit_cost'],'83',4)===0,'Target uses five elements across two new dwellings and authoritative current price 83, not 16 or browser 999');
$meta=json_decode($newRow['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_recipe_v1'];
$origin=$meta['library_origin'];
$expect($origin['selector']===$normalSelector&&$origin['recipe_hash']===$normalCandidate['recipe_snapshot_hash']&&$origin['source_hash']===$normalCandidate['reference_source_hash'],'Verified source identity persisted in canonical recipe metadata');
$expect($meta['source']['housing_type_id']===401&&array_keys($meta['input']['dwelling_application']['objects'])===[7001,7002],'Only current native housing type and selected dwellings persisted');
$expect((int)$meta['price_snapshots']['cost']['price_id']===501,'New immutable catalogue price selection persisted');
$expect($db->query('SELECT * FROM calculation_lines WHERE version_id=603')->fetchAll(PDO::FETCH_ASSOC)===$sourceRows&&$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC)===$sourceQuotes,'Historical approved quotation and source rows unchanged');
$reject(fn()=>$repo->saveBuildingRecipe(1,7,19,2,$new,$rights,$targetToken(),$materials),'An already imported instance cannot be imported again');
$edit=$new;unset($edit['library_origin']);$edit['lines'][0]['factor']='2';
$db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=3 AND operator_id=7');
$repo->saveBuildingRecipe(1,7,19,2,$edit,$rights,$targetToken(),$materials);
$q->execute(['M:rcp-'.$instance.'-cost']);$editedRow=$q->fetch(PDO::FETCH_ASSOC);
$edited=json_decode($editedRow['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_recipe_v1'];
$expect($edited['library_origin']===$origin&&bccomp((string)$editedRow['quantity'],'10',4)===0,'Normal later target edit retains immutable origin without reading a revoked source');
echo "OFFICE_CALC_APPROVED_RECIPE_TRANSFER=PASS\n";


// Complete package: two verified recipes on one new native type, shared new dwelling scope and atomic rollback.
$db->exec("INSERT INTO office_calc_crm_draft_collaborators VALUES(3,7,10);
    INSERT INTO office_housing_types VALUES(403,4,'D','FICTIEF doeltype D');
    INSERT INTO office_building_elements VALUES(21,4,1,'10','st','Kozijnen type D','31',403),(22,4,2,'20','m²','Schilderwerk type D','41',403);
    INSERT INTO office_building_dwellings VALUES(7004,4,403,'D01','4','0',1),(7005,4,403,'D02','5','0',1)");
$packagePoint=$read($normalSelector)['from'];
$packageLibrary=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::fromVerifiedReference($packagePoint);
$packages=\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::housingPackages($packageLibrary);
$expect(count($packages['packages'])===1,'Only exact same source building/type is grouped');
$package=$packages['packages'][0];
$expect(count($package['recipes'])===2&&$package['blockers']===[]&&$package['historical_direct_cost']==='1424.00000000','Two recipes with reconciled historical cost and no implicit unit/home conversion');
$broken=$packageLibrary;$broken['unavailable_count']=1;
$expect(\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::housingPackages($broken)['packages'][0]['blockers']!==[],'Incomplete historical source blocks whole package');
$separate=$packageLibrary;$separate['recipes'][1]['source_building_id']=999;
$expect(count(\Brebo\Office\Calculation\OfficeCalcApprovedRecipeLibrary::housingPackages($separate)['packages'])===2,'Never group same type code across distinct buildings');
$choices21=$dwellingReader->choicesForElement(1,7,21,$rights);$choices22=$dwellingReader->choicesForElement(1,7,22,$rights);
$request=['selector'=>$normalSelector,'package_hash'=>$package['package_hash'],'confirmed'=>'1','complete'=>'1',
    'target_building_id'=>'4','target_housing_type_id'=>'403','dwelling_ids'=>['7004','7005'],'members'=>[
        'fixture'=>['element'=>'21:1:'.$choices21['source_hash'],'quantity_per_dwelling'=>'2','prices'=>['cost'=>['source'=>'article:41:501','manual'=>'999']]],
        'paint'=>['element'=>'22:2:'.$choices22['source_hash'],'quantity_per_dwelling'=>'6','prices'=>['cost'=>['source'=>'manual','manual'=>'6']]]
    ]];
$packageBefore=$targetToken();
$packageSource=$db->query('SELECT * FROM calculation_lines WHERE version_id=603 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$bad=$request;$bad['members']['paint']['prices']['cost']['manual']='';
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$bad,$rights,$packageBefore,$materials),'Second member invalid price must roll back first member and audit');
$expect($targetToken()===$packageBefore&&!$db->inTransaction(),'Failed package is atomic');
$bad=$request;$bad['members']['paint']['element']='19:2:'.$choices['source_hash'];
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$bad,$rights,$packageBefore,$materials),'Cannot mix target housing types');
$bad=$request;unset($bad['members']['paint']);
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$bad,$rights,$packageBefore,$materials),'Partial package cannot be applied');
$bad=$request;$bad['dwelling_ids'][]='7001';
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$bad,$rights,$packageBefore,$materials),'Foreign dwelling fails the shared package scope');
$bad=$request;$bad['package_hash']=str_repeat('a',64);
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$bad,$rights,$packageBefore,$materials),'Changed package hash rejected');
$db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=3 AND operator_id=7');
$reject(fn()=>$repo->applyApprovedHousingPackage(1,7,$request,$rights,$packageBefore,$materials),'Revoked package source permission rejected');
$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(3,7,10)');
$expect($targetToken()===$packageBefore,'Denied package attempts preserve target');
$result=$repo->applyApprovedHousingPackage(1,7,$request,$rights,$packageBefore,$materials);
$expect(count($result['instances'])===2&&$result['instances'][0]!==$result['instances'][1],'Entire package creates distinct canonical recipe instances');
$packRows=[];$packTotal='0.00000000';
foreach($result['instances'] as $id){
    $q->execute(['M:rcp-'.$id.'-cost']);$row=$q->fetch(PDO::FETCH_ASSOC);
    $meta=json_decode($row['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_recipe_v1'];
    $po=$meta['housing_package_origin'];
    $expect($po['application_id']===$result['application_id']&&$po['package_hash']===$package['package_hash']&&$po['member_count']===2&&$po['target_housing_type_id']===403,'Same immutable package origin in every canonical recipe');
    $expect(array_keys($meta['input']['dwelling_application']['objects'])===[7004,7005],'Only new shared dwellings stored');
    $packRows[$meta['library_origin']['instance_id']]=$row;
    $packTotal=bcadd($packTotal,bcmul((string)$row['quantity'],(string)$row['material_unit_cost'],8),8);
}
$expect($packTotal==='404.00000000'&&bccomp((string)$packRows['fixture']['quantity'],'4',4)===0&&bccomp((string)$packRows['paint']['quantity'],'12',4)===0,'Mixed disciplines: four window units x 83 plus twelve square metres of painting x 6 = 404, without multiplying historic quantities');
$expect($db->query('SELECT * FROM calculation_lines WHERE version_id=603 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$packageSource,'Source recipe rows remain unchanged');
try{$repo->applyApprovedHousingPackage(1,7,$request,$rights,$packageBefore,$materials);throw new RuntimeException('Stale package retry must fail');}catch(DomainException){}
echo "OFFICE_CALC_APPROVED_HOUSING_PACKAGE=PASS\n";

echo "OFFICE_CALC_APPROVED_REFERENCE=PASS\n";
