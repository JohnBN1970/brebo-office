<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCommercialRepository.php';
use Brebo\Office\Calculation\{OfficeCalcCommercialRepository,OfficeCalcDraftCollaboration,OfficeCalcDraftConflict};

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT);
CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER);
CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER,code TEXT,title TEXT,status TEXT);
CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT DEFAULT '0',general_cost_pct TEXT DEFAULT '0',risk_pct TEXT DEFAULT '0',profit_pct TEXT DEFAULT '0',commercial_adjustment TEXT DEFAULT '0',sales_price TEXT);
CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,quantity TEXT,labour_unit_cost TEXT DEFAULT '0',material_unit_cost TEXT DEFAULT '0',equipment_unit_cost TEXT DEFAULT '0',subcontracting_unit_cost TEXT DEFAULT '0',other_unit_cost TEXT DEFAULT '0',source_details TEXT);
CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER);
CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT);
CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(version_id,recipe_instance_id));
INSERT INTO office_operator_accounts VALUES(7,'Owner',1,1),(8,'Calculator',1,1),(9,'Other',1,1),(10,'Inactive',0,1);
INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open'),(12,1,'proposal','open');
INSERT INTO office_calc_crm_drafts VALUES(1,11,1,NULL,7,101),(2,12,1,NULL,9,102),(3,11,1,NULL,7,103);
INSERT INTO calculations VALUES(1,NULL,101,'CRM-1','Calculatie','draft'),(2,NULL,102,'CRM-2','Ander','draft');
INSERT INTO calculation_versions(id,calculation_id,version_no,status,direct_cost) VALUES(1,1,1,'draft','1300.00000000'),(2,2,1,'draft','50.00000000');
INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8,7);");
$insert=$db->prepare("INSERT INTO calculation_lines(id,version_id,sort_order,line_type,code,description,quantity,material_unit_cost,source_details) VALUES(?,?,?,'item',?,?,'1',?,?)");
foreach ([[1,1,'r1','Kozijnen','1000'],[2,1,'r2','Glas','200'],[3,1,null,'Algemene afvoer','100'],[4,2,'other','Ander recept','50']] as [$id,$version,$instance,$name,$amount]) {
    $meta=$instance===null?'':json_encode(['_office_recipe_v1'=>['instance_id'=>$instance,'name'=>$name]],JSON_THROW_ON_ERROR);
    $insert->execute([$id,$version,$id,'M:'.($instance??'single'),$name,$amount,$meta]);
}
foreach (['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$repo = new OfficeCalcCommercialRepository($db);
$collab = new OfficeCalcDraftCollaboration($db);
$rights = static fn(PDO $db,int $actor,int $deal):bool => $deal===11 && $collab->canEdit($actor,1);
$expect=static function(bool $value,string $message):void { if(!$value) throw new RuntimeException($message); };
$reject=static function(callable $action,string $message):void { try {$action();} catch (DomainException) {return;} throw new RuntimeException($message); };
$initial=$repo->read(1,7,$rights);
$expect($initial['defaults']===['ak'=>'0.00','risk'=>'0.00','profit'=>'0.00'] && $initial['totals']['sale_cents']===130000,'No unapproved production defaults');
$state=$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','adjustment'=>'-50'],$rights,$initial['token']);
$expect($state['recipes']['r1']['sale_cents']===116802 && $state['non_recipe_lines'][3]['sale_cents']===11680,'All canonical costs classified once');
$expect($state['totals']['sale_cents']===146842 && $state['sales_price']==='1468.42','Sequential recipe totals plus one correction');
$expect((string)$db->query('SELECT direct_cost FROM calculation_versions WHERE id=1')->fetchColumn()==='1300.00000000','Commercial changes preserve direct cost');
$expect((string)$db->query('SELECT sales_price FROM calculation_versions WHERE id=1')->fetchColumn()==='1468.42','Calculated sale persisted in canonical version');
$rules=[['id'=>'material','type'=>'percentage','label'=>'Materiaalopslag','basis'=>'components','components'=>['material'],'basis_points'=>1000]];
$preview=$repo->previewOrderedTail(1,8,$rules,$rights,$state['token']);
$expect($preview['direct_cents']===130000&&$preview['sale_cents']===143000&&$preview['components']['material']===130000,'Native preview uses actual canonical components, no legacy markup');
$expect($repo->read(1,7,$rights)===$state,'Preview must not persist price, configuration or revision');
$reject(fn()=>$repo->previewOrderedTail(1,9,$rules,$rights,$state['token']),'Unauthorized preview denied');
$reject(fn()=>$repo->previewOrderedTail(1,7,$rules,$rights,str_repeat('0',64)),'Stale preview denied');
$stale=$state['token'];
$state=$repo->saveRecipeOverrides(1,8,'r2',['risk'=>'6','ak'=>null,'profit'=>null],$rights,$state['token']);
$expect($state['recipes']['r2']['rates_basis_points']['risk']===600 && $state['recipes']['r2']['inherited']['ak'] && !$state['recipes']['r2']['inherited']['risk'],'Override and inheritance explicitly returned');
$expect($state['recipes']['r2']['sale_cents']===24041,'Recipe override applied without central double counting');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'9','risk'=>'3','profit'=>'5'],$rights,$stale),'Concurrent stale edit must conflict');
$state=$repo->saveDefaults(1,7,['ak'=>'10','risk'=>'4','profit'=>'5'],$rights,$state['token'],'Controle nieuwe prijsgrondslag');
$expect($state['recipes']['r1']['rates_basis_points']['risk']===400 && $state['recipes']['r2']['rates_basis_points']['risk']===600,'Central edit only changes inherited percentages');
$state=$repo->saveRecipeOverrides(1,7,'r2',['risk'=>''],$rights,$state['token']);
$expect($state['recipes']['r2']['inherited']['risk'] && $state['recipes']['r2']['rates_basis_points']['risk']===400,'Empty override resets to central');
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_recipe_commercial_overrides')->fetchColumn()===0,'All-reset metadata removed');
$event=$db->query('SELECT * FROM office_calc_crm_draft_changes ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$detail=json_decode($event['after_json'],true,512,JSON_THROW_ON_ERROR);
$expect($detail['commercial_change']['fields'][0]===['recipe_instance_id'=>'r2','field'=>'risk','old'=>'6.00','new'=>null] && !isset($detail['commercial_change']['comment']),'Audit keeps old/new and optional reason truly optional');
$expect((int)$event['actor_id']===7 && $event['created_at']!=='' && $detail['commercial_change']['version_id']===1,'Actor, time and version in revision evidence');
$reject(fn()=>$repo->saveRecipeOverrides(1,7,'other',['ak'=>'10'],$rights,$state['token']),'Cross-calculation recipe denied');
$reject(fn()=>$repo->read(1,9,$rights),'Foreign actor denied');
$reject(fn()=>$repo->read(1,10,$rights),'Inactive actor denied');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'101','risk'=>'0','profit'=>'0'],$rights,$state['token']),'Percentage over 100 denied');
$before=$state;
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'0','risk'=>'0','profit'=>'0','adjustment'=>'-9999'],$rights,$state['token']),'Negative final price denied');
$expect($repo->read(1,7,$rights)===$before,'Failed commercial write rolls back all settings');
$db->exec("CREATE TRIGGER fail_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
$failed=false;
try { $repo->saveRecipeOverrides(1,7,'r1',['profit'=>'9'],$rights,$state['token']); } catch(PDOException) { $failed=true; }
$expect($failed && $repo->read(1,7,$rights)===$before,'Audit failure atomically rolls back metadata and calculated sale');
$db->exec('DROP TRIGGER fail_audit');
$db->beginTransaction();
$snapshot=$repo->snapshotForVersion(1);
$expect($snapshot['amount_ex_vat_cents']===$state['totals']['sale_cents'] && strlen($snapshot['source_hash'])===64,'Exact protected quotation snapshot');
$db->commit();
$db->exec("UPDATE calculation_versions SET status='locked' WHERE id=1");
$locked=$repo->read(1,7,$rights);
$reject(fn()=>$repo->previewOrderedTail(1,7,$rules,$rights,$locked['token']),'Locked revision preview denied');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'1','risk'=>'1','profit'=>'1'],$rights,$locked['token']),'Locked version denied');
$db->exec("UPDATE calculation_versions SET status='draft',direct_cost='0.01000000',commercial_adjustment='0',general_cost_pct='0',risk_pct='0',profit_pct='0' WHERE id=1;
DELETE FROM calculation_lines WHERE version_id=1;
INSERT INTO calculation_lines(id,version_id,sort_order,line_type,code,description,quantity,material_unit_cost) VALUES(21,1,1,'item','M:cent1','Halve cent 1','1','0.0050'),(22,1,2,'item','M:cent2','Halve cent 2','1','0.0050')");
$fraction=$repo->read(1,7,$rights);
$basisRows=[
    ['quantity'=>'1','labour_unit_cost'=>'0.0050','material_unit_cost'=>'0.0050'],
    ['quantity'=>'1','material_unit_cost'=>'99.0000','source_details'=>'{"_office_rule_v1":{"type":"option","vat_percent":"21.00"}}'],
];
$basis=OfficeCalcCommercialRepository::orderedTailBasis($basisRows,'0.01000000');
$expect($basis['components']['labor']===1&&$basis['components']['material']===0&&array_sum($basis['components'])===1,'Component cents reconcile deterministically; options excluded');
$reject(fn()=>OfficeCalcCommercialRepository::orderedTailBasis($basisRows,'0.02'),'Non-reconciled direct basis denied');

$expect($fraction['totals']['direct_cents']===1 && array_sum(array_column($fraction['non_recipe_lines'],'direct_cents'))===1,'Fractional source costs reconcile to one canonical total');
$db->exec("UPDATE calculation_versions SET direct_cost='3' WHERE id=1");
$reject(fn()=>$repo->read(1,7,$rights),'Stale canonical direct cost blocks commercial output');
$emptyRights=static fn(PDO $db,int $actor,int $deal):bool=>$actor===7 && $deal===11;
$empty=$repo->read(3,7,$emptyRights);
$empty=$repo->saveDefaults(3,7,['ak'=>'8','risk'=>'3','profit'=>'5'],$emptyRights,$empty['token']);
$expect($empty['version_id']!==null && $empty['totals']['sale_cents']===0,'Central rates editable before first calculation row');
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=disabled');
$reject(fn()=>$repo->read(3,7,$emptyRights),'Unverified schema stays unavailable');
require_once __DIR__.'/../src/Calculation/OfficeCalcOrderedTailInput.php';
$formRows=[
    ['id'=>'s1','type'=>'percentage','label'=>' Arbeidsopslag ','basis'=>'components','components'=>['labor'],'percentage'=>'12,50','amount'=>'0'],
    ['id'=>'s2','type'=>'subtotal','label'=>'Tussenstand','basis'=>'direct','percentage'=>'0'],
    ['id'=>'s3','type'=>'percentage','label'=>'Korting','basis'=>'subtotal','subtotal_id'=>'s2','percentage'=>'-2,25'],
    ['id'=>'s4','type'=>'fixed','label'=>'Vast bedrag','amount'=>'-25,10'],
    ['id'=>'s5','type'=>'note','label'=>'Toelichting'],
];
$parsed=\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules($formRows);
$expect($parsed[0]===['id'=>'s1','type'=>'percentage','label'=>'Arbeidsopslag','basis'=>'components','basis_points'=>1250,'components'=>['labor']],'Dutch percentage conversion and exact component basis');
$expect($parsed[1]===['id'=>'s2','type'=>'subtotal','label'=>'Tussenstand']&&$parsed[2]['subtotal_id']==='s2'&&$parsed[2]['basis_points']===-225&&$parsed[3]['amount_cents']===-2510,'Subtotal reference and signed decimal conversion');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules([['id'=>'s1','type'=>'fixed','label'=>'X','amount'=>'1.000,00']]),'Thousands separator must not be interpreted as a different amount');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules([['id'=>'s1','type'=>'fixed','label'=>'X','amount'=>['1']]]),'Invalid field type denied');
$reject(fn()=>\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules(array_fill(0,51,$formRows[0])),'Preview row limit');
// An additive, explicitly gated version-local concept never changes sales price.
putenv('OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED=disabled');
$db->exec('ALTER TABLE calculation_versions ADD COLUMN ordered_tail_draft_json TEXT NULL');
$db->exec("UPDATE calculation_versions SET direct_cost='0.01000000' WHERE id=1");
$current=$repo->read(1,7,$rights);
$rule=[['id'=>'s1','type'=>'percentage','label'=>'Opslag','basis'=>'direct','basis_points'=>1000]];
$reject(fn()=>$repo->saveOrderedTailDraft(1,7,$rule,$rights,$current['token']),'Disabled ordered tail storage must reject');
putenv('OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED=enabled');
$current=$repo->read(1,7,$rights);
$price=$db->query('SELECT sales_price FROM calculation_versions WHERE id=1')->fetchColumn();
$saved=$repo->saveOrderedTailDraft(1,7,$rule,$rights,$current['token']);
$reopened=$repo->read(1,7,$rights);
$expect($reopened['ordered_tail_draft']===$rule&&$saved['token']===$reopened['token']&&$current['token']!==$saved['token'],'Saved definition reloads with advanced revision token');
$expect($db->query('SELECT sales_price FROM calculation_versions WHERE id=1')->fetchColumn()===$price,'Draft storage does not change commercial price');
$expect(\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::rules(\Brebo\Office\Calculation\OfficeCalcOrderedTailInput::formRows($rule))===$rule,'Round-trip stored rules');
$reject(fn()=>$repo->saveOrderedTailDraft(1,7,[],$rights,$current['token']),'Stale save denied');
$reject(fn()=>$repo->saveOrderedTailDraft(1,9,[],$rights,$saved['token']),'Foreign actor denied');
$db->exec("UPDATE calculation_versions SET status='locked' WHERE id=1");
$locked=$repo->read(1,7,$rights);
$reject(fn()=>$repo->saveOrderedTailDraft(1,7,[],$rights,$locked['token']),'Locked revision denied');
putenv('OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED=disabled');
echo "OFFICE_CALC_COMMERCIAL_REPOSITORY=PASS\n";
