<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCommercialRepository.php';
use Brebo\Office\Calculation\{OfficeCalcCommercialRepository,OfficeCalcDraftCollaboration};

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT);
CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER);
CREATE TABLE calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,code TEXT,title TEXT,status TEXT);
CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost TEXT,general_cost_pct TEXT DEFAULT '0',risk_pct TEXT DEFAULT '0',profit_pct TEXT DEFAULT '0',commercial_adjustment TEXT DEFAULT '0',sales_price TEXT,commercial_method TEXT DEFAULT 'tail_costs',single_margin_pct TEXT DEFAULT '0');
CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,quantity TEXT,labour_unit_cost TEXT DEFAULT '0',material_unit_cost TEXT DEFAULT '0',equipment_unit_cost TEXT DEFAULT '0',subcontracting_unit_cost TEXT DEFAULT '0',other_unit_cost TEXT DEFAULT '0',source_details TEXT);
CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER);
CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT);
CREATE TABLE office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT,margin_pct TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(version_id,recipe_instance_id));
CREATE TABLE office_calc_line_commercial_overrides(version_id INTEGER,calculation_line_id INTEGER,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT,margin_pct TEXT,updated_by INTEGER,updated_at TEXT,PRIMARY KEY(version_id,calculation_line_id));
INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1),(9,1,1);
INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open'),(12,1,'proposal','open');
INSERT INTO office_calc_crm_drafts VALUES(1,11,1,NULL,7,101),(2,12,1,NULL,9,102);
INSERT INTO calculations VALUES(1,NULL,101,'CRM-1','Calculatie','draft'),(2,NULL,102,'CRM-2','Ander','draft');
INSERT INTO calculation_versions(id,calculation_id,version_no,status,direct_cost) VALUES(1,1,1,'draft','1100.00000000'),(2,2,1,'draft','10.00000000');
INSERT INTO calculation_lines(id,version_id,sort_order,line_type,code,description,quantity,material_unit_cost,source_details) VALUES
(10,1,1,'item','M:r1','Kozijnen','1','1000','{\"_office_recipe_v1\":{\"instance_id\":\"r1\",\"name\":\"Kozijnen\"}}'),
(20,1,2,'item','M:loose','Afvoer','1','100',NULL),
(30,2,1,'item','M:other','Ander','1','10',NULL);
");
foreach(['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
$repo=new OfficeCalcCommercialRepository($db);
$rights=static fn(PDO $db,int $actor,int $deal):bool=>$actor===7 && $deal===11;
$assert=static function(bool $truth,string $why):void{if(!$truth)throw new RuntimeException('CALC_MARGIN_REPOSITORY: '.$why);};
$reject=static function(callable $run,string $why)use($assert):void{
    try{$run();}catch(DomainException){return;}
    $assert(false,$why);
};
// An existing issued tail-price snapshot stays byte-identical after the
// additive method schema is activated without changing commercial settings.
$db->beginTransaction();$tailAfterMigration=$repo->snapshotForVersion(1);$db->commit();
putenv('OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED=disabled');
$db->beginTransaction();$tailBeforeActivation=$repo->snapshotForVersion(1);$db->commit();
$assert($tailBeforeActivation===$tailAfterMigration,
    'Activating the new schema alone must not alter historical tail snapshots');
putenv('OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED=enabled');
$state=$repo->read(1,7,$rights);
$assert($state['method']==='tail_costs'&&$state['totals']['sale_cents']===110000,'Existing version defaults to original tail method');
$state=$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','adjustment'=>'0','method'=>'single_margin','margin'=>'20'],$rights,$state['token'],'Marge kiezen');
$assert($state['method']==='single_margin'&&$state['single_margin']==='20.00'
    && $state['totals']['margin_cents']===22000
    && $state['totals']['ak_cents']===0&&$state['totals']['risk_cents']===0&&$state['totals']['profit_cents']===0
    && $state['totals']['sale_cents']===132000,'Margin excludes all tail layers');
$initialHash=null;
$db->beginTransaction();$initialHash=$repo->snapshotForVersion(1)['source_hash'];$db->commit();
$stale=$state['token'];
$state=$repo->saveRecipeOverrides(1,7,'r1',['margin'=>'10'],$rights,$state['token'],'Afwijkend recept');
$assert($state['totals']['sale_cents']===122000
    && $state['recipes']['r1']['inherited']['margin']===false
    && $state['recipes']['r1']['rates_basis_points']['margin']===1000,
    'Recipe inherits all else, but overrides margin');
$state=$repo->saveLineOverrides(1,7,20,['margin'=>'0'],$rights,$state['token'],'Losse regel zonder marge');
$assert($state['totals']['sale_cents']===120000
    && $state['non_recipe_lines'][20]['rates_basis_points']['margin']===0,
    'Loose line can override commercial margin to explicitly zero');
$assert((int)$db->query('SELECT COUNT(*) FROM office_calc_line_commercial_overrides')->fetchColumn()===1,
    'One version/line override row, no copied costs');
$reject(fn()=>$repo->saveLineOverrides(1,7,30,['margin'=>'4'],$rights,$state['token']),
    'Foreign calculation line cannot receive override');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'tail_costs'],$rights,$stale),
    'Stale commercial revision rejected');
$state=$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'tail_costs'],$rights,$state['token'],'Terug naar staart');
$assert($state['method']==='tail_costs'&&!isset($state['totals']['margin_cents'])
    && $state['totals']['ak_cents']>0&&$state['totals']['risk_cents']>0&&$state['totals']['profit_cents']>0,
    'Return to tail restores preserved AK/risk/profit and never double counts margin');
$state=$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'single_margin','margin'=>'15'],$rights,$state['token'],'Nieuwe marge');
$assert($state['totals']['sale_cents']===120000,'Part overrides survive method switch without resetting');
$db->beginTransaction();$snapshot=$repo->snapshotForVersion(1);$db->commit();
$assert($snapshot['method']==='single_margin'&&$snapshot['single_margin_pct']==='15.00'
    && $snapshot['amount_ex_vat_cents']===120000
    && $snapshot['source_hash']!==$initialHash,'Exact quotation snapshot locks method, parts and source hash');
$before=$repo->read(1,7,$rights);
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'single_margin','margin'=>'101'],$rights,$before['token']),'Over-100 margin rejected');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'both'],$rights,$before['token']),'Simultaneous methods rejected');
$reject(fn()=>$repo->saveDefaults(1,7,['ak'=>'8','risk'=>'3','profit'=>'5','method'=>'single_margin','margin'=>'15','adjustment'=>'-99999'],$rights,$before['token']),'Negative sale rejected');
$assert($repo->read(1,7,$rights)===$before,'Failed write leaves canonical state intact');
$db->exec("CREATE TRIGGER deny_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit fail'); END");
$failed=false;
try{$repo->saveLineOverrides(1,7,20,['margin'=>'5'],$rights,$before['token']);}catch(PDOException){$failed=true;}
$assert($failed&&$repo->read(1,7,$rights)===$before,'Audit failure atomically rolls back part override');
$db->exec('DROP TRIGGER deny_audit');
$db->exec("UPDATE calculation_versions SET status='locked' WHERE id=1");
$locked=$repo->read(1,7,$rights);
$reject(fn()=>$repo->saveLineOverrides(1,7,20,['margin'=>'3'],$rights,$locked['token']),'Locked version cannot change commercial part');
putenv('OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED=disabled');
$reject(fn()=>$repo->read(1,7,$rights),'Disabled schema gate cannot silently price a margin version as tail');
echo "CALC_MARGIN_REPOSITORY_VERSION_REVISIONS=PASS\n";
