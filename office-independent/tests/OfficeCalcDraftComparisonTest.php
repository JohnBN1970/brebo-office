<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftComparison.php';
use Brebo\Office\Calculation\{OfficeCalcDraftComparison,OfficeCalcDraftCollaboration};

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT)',
    'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT,general_cost_pct TEXT,risk_pct TEXT,profit_pct TEXT,commercial_adjustment TEXT,sales_price TEXT)',
    'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,calc_labor_norm TEXT,calc_labor_hours TEXT,calc_labor_hourly_rate TEXT,source_details TEXT)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER,PRIMARY KEY(draft_id,operator_id))',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'CREATE TABLE office_calc_version_headings(id INTEGER PRIMARY KEY,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER)',
    'CREATE TABLE office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER)',
    'CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT)'
] as $sql) $db->exec($sql);
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Owner',1,1),(8,'Editor',1,1),(9,'Inactive',0,1),(10,'Outsider',1,1);
INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open');
INSERT INTO office_calc_crm_drafts VALUES(1,11,1,NULL,7,101),(2,11,1,NULL,10,102);
INSERT INTO calculations VALUES(501,NULL,101,'draft'),(502,NULL,102,'draft');
INSERT INTO calculation_versions VALUES(601,501,1,'draft','1334.6034','10','5','20','0','1960'),(602,502,1,'draft','0','0','0','0','0','0');
INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8,7);
INSERT INTO office_calc_version_headings VALUES(1,601,'STABU','31','Kozijnen',1);
INSERT INTO office_calc_heading_line_links VALUES(1,701);
INSERT INTO office_calc_recipe_commercial_overrides VALUES(601,'windows',NULL,NULL,'0');
INSERT INTO calculation_lines VALUES(701,601,1,'item','L:windows','Kozijnen','st','16','65','0.4050','4','6','8','1.25','20','52','{}'),
 (702,601,2,'item','M:remove','Vervallen materiaal','st','1','0','0.1234','0','0','0',NULL,NULL,NULL,'{}')");
foreach (['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$audit=new OfficeCalcDraftCollaboration($db);
$service=new OfficeCalcDraftComparison($db);
$rights=static fn(PDO $db,int $actor,int $opportunity):bool=>$opportunity===11;
$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$reject=static function(callable $fn,string $why)use($expect):void{$failed=false;try{$fn();}catch(DomainException){$failed=true;}$expect($failed,$why);};
$record=static function(string $reason,?array $before=null,int $draft=1)use($db,$audit):int{
    $state=$audit->state($draft);$db->beginTransaction();$audit->record($draft,7,'revision_saved',$reason,$before??$state,$state);$db->commit();return (int)$db->lastInsertId();
};
$first=$record('Controle zestien kozijnen');$old=$audit->state(1);
$db->exec("UPDATE calculation_lines SET quantity='17',labour_unit_cost='82.5',material_unit_cost='0.4155',equipment_unit_cost='5',subcontracting_unit_cost='7',other_unit_cost='9',calc_labor_norm='1.5',calc_labor_hours='25.5',calc_labor_hourly_rate='55',code='M:windows' WHERE id=701;
 DELETE FROM calculation_lines WHERE id=702;
 INSERT INTO calculation_lines VALUES(703,601,2,'item','M:new','Nieuw materiaal','st','2','0','10','0','0','0',NULL,NULL,NULL,'{}');
 UPDATE calculation_versions SET direct_cost='1786.5635',general_cost_pct='12',sales_price='2500.55' WHERE id=601;
 UPDATE office_calc_recipe_commercial_overrides SET profit_pct=NULL WHERE version_id=601");
$db->prepare('UPDATE calculation_lines SET description=? WHERE id=701')->execute(['Kozijnen <script>alert(1)</script>']);
$second=$record('Nieuwe norm en bronprijs',$old);
$immutable=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes WHERE id='.$first)->fetch(PDO::FETCH_ASSOC);
$model=$service->read(1,7,$rights,'revision:'.$first,'revision:'.$second);
$expect($model['counts']===['added'=>1,'removed'=>1,'changed'=>1,'unchanged'=>0],'Added, removed and primary cost reclassification use stable canonical IDs');
$expect($model['totals']['material']===['label'=>'Materiaal','before'=>'6.60340000','after'=>'27.06350000','difference'=>'20.46010000'],'Five component totals use exact captured decimal quantities and prices');
$line=$model['rows'][0];
$expect($line['before']['values']['Arbeidsnorm (uur per eenheid)']==='1.25000000'&&$line['after']['values']['Arbeidsuren']==='25.50000000'&&$line['after']['values']['Uurtarief']==='55.00000000','Norm, hours and hourly rate are preserved independently');
$expect($model['overrides'][2]['before']==='0.00000000'&&$model['overrides'][2]['after']==='Centraal percentage','Explicit zero differs from inheritance');
$expect($service->read(1,8,$rights,'revision:'.$second,'current')['counts']['changed']===0,'Authorized collaborator compares live current values');
$expect($db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes WHERE id='.$first)->fetch(PDO::FETCH_ASSOC)===$immutable,'Comparison is read-only and old revisions remain immutable');
$reject(fn()=>$service->read(1,10,$rights),'An opportunity callback cannot grant another draft history');
$reject(fn()=>$service->read(1,9,$rights),'Inactive account denied');
$reject(fn()=>$service->read(1,7,static fn()=>false),'CRM authorization enforced');
$other=$record('Andere calculatie',null,2);
$reject(fn()=>$service->read(1,7,$rights,'revision:'.$other),'A different draft event cannot be selected');
$reject(fn()=>$service->read(1,7,$rights,'revision:1 OR 1=1'),'Only strict selectors accepted');
$bad=$immutable['after_json'].' ';
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=? WHERE id=?')->execute([$bad,$first]);
$reject(fn()=>$service->read(1,7,$rights,'revision:'.$first),'Hash mismatch fails closed');
$bad=json_decode($immutable['after_json'],true,64,JSON_THROW_ON_ERROR);$bad['calculation']['id']=502;$bad=json_encode($bad,JSON_THROW_ON_ERROR);
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=?,content_hash=? WHERE id=?')->execute([$bad,hash('sha256',$bad),$first]);
$reject(fn()=>$service->read(1,7,$rights,'revision:'.$first),'Valid hash does not bypass canonical identity');
$bad=json_decode($immutable['after_json'],true,64,JSON_THROW_ON_ERROR);$bad['lines'][0]['version_id']=602;$bad=json_encode($bad,JSON_THROW_ON_ERROR);
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=?,content_hash=? WHERE id=?')->execute([$bad,hash('sha256',$bad),$first]);
$reject(fn()=>$service->read(1,7,$rights,'revision:'.$first),'A foreign version line fails closed');
$db->prepare('UPDATE office_calc_crm_draft_changes SET after_json=?,content_hash=? WHERE id=?')->execute([$immutable['after_json'],$immutable['content_hash'],$first]);

$historical=json_decode($immutable['after_json'],true,64,JSON_THROW_ON_ERROR);
unset($historical['commercial_overrides'],$historical['headings'],$historical['heading_links']);
$gaps=OfficeCalcDraftComparison::compareStates($historical,$audit->state(1));
$expect(count($gaps['warnings'])===2&&$gaps['overrides'][2]['before']==='Niet vastgelegd','Missing historical metadata is unknown, never silently zero or inherited');
$rules=$audit->state(1);$rules['lines'][0]['source_details']=json_encode(['_office_rule_v1'=>['type'=>'option']],JSON_THROW_ON_ERROR);
$ruled=OfficeCalcDraftComparison::compareStates($audit->state(1),$rules);
$expect($ruled['rows'][0]['after']['total']==='0.00000000'&&$ruled['rows'][0]['after']['costs']['labor']['unit']==='82.50000000','Options preserve price evidence and contribute no base cost');
$rules['lines'][0]['source_details']=json_encode(['_office_rule_v1'=>['type'=>'adjustable','actual_quantity'=>'1.2345']],JSON_THROW_ON_ERROR);
$ruled=OfficeCalcDraftComparison::compareStates($audit->state(1),$rules);
$expect($ruled['rows'][0]['after']['costs']['material']['total']==='0.51293475','Adjustment quantities share the canonical exact rule projection');

// Across versions, canonical row IDs differ. Unique logical codes preserve useful matches.
$version=$audit->state(1);$version['version']['id']=603;$version['version']['version_no']=2;
foreach($version['lines'] as &$row){$row['id']+=100;$row['version_id']=603;}unset($row);
foreach($version['heading_links'] as &$link)$link['calculation_line_id']+=100;unset($link);
$across=OfficeCalcDraftComparison::compareStates($audit->state(1),$version);
$expect($across['counts']['unchanged']===2&&$across['counts']['added']===0,'Different version IDs match unique stable logical line identities');
$reordered=$audit->state(1);$reordered['lines'][0]['sort_order']=9;
$orderComparison=OfficeCalcDraftComparison::compareStates($audit->state(1),$reordered);
$expect($orderComparison['counts']['changed']===1&&$orderComparison['rows'][0]['fields'][0]['field']==='Volgorde','A block position change remains visible even when all financial values stay equal');
for($i=0;$i<52;$i++)$record('Historisch moment '.$i);
$page=$service->read(1,7,$rights,'revision:'.$first,'current',2);
$expect($page['pages']===2&&$page['page']===2&&$page['history_count']===54,'All historical registrations remain accessible through paging');
$firstPage=$service->read(1,7,$rights,'revision:'.$first,'current',1);
$expect(count(array_filter($firstPage['options'],static fn($option)=>$option['selector']==='revision:'.$first))===1,'Selected older revisions remain in the selector outside the current page');

$comparison=$model;$comparisonError='';$draft=1;$workbenchUrl='/office-test/calculatie/samenwerken';$h=static fn(mixed $value):string=>htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$_GET=[];ob_start();require __DIR__.'/../public/office-calc-crm-comparison-panel.php';$html=ob_get_clean();
$expect(str_contains($html,'name="compare_from"')&&str_contains($html,'name="compare_to"')&&str_contains($html,'Van en naar omwisselen'),'Two revision selectors and swap action render');
$expect(str_contains($html,'&lt;script&gt;alert(1)&lt;/script&gt;')&&!str_contains($html,'<script>')&&!str_contains($html,'<style>'),'Historical user content is escaped and obeys external-only CSP');
$expect(str_contains($html,'Arbeidsnorm')&&str_contains($html,'Eenheidsprijs van')&&str_contains($html,'Receptpercentages'),'Complete calculation evidence renders in the comparison');
$db->exec("UPDATE calculation_versions SET status='accepted' WHERE id=601");
$accepted=$record('Vastgestelde versie binnen hetzelfde concept');
$db->exec("INSERT INTO calculation_versions SELECT 603,calculation_id,2,'draft',direct_cost,general_cost_pct,risk_pct,profit_pct,commercial_adjustment,sales_price FROM calculation_versions WHERE id=601;
INSERT INTO calculation_lines SELECT id+100,603,sort_order,line_type,code,description,unit,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost,calc_labor_norm,calc_labor_hours,calc_labor_hourly_rate,source_details FROM calculation_lines WHERE version_id=601");
$acceptedComparison=$service->read(1,7,$rights,'revision:'.$accepted,'current');
$expect($acceptedComparison['from']['state']['version']['status']==='accepted'&&(int)$acceptedComparison['to']['state']['version']['version_no']===2&&$acceptedComparison['counts']['added']===0&&$acceptedComparison['counts']['removed']===0,'A captured accepted version of the same authorized calculation remains comparable to its next version');
$db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=1 AND operator_id=8');
$reject(fn()=>$service->read(1,8,$rights),'Revocation immediately denies all historical revisions');
$db->exec("UPDATE office_crm_opportunities SET status='closed' WHERE id=11");
$reject(fn()=>$service->read(1,7,$rights),'Closed Deal is outside existing draft ACL');
echo "OFFICE_CALC_DRAFT_COMPARISON=PASS\n";
