<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcAiAssistant.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftPriceSourceSchema.php';
use Brebo\Office\Calculation\{OfficeCalcAiAssistant,OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftPriceSourceSchema};

foreach (['OFFICE_TEST_AI_PROPOSALS_ENABLED','OFFICE_TEST_AI_CALCULATION_ENABLED','OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED',
    'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_MATERIALS_ENABLED',
    'OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_SCHEMA_VERIFIED','OFFICE_CALC_LABOR_RATE_CODE_SCHEMA_VERIFIED',
    'OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED',
    'OFFICE_TEST_AI_KNOWLEDGE_ENABLED','OFFICE_TEST_AI_KNOWLEDGE_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
putenv('OFFICE_BASE_PATH=/office-test');
foreach (['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER,username TEXT)',
    'CREATE TABLE office_module_permissions(operator_id INTEGER,module TEXT,permission TEXT)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER,code TEXT,title TEXT,status TEXT)',
    'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT DEFAULT "0")',
    'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT DEFAULT "0",material_unit_cost TEXT DEFAULT "0",equipment_unit_cost TEXT DEFAULT "0",subcontracting_unit_cost TEXT DEFAULT "0",other_unit_cost TEXT DEFAULT "0",calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,calc_labor_driver TEXT,calc_labor_rate_code TEXT,calc_net_quantity TEXT,calc_material_loss_percent TEXT,calc_extra_labor_hours TEXT,calc_quantity_source TEXT,calc_quantity_source_ref TEXT)',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'CREATE TABLE office_calc_ai_proposals(id TEXT PRIMARY KEY,batch_id TEXT,draft_id INTEGER,revision_token TEXT,proposal_kind TEXT,payload_json TEXT,payload_sha256 TEXT,context_json TEXT,context_sha256 TEXT,advice_text TEXT,requested_by INTEGER,created_at TEXT,status TEXT,reviewed_json TEXT,reviewed_by INTEGER,reviewed_at TEXT,review_reason TEXT,applied_at TEXT,applied_revision TEXT)',
    'CREATE TABLE office_calc_ai_proposal_events(id INTEGER PRIMARY KEY AUTOINCREMENT,proposal_id TEXT,event_type TEXT,actor_id INTEGER,event_at TEXT,details TEXT)',
    'CREATE TABLE office_building_elements(id INTEGER PRIMARY KEY,building_id INTEGER,housing_type_id INTEGER,revision INTEGER,quantity TEXT,unit TEXT,description TEXT,source_kind TEXT,source_reference TEXT)',
    'CREATE TABLE office_housing_types(id INTEGER PRIMARY KEY,building_id INTEGER)',
    'CREATE TABLE office_crm_deal_buildings(opportunity_id INTEGER,building_id INTEGER)',
    'CREATE TABLE office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER)',
    'CREATE TABLE office_projects(id INTEGER PRIMARY KEY)',
    'CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)',
    'CREATE TABLE office_ai_knowledge_revisions(knowledge_id TEXT,revision INTEGER,scope_type TEXT,scope_id TEXT,domain_code TEXT,title TEXT,content TEXT,source_reference TEXT,content_sha256 TEXT,authored_by TEXT,authored_at TEXT,status TEXT,approved_by TEXT,approved_at TEXT,PRIMARY KEY(knowledge_id,revision))',
] as $sql) $db->exec($sql);
foreach (OfficeCalcDraftPriceSourceSchema::columns() as $name=>$definition) $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.($name==='price_source_type'?" TEXT NOT NULL DEFAULT 'manual'":' TEXT'));
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1,'Calculator'),(8,1,1,'Collega'),(9,1,1,'Ander dossier');
    INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open'),(12,1,'proposal','open');
    INSERT INTO office_calc_crm_drafts VALUES(1,11,1,NULL,7,101),(2,12,1,NULL,9,102);
    INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8,7);
    INSERT INTO office_crm_deal_buildings VALUES(11,41);
    INSERT INTO office_building_elements VALUES(19,41,NULL,2,'16.0000','st','Fictieve kozijnen','measurement','Fictieve opname'),(20,42,NULL,1,'6','st','Ander gebouw','drawing','Ander dossier');
    INSERT INTO office_projects VALUES(31),(32);
    INSERT INTO office_project_memberships VALUES(31,7,'read');
    INSERT INTO office_module_permissions VALUES(7,'ai_knowledge','read'),(8,'ai_knowledge','read')");
$rights=static function(PDO $connection,int $actor,int $deal):bool {
    $q=$connection->prepare('SELECT 1 FROM office_calc_crm_drafts d WHERE d.opportunity_id=? AND (d.created_by=? OR EXISTS(SELECT 1 FROM office_calc_crm_draft_collaborators c WHERE c.draft_id=d.id AND c.operator_id=?))');
    $q->execute([$deal,$actor,$actor]);return $q->fetchColumn()!==false;
};
$audit=new OfficeCalcDraftCollaboration($db);$repo=new OfficeCalcCrmDraftLineRepository($db);
$token=static fn():string=>$audit->token($audit->state(1));
$count=static fn(string $table):int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
$check=static function(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);};
$deny=static function(callable $action,string $why):void {try{$action();}catch(DomainException){return;}throw new RuntimeException($why);};
$repo->save(1,7,'material','material','Fictief materiaal',16,400,null,$rights,$token(),'Start','16.0000','4.0000','st',null,null,null,
    ['labor'=>'1.0000','material'=>'4.0000','equipment'=>'2.0000','subcontract'=>'3.0000','other'=>'5.0000']);
$repo->save(1,7,'labor','labor','Fictieve arbeid',16,9000,null,$rights,$token(),'Start','16.0000','90.0000','st',null,null,
    ['driver'=>'norm','input'=>'2.0000','hourly_rate'=>'45.0000','rate_code'=>'MONTAGE']);
$line=static function(string $id)use($repo,$rights):array {foreach($repo->list(1,7,$rights) as $row)if($row['line_id']===$id)return $row;throw new RuntimeException('missing line');};
$answer=static fn(array $rows=[],array $recipes=[]):array=>['text'=>'Controleer de fictieve bron.','suggestedTools'=>[],'humanReviewRequired'=>true,'calculationProposals'=>$rows,'recipeProposals'=>$recipes];
$change=static fn(string $id,string $field,?string $value):array=>['line_id'=>$id,'field'=>$field,'proposed_value'=>$value,'reason'=>'Fictieve handmatige controle','source_refs'=>['calculation-line:'.$id]];
$calls=0;$provider=static function()use(&$calls,$answer,$change):array{$calls++;return $answer([$change('material','quantity','17')]);};
$ai=new OfficeCalcAiAssistant($db,$rights,$provider);
$before=$token();$canonical=$count('calculation_lines');
$deny(fn()=>$ai->suggest(9,1,'quantity','Controleer',['line_ids'=>['material']],$before),'Cross-draft provider call');
$check($calls===0,'Provider contacted before access');
$proposal=$ai->suggest(7,1,'quantity','Controleer',['line_ids'=>['material']],$before)['proposals'][0];$id=$proposal['id'];
$check($token()===$before&&$count('calculation_lines')===$canonical&&$line('material')['quantity_decimal']==='16.0000','Suggestion changed money');
$check($ai->review(8,1,$id,'apply','Gecontroleerd in fictieve bron',$before)['status']==='applied','Collaborator review failed');
$check($line('material')['quantity_decimal']==='17.0000'&&$line('material')['cost_components']['other']==='5.0000','Quantity or five components lost');
$events=$count('office_calc_crm_draft_changes');
$check($ai->review(8,1,$id,'apply','Gecontroleerd in fictieve bron',$before)['idempotent']===true&&$events===$count('office_calc_crm_draft_changes'),'Retry wrote a second change');
$deny(fn()=>$ai->review(8,1,$id,'adjust','Andere beslissing',$token(),['value'=>'18']),'Applied proposal changed');
$deny(fn()=>$ai->review(9,2,$id,'apply','Cross-dossier',$token()),'Foreign proposal accepted');

// Current rule/norm calculations and hourly snapshots remain the authority.
$normAi=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([$change('labor','labor_norm','2.5000')]));
$before=$token();$norm=$normAi->suggest(7,1,'labor_norm','Normcontrole',['line_ids'=>['labor']],$before)['proposals'][0];
$normAi->review(7,1,$norm['id'],'apply','Norm bevestigd',$before);
$check($line('labor')['labor_hours']==='40.0000'&&$line('labor')['labor_hourly_rate']==='45.0000'&&$line('labor')['labor_rate_code']==='MONTAGE'&&$line('labor')['unit_cost_decimal']==='112.5000','Norm projection or rate snapshot changed');
$laborQuantity=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([$change('labor','quantity','17')]));
$before=$token();$p=$laborQuantity->suggest(7,1,'quantity','Aantalcontrole',['line_ids'=>['labor']],$before)['proposals'][0];$laborQuantity->review(7,1,$p['id'],'apply','17 stuks bevestigd',$before);
$check($line('labor')['labor_hours']==='42.5000','16 to 17 did not recalculate labor');

// An audit failure after the canonical save must roll everything back.
$before=$token();$p=$ai->suggest(7,1,'quantity','Controleer',['line_ids'=>['material']],$before)['proposals'][0];
$db->exec("CREATE TRIGGER reject_ai_event BEFORE INSERT ON office_calc_ai_proposal_events WHEN NEW.event_type='applied' BEGIN SELECT RAISE(ABORT,'fictieve auditfout'); END");
$events=$count('office_calc_crm_draft_changes');
try{$ai->review(7,1,$p['id'],'adjust','Aangepast na controle',$before,['value'=>'18']);throw new RuntimeException('Audit rollback absent');}catch(PDOException){}
$check($token()===$before&&$events===$count('office_calc_crm_draft_changes')&&$line('material')['quantity_decimal']==='17.0000','Failed audit leaked canonical mutation');
$check($db->query("SELECT status FROM office_calc_ai_proposals WHERE id='".$p['id']."'")->fetchColumn()==='pending','Failed audit changed proposal');
$db->exec('DROP TRIGGER reject_ai_event');
$ai->review(7,1,$p['id'],'adjust','Aangepast na controle',$before,['value'=>'18']);

// A stale context cannot be applied, including a change during the provider call.
$before=$token();$p=$ai->suggest(7,1,'quantity','Controleer',['line_ids'=>['material']],$before)['proposals'][0];
$repo->save(1,7,'other','other','Andere wijziging',1,100,null,$rights,$token(),'Andere calculator','1','1','st');
$deny(fn()=>$ai->review(7,1,$p['id'],'apply','Oud voorstel',$before),'Stale revision applied');
$ai->review(7,1,$p['id'],'reject','Door gewijzigde calculatie vervallen',$token());
$during=new OfficeCalcAiAssistant($db,$rights,static function()use($repo,$rights,$token,$answer,$change):array{
    $repo->save(1,7,'other','other','Andere wijziging',1,200,null,$rights,$token(),'Wijziging tijdens AI','1','2','st');return $answer([$change('material','quantity','17')]);
});
$proposals=$count('office_calc_ai_proposals');$before=$token();
$deny(fn()=>$during->suggest(7,1,'review','Controleer',['line_ids'=>['material']],$before),'Changed provider context persisted');
$check($count('office_calc_ai_proposals')===$proposals,'Stale provider response stored');

// Material loss is kept as a net quantity adjustment, never silently reset.
$repo->save(1,7,'loss','material','Materiaal met verlies',17,400,null,$rights,$token(),'Verlies','17.6000','4.0000','st',null,
    ['net_quantity'=>'16.0000','material_loss_percent'=>'10.00','extra_labor_hours'=>null]);
$lossAi=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([$change('loss','quantity','17')]));
$before=$token();$p=$lossAi->suggest(7,1,'quantity','Nettocontrole',['line_ids'=>['loss']],$before)['proposals'][0];$lossAi->review(7,1,$p['id'],'apply','Netto aangepast',$before);
$check($line('loss')['quantity_decimal']==='18.7000'&&$line('loss')['material_loss_percent']==='10.00','Loss snapshot lost');

// Complete recipe through the existing canonical kernel; unknowns stay unknown until review.
$recipe=['name'=>'Fictieve kozijnmontage','reason'=>'Voorstel ter controle','source_refs'=>['building-element:19@2'],'lines'=>[
    ['key'=>'frame','description'=>'Fictief kozijn','cost_type'=>'material','unit'=>'st','basis'=>'item','parent_line_key'=>null,'factor'=>'1','unit_cost'=>null,'norm_source'=>'Opname'],
    ['key'=>'install','description'=>'Fictieve montage','cost_type'=>'labor','unit'=>'uur','basis'=>'line','parent_line_key'=>'frame','factor'=>null,'unit_cost'=>null,'norm_source'=>null],
]];
$recipeAi=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([],[$recipe]));$before=$token();
$p=$recipeAi->suggest(7,1,'recipe','Maak een voorstel',['element_id'=>19,'element_revision'=>2],$before)['proposals'][0];
$check($p['payload']['lines'][1]['factor']===null,'Unknown norm became zero');
$deny(fn()=>$recipeAi->review(7,1,$p['id'],'apply','Onvolledig',$before),'Incomplete recipe applied');
$input=$recipeAi->recipeInput($p,[],false);$input['lines'][0]['unit_cost']='4';$input['lines'][1]['factor']='1.5';$input['lines'][1]['unit_cost']='45';$input['lines'][1]['norm_source']='Door calculator gecontroleerde fictieve norm';
$recipeAi->review(7,1,$p['id'],'adjust','Norm en prijzen handmatig bevestigd',$before,['input'=>$input]);
$groups=$repo->recipeGroups(1,7,$rights);$check(count($groups)===1&&$groups[0]['labor_hours']==='24.0000'&&$groups[0]['direct_cost']==='1144.00000000','Recipe canonical result differs');
$check($db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn()==='16.0000','AI wrote building truth');
$deny(fn()=>$recipeAi->suggest(7,1,'recipe','Ander gebouw',['element_id'=>20,'element_revision'=>1],$token()),'Cross-building proposal');

// Existing project-only knowledge policy: draft sharing never grants knowledge access.
$knowledgeId=str_repeat('a',32);$content='Fictieve gecontroleerde norm: twee uren per stuk.';
$q=$db->prepare('INSERT INTO office_ai_knowledge_revisions VALUES(?,1,?,?,?,?,?,?,?,?,?,?,?,?)');
$q->execute([$knowledgeId,'project','31','calculation','Fictieve norm',$content,'Fictieve bron',hash('sha256',$content),'8','2026-01-01 10:00:00','approved','7','2026-01-02 10:00:00']);
$knowledge=['project_id'=>31,'domain'=>'calculation','ids'=>[$knowledgeId]];
$check(array_column($ai->knowledgeOptions(7,1,31),'knowledge_id')===[$knowledgeId],'Authorized project knowledge choices missing');
$deny(fn()=>$ai->knowledgeOptions(8,1,31),'Draft sharing leaked knowledge choices');
$before=$token();$p=$ai->suggest(7,1,'quantity','Met kennis',['line_ids'=>['material']],$before,$knowledge)['proposals'][0];
$deny(fn()=>$ai->review(8,1,$p['id'],'apply','Geen projectrecht',$before),'Draft collaborator inherited project knowledge');
$check(!in_array($p['id'],array_column($ai->list(8,1),'id'),true),'Knowledge-derived advice leaked');
$db->exec("UPDATE office_ai_knowledge_revisions SET status='withdrawn' WHERE knowledge_id='".$knowledgeId."'");
$deny(fn()=>$ai->review(7,1,$p['id'],'apply','Ingetrokken bron',$before),'Withdrawn knowledge applied');

// Invalid output and tampered review evidence never reach canonical writes.
$bad=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([['line_id'=>'material','field'=>'quantity','proposed_value'=>'99','reason'=>'Geen bron','source_refs'=>['knowledge:foreign@1']]]));
$deny(fn()=>$bad->suggest(7,1,'review','Controleer',['line_ids'=>['material']],$token()),'Invented source accepted');
$unavailable=new OfficeCalcAiAssistant($db,$rights,static function():array {throw new RuntimeException('DO-NOT-EXPOSE-provider-details');});
try {$unavailable->suggest(7,1,'review','Controleer',['line_ids'=>['material']],$token());throw new RuntimeException('Provider failure accepted');}
catch (DomainException $error) {$check(!str_contains($error->getMessage(),'DO-NOT-EXPOSE')&&str_contains($error->getMessage(),'invoer is behouden'),'Unsafe provider error');}
putenv('OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED=');$callsBefore=$calls;
$deny(fn()=>$ai->suggest(7,1,'review','Uitgeschakeld',['line_ids'=>['material']],$token()),'Missing schema flag bypassed');
$check($calls===$callsBefore,'Disabled feature contacted provider');
putenv('OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED=enabled');

// Render the real partial and reject forged nested form fields before any write.
$readFixtureLine=$line;
$uiProposal=$recipeAi->suggest(7,1,'recipe','Nieuwe fictieve montage',['element_id'=>19,'element_revision'=>2],$token())['proposals'][0];
$actor=7;$draft=1;$csrf=str_repeat('d',64);$workbenchUrl='/office-test/calculatie';$expectedRevision=$token();
$h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$db->exec("UPDATE office_ai_knowledge_revisions SET status='approved' WHERE knowledge_id='".$knowledgeId."'");
$lines=$repo->list(1,7,$rights);$_GET=[];$_POST=['action'=>'ai_suggest','ai_question'=>'<script>onveilig()</script>',
    'ai_knowledge_project'=>'31','ai_knowledge_domain'=>'calculation','ai_knowledge_ids'=>[$knowledgeId]];
require __DIR__.'/../public/office-calc-ai-bootstrap.php';
ob_start();require __DIR__.'/../public/office-calc-ai-panel.php';$html=(string)ob_get_clean();
$check(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;onveilig()&lt;/script&gt;'),'Unsafe AI form output');
$check((bool)preg_match('/name="ai_recipe_lines\[install\]\[factor\]"[^>]*value=""/',$html),'Unknown norm not blank in form');
$check(str_contains($html,'name="ai_confirm"')&&!str_contains($html,'name="recipe_instance_id"'),'Human review or server-owned recipe identity absent');
$check(str_contains($html,'name="ai_knowledge_ids[]" value="'.$knowledgeId.'" checked'),'Retry silently dropped selected approved knowledge');
$fields=[];foreach($uiProposal['payload']['lines'] as $candidate)$fields[$candidate['key']]=['description'=>$candidate['description'],'factor'=>'1','unit_cost'=>'4','norm_source'=>'Fictieve controle'];
$fields['frame']['building_id']='42';$action='ai_review';
$_POST=['action'=>$action,'csrf'=>$csrf,'expected_revision'=>$expectedRevision,'ai_proposal_id'=>$uiProposal['id'],'ai_decision'=>'adjust','ai_confirm'=>'1','ai_reason'=>'Controle','ai_recipe_lines'=>$fields];
$before=$token();
$deny(static function()use($action,$calcAi,$actor,$draft,$csrf,$workbenchUrl,$calcAiProject,$calcAiDomain):void {require __DIR__.'/../public/office-calc-ai-actions.php';},'Forged recipe source passed form whitelist');
$check($token()===$before,'Rejected form changed calculation');
$line=$readFixtureLine;

// Scalar application must retain classification, rule semantics and immutable
// article/building snapshots while invalidating the old per-line OK stamp.
$db->exec('CREATE TABLE office_calc_version_headings(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER,UNIQUE(version_id,code_system,heading_code))');
$db->exec('CREATE TABLE office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER PRIMARY KEY)');
putenv('OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED=enabled');
$components=['labor'=>'1.0000','material'=>'4.0000','equipment'=>'2.0000','subcontract'=>'3.0000','other'=>'5.0000'];
$repo->save(1,7,'protected','material','Brongebonden optie',16,400,null,$rights,$token(),'Fictieve bronregel','16.0000','4.0000','st',null,null,null,$components);
$heading=$repo->addHeading(1,7,'free','AI','Gecontroleerde voorstellen',$rights,$token());
$repo->assignHeading(1,7,'protected',$heading,$rights,$token());
$repo->saveLineProperties(1,7,'protected',['rule_type'=>'option','vat_percent'=>'9','reviewed'=>'1'],$rights,$token());
$details=json_decode($line('protected')['source_details'],true,512,JSON_THROW_ON_ERROR);
$details['supplier_article_id']=77;$details['price_id']=3;$details['price']='4.0000';
$q=$db->prepare("UPDATE calculation_lines SET price_source_type='article',office_source_id='77',source_reference='sales:price:3',source_supplier='Fictieve leverancier',source_unit_price='4.0000',source_price_date='2026-01-02',source_document_id='fixture-document',source_details=?,calc_quantity_source='building',calc_quantity_source_ref='building_element:19:2' WHERE code='M:protected'");
$q->execute([json_encode($details,JSON_THROW_ON_ERROR)]);
$protectedRow=(int)$db->query("SELECT id FROM calculation_lines WHERE code='M:protected'")->fetchColumn();
$db->prepare('INSERT INTO office_calc_line_building_sources VALUES(?,?,?,?)')->execute([$protectedRow,41,19,2]);
$rawBefore=$db->query("SELECT * FROM calculation_lines WHERE code='M:protected'")->fetch(PDO::FETCH_ASSOC);
$directBefore=$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
$protectedAi=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([$change('protected','quantity','17')]));
$before=$token();$p=$protectedAi->suggest(7,1,'quantity','Brongebonden aantal',['line_ids'=>['protected']],$before)['proposals'][0];
$protectedAi->review(7,1,$p['id'],'apply','Aantal handmatig bevestigd',$before);
$rawAfter=$db->query("SELECT * FROM calculation_lines WHERE code='M:protected'")->fetch(PDO::FETCH_ASSOC);$protected=$line('protected');
foreach (['id','unit','price_source_type','office_source_id','source_reference','source_supplier','source_unit_price','source_price_date','source_document_id','calc_quantity_source_ref'] as $field)
    $check($rawAfter[$field]===$rawBefore[$field],'AI changed immutable field '.$field);
$details=json_decode($protected['source_details'],true,512,JSON_THROW_ON_ERROR);
$check($protected['cost_components']===$components&&$details['supplier_article_id']===77&&$details['price_id']===3&&$details['price']==='4.0000','Article evidence or secondary components lost');
$check($protected['heading_id']===$heading&&$protected['source_building_id']===41&&$protected['building_element_id']===19&&$protected['building_element_revision']===2,'Heading or building source lost');
$check($protected['rule_type']==='option'&&$protected['vat_percent']==='9.00'&&!$protected['reviewed']&&$protected['direct_total']==='0.00000000'&&$protected['option_total']==='255.00000000','Option/VAT semantics or review invalidation differs');
$check($db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn()===$directBefore&&$db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn()==='16.0000','Option or AI override changed financial/physical baseline');

$repo->save(1,7,'adjustable','other','Verrekenbare handmatige regel',16,200,null,$rights,$token(),'Fictieve verrekening','16.0000','2.0000','st');
$repo->saveLineProperties(1,7,'adjustable',['rule_type'=>'adjustable','actual_quantity'=>'19.5000','vat_percent'=>'0','reviewed'=>'1'],$rights,$token());
$adjustableAi=new OfficeCalcAiAssistant($db,$rights,static fn()=>$answer([$change('adjustable','quantity','17')]));
$before=$token();$p=$adjustableAi->suggest(7,1,'quantity','Contractaantal',['line_ids'=>['adjustable']],$before)['proposals'][0];
$adjustableAi->review(7,1,$p['id'],'apply','Contractaantal bevestigd',$before);
$adjustable=$line('adjustable');
$check($adjustable['quantity_decimal']==='17.0000'&&$adjustable['actual_quantity']==='19.5000'&&$adjustable['effective_quantity']==='19.5000'&&$adjustable['rule_type']==='adjustable'&&$adjustable['vat_percent']==='0.00'&&!$adjustable['reviewed'],'Manual optional rule metadata reset');

// The general save path cannot preserve other legacy price-source types. The
// AI boundary therefore offers advice only and refuses scalar writes for them.
foreach (['supplier_quote','recipe'] as $sourceType) {
    $db->prepare("UPDATE calculation_lines SET price_source_type=? WHERE code='M:protected'")->execute([$sourceType]);
    $unsupportedAi=new OfficeCalcAiAssistant($db,$rights,static function($actor,$draft,$task)use($check,$answer,$change):array {
        $context=json_decode($task,true,512,JSON_THROW_ON_ERROR);
        $check($context['lines'][0]['allowed_fields']===[],'Unsupported source advertised mutable fields');
        return $answer([$change('protected','quantity','18')]);
    });
    $before=$token();$proposalCount=$count('office_calc_ai_proposals');
    $deny(fn()=>$unsupportedAi->suggest(7,1,'review','Alleen bronadvies',['line_ids'=>['protected']],$before),'Unsupported source could be overwritten');
    $check($token()===$before&&$count('office_calc_ai_proposals')===$proposalCount,'Rejected source candidate changed canonical or proposal state');
}
echo "OfficeCalcAiAssistantTest PASS\n";
