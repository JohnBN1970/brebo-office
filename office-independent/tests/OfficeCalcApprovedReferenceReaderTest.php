<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftComparison.php';
require_once __DIR__.'/../src/Quotation/OfficeCalculationQuotationDraft.php';
use Brebo\Office\Calculation\{OfficeCalcApprovedReferenceReader,OfficeCalcDraftComparison,OfficeCalcDraftCollaboration};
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
    'office_projects(id INTEGER PRIMARY KEY)',
    'office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
    'office_calc_crm_acceptance_transfers(id INTEGER PRIMARY KEY,office_project_id INTEGER,crm_opportunity_id INTEGER,calculation_id INTEGER)',
] as $table) $db->exec('CREATE TABLE '.$table);
foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED',
    'OFFICE_QUOTATIONS_SCHEMA_VERIFIED','OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED','OFFICE_CALC_CRM_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED=disabled');
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Target owner',1,1),(8,'Reference owner',1,1),(9,'Independent reviewer',1,1),(10,'Outsider',1,1),(11,'Inactive',0,1);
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
        'lines'=>[['key'=>'cost','description'=>'FICTIEF kozijn','cost_type'=>'material','unit'=>'st','basis'=>'source','parent_line_key'=>null,'factor'=>'1.0000','norm_source'=>'FICTIEF norm revisie 3','rate_code'=>'','loss_pct'=>'0','package_size'=>'0','price_basis'=>'consumption_unit','manual_quantity'=>'','supplier_article_id'=>'41','price_id'=>'100']]],
    'price_snapshots'=>[],'rate_snapshots'=>[],'reviewed_by'=>8,'reviewed_at'=>'2026-12-11T00:00:00Z'];
$libraryMetadata['snapshot_hash']=hash('sha256',json_encode($libraryMetadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$libraryDetails=json_decode($article,true,64,JSON_THROW_ON_ERROR);
$libraryDetails['_office_recipe_v1']=$libraryMetadata;
$db->prepare("UPDATE calculation_lines SET code='M:rcp-fixture-cost',source_details=? WHERE id=704")->execute([json_encode($libraryDetails,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
$audit=new OfficeCalcDraftCollaboration($db);
$quotes=[];$events=[];
foreach ([2=>8,3=>10,4=>8] as $source=>$owner) {
    $quotes[$source]=OfficeCalculationQuotationDraft::create($db,10+$source,$source,1,$owner);
    $state=$audit->state($source);$db->beginTransaction();$audit->record($source,$owner,'revision_saved','Bron voor offerte',$state,$state);$db->commit();$events[$source]=(int)$db->lastInsertId();
    OfficeCalculationQuotationDraft::approve($db,10+$source,$quotes[$source],1,9);
    $db->beginTransaction();OfficeOrderNumbers::reserveQuotation($db,$quotes[$source],1,10+$source);$db->commit();
}
$db->exec("INSERT INTO office_projects VALUES(901);INSERT INTO office_project_memberships VALUES(901,7,'read');
    INSERT INTO office_calc_crm_acceptance_transfers VALUES(1,901,14,104);
    UPDATE office_calc_crm_drafts SET project_id=901 WHERE id=4;
    UPDATE office_crm_opportunities SET stage='won',status='closed' WHERE id=14");
$q2=$quotes[2];$q3=$quotes[3];$q4=$quotes[4];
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
$projectNumber=$db->query('SELECT * FROM office_order_quotation_numbers WHERE quotation_id='.$q4)->fetch(PDO::FETCH_ASSOC);
$db->exec("DELETE FROM office_order_quotation_numbers WHERE quotation_id=$q4;UPDATE calculation_versions SET general_cost_pct='99' WHERE id=604");
$currentApproved=$read('approved:'.$q4.':1');
$expect($currentApproved['from']['reference']['approval']==='Goedgekeurde actuele offerteversie'&&$currentApproved['from']['state']['version']['general_cost_pct']==='10.00000000','Current independently approved version works before issue and never substitutes later commercial settings');
$db->prepare('INSERT INTO office_order_quotation_numbers VALUES(?,?,?,?,?,?)')->execute(array_values($projectNumber));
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
echo "OFFICE_CALC_APPROVED_REFERENCE=PASS\n";
