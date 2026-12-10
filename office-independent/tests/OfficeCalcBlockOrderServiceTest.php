<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcBlockOrderService.php';
use Brebo\Office\Calculation\{OfficeCalcBlockOrderService, OfficeCalcDraftCollaboration, OfficeCalcDraftConflict};

$assert = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reject = static function(callable $fn, string $message) use ($assert): void { try { $fn(); } catch (DomainException) { return; } $assert(false, $message); };
foreach (['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED',
    'OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED','OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach ([
    'office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER)',
    'office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER,PRIMARY KEY(draft_id,operator_id))',
    'office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'calculations(id INTEGER PRIMARY KEY,office_project_id INTEGER,office_calculation_id INTEGER,status TEXT)',
    'calculation_versions(id INTEGER PRIMARY KEY,calculation_id INTEGER,version_no INTEGER,status TEXT,locked_at TEXT,direct_cost TEXT,sales_price TEXT)',
    'calculation_lines(id INTEGER PRIMARY KEY,version_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity TEXT,labour_unit_cost TEXT,material_unit_cost TEXT,equipment_unit_cost TEXT,subcontracting_unit_cost TEXT,other_unit_cost TEXT,price_source_type TEXT,source_details TEXT)',
    'office_calc_version_headings(id INTEGER PRIMARY KEY,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER,parent_heading_id INTEGER)',
    'office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER PRIMARY KEY)',
    'office_calc_recipe_commercial_overrides(version_id INTEGER,recipe_instance_id TEXT,ak_pct TEXT,risk_pct TEXT,profit_pct TEXT)',
    'office_calc_line_building_sources(calculation_line_id INTEGER PRIMARY KEY,building_id INTEGER,building_element_id INTEGER,building_element_revision INTEGER)',
    'office_quotation_versions(quotation_id INTEGER,version INTEGER,snapshot_json TEXT,snapshot_sha256 TEXT)',
] as $schema) $db->exec('CREATE TABLE '.$schema);
$db->exec("INSERT INTO office_operator_accounts VALUES (7,'Maker',1,1),(8,'Collega',1,1),(9,'Geen CRM',1,0),(10,'Andere gebruiker',1,1),(11,'Inactief',0,1)");
$db->exec("INSERT INTO office_crm_opportunities VALUES (11,1,'proposal','open'),(22,1,'proposal','open')");
$db->exec('INSERT INTO office_calc_crm_drafts VALUES (1,11,1,NULL,7,101),(2,22,1,NULL,10,102)');
$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES (1,8,7),(1,9,7),(1,11,7)');
$db->exec("INSERT INTO calculations VALUES (1,NULL,101,'draft'),(2,NULL,102,'draft')");
$db->exec("INSERT INTO calculation_versions VALUES (1,1,1,'draft',NULL,'100.12345678','111.14'),(2,2,1,'draft',NULL,'999.9999','999.99')");
$db->exec("INSERT INTO office_calc_version_headings VALUES
    (1,1,'free','ROOT','Hoofdgroep',10,NULL),(2,1,'free','A','Eindparagraaf A',20,1),
    (3,1,'free','B','Eindparagraaf B',30,1),(4,1,'free','SUB','Bovenliggende paragraaf',40,1),(5,1,'free','C','Eindparagraaf C',50,4),
    (20,2,'free','OTHER','Andere calculatie',10,NULL),(21,2,'free','OTHER-A','Andere eindparagraaf',20,20)");
$recipe = static fn(string $id): string => json_encode(['catalogue'=>['source'=>'reviewed','price'=>'12.3456'], '_office_recipe_v1'=>[
    'instance_id'=>$id,'name'=>'Recept '.$id,'source'=>['id'=>100,'revision'=>3],'input'=>['recipe_name'=>'Recept '.$id,
        'lines'=>[['key'=>'mat','unit_cost'=>'12.3456'],['key'=>'labor','unit_cost'=>'45.6789'],['key'=>'zero','manual_quantity'=>'0']]],
    'snapshot_hash'=>str_repeat('a',64)]], JSON_THROW_ON_ERROR);
$insert = $db->prepare('INSERT INTO calculation_lines VALUES(?,?,?,\'item\',?,?,?,?,?,?,?,?,?,?,?)');
$rows = [
    [1,1,10,'M:first','Losse eerste regel','st','2.5000','0.0000','12.3456','0.1000','0.0000','0.0000','manual','{"source":"historisch"}'],
    [2,1,20,'M:rcp-r1-mat','Materiaal','m','16.1234','0.0000','2.1234','0.0000','0.0000','0.0000','office',$recipe('r1')],
    [3,1,30,'L:rcp-r1-labor','Arbeid','uur','8.5000','45.6789','0.0000','0.0000','0.0000','0.0000','recipe',$recipe('r1')],
    [4,1,40,'M:rcp-r1-zero','Tijdelijk nul','st','0.0000','0.0000','7.8910','0.0000','0.0000','0.0000','recipe',$recipe('r1')],
    [5,1,50,'O:extra','Losse tweede regel','st','1.0000','0.0000','0.0000','0.0000','0.0000','3.5000','manual',null],
    [6,1,60,'M:rcp-r10-mat','Ander recept','st','5.0000','0.0000','2.0000','0.0000','0.0000','0.0000','recipe',$recipe('r10')],
    [7,1,70,'O:note','Toelichting','st','1.0000','0.0000','0.0000','0.0000','0.0000','0.0000','manual','{"_office_rule_v1":{"type":"note"}}'],
    [8,2,10,'M:foreign','Andere calculatie','st','999.0000','0.0000','99.0000','0.0000','0.0000','0.0000','manual',null],
];
foreach ($rows as $row) $insert->execute($row);
$db->exec('INSERT INTO office_calc_heading_line_links VALUES (2,1),(2,2),(2,3),(2,4),(3,5),(3,6),(21,8)');
$db->exec("INSERT INTO office_calc_recipe_commercial_overrides VALUES (1,'r1','5.50',NULL,'10.25')");
$db->exec('INSERT INTO office_calc_line_building_sources VALUES (2,1,100,3),(3,1,100,3),(4,1,100,3)');
$db->exec("INSERT INTO office_quotation_versions VALUES (1,1,'immutable historic quote','historic-hash')");
$rights = static fn(PDO $db, int $actor, int $deal): bool => in_array($actor, [7,8], true) && $deal === 11;
$service = new OfficeCalcBlockOrderService($db);
$audit = new OfficeCalcDraftCollaboration($db);
$token = static fn(): string => $audit->token($audit->state(1));
$financial = static function() use ($db): array {
    $rows = $db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) unset($row['sort_order']); unset($row);
    return [$rows, $db->query('SELECT * FROM calculation_versions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM office_calc_recipe_commercial_overrides')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM office_calc_line_building_sources ORDER BY calculation_line_id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM office_quotation_versions')->fetchAll(PDO::FETCH_ASSOC)];
};
$order = static fn(): array => array_map('intval', $db->query('SELECT id FROM calculation_lines WHERE version_id=1 ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN));
$model = $service->blocks(1,7,$rights);
$assert(array_column($model['blocks'],'key') === ['line:first','recipe:r1','line:extra','recipe:r10','line:note'], 'Canonical whole-block identities');
$assert($model['blocks'][1]['row_count'] === 3 && $model['blocks'][1]['line_ids'] === ['rcp-r1-mat','rcp-r1-labor','rcp-r1-zero'], 'All recipe rows including zero belong to one block');
$assert(array_column($model['headings'],'id') === [2,3,5], 'Only leaf paragraphs are targets');
$before = $financial(); $oldToken = $token();
$model = $service->move(1,7,'recipe:r1','line:first',2,$rights,$oldToken);
$assert($order() === [2,3,4,1,5,6,7], 'Whole recipe precedes loose row and preserves internal order');
$assert($financial() === $before && $model['token'] !== $oldToken && $model['token'] === $token(), 'Move must preserve all financial/source bytes and advance shared revision');
$event = $db->query('SELECT * FROM office_calc_crm_draft_changes ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$assert($event['event_kind'] === 'line_saved' && $event['actor_id'] === 7 && str_contains($event['reason'],'Volledig receptblok')
    && hash_equals($event['content_hash'], hash('sha256',$event['after_json'])), 'Move is auditable');
$stale = false; try { $service->move(1,7,'line:first',null,2,$rights,$oldToken); } catch (OfficeCalcDraftConflict) { $stale = true; }
$assert($stale, 'A stale user cannot overwrite block order');
$model = $service->move(1,8,'recipe:r1','recipe:r10',3,$rights,$token());
$assert($order() === [1,5,2,3,4,6,7], 'Collaborator can move whole recipe between paragraphs');
$links = $db->query('SELECT calculation_line_id,heading_id FROM office_calc_heading_line_links')->fetchAll(PDO::FETCH_KEY_PAIR);
$assert($links[2] === 3 && $links[3] === 3 && $links[4] === 3 && $links[1] === 2, 'Every subrow moves, unrelated row stays');
$beforeNoop = $token();
$assert($service->move(1,7,'recipe:r1','recipe:r10',3,$rights,$beforeNoop)['token'] === $beforeNoop, 'No-op does not invent a revision');
$model = $service->move(1,7,'line:note','recipe:r1',3,$rights,$token());
$assert($order() === [1,5,7,2,3,4,6] && $financial() === $before, 'Loose note shares recipe order without becoming financial');
$reject(fn()=>$service->move(1,7,'line:foreign',null,3,$rights,$token()), 'Cross-draft block accepted');
$reject(fn()=>$service->move(1,7,'recipe:r1',null,21,$rights,$token()), 'Cross-draft heading accepted');
$reject(fn()=>$service->move(1,7,'recipe:r1',null,1,$rights,$token()), 'Root heading accepted');
$reject(fn()=>$service->move(1,7,'recipe:r1',null,4,$rights,$token()), 'Non-leaf paragraph accepted');
$reject(fn()=>$service->move(1,7,'recipe:r1','line:first',3,$rights,$token()), 'Before block in another paragraph accepted');
$reject(fn()=>$service->move(1,7,'recipe:r1','recipe:r1',3,$rights,$token()), 'Self anchor accepted');
$reject(fn()=>$service->move(1,7,'line:rcp-r1-labor',null,3,$rights,$token()), 'Recipe subrow moved separately');
foreach ([9,10,11] as $actor) $reject(fn()=>$service->move(1,$actor,'recipe:r1',null,3,static fn()=>true,$token()), 'Unauthorized actor accepted');
$reject(fn()=>$service->blocks(1,7,static fn()=>false), 'Deal access ignored');
$assert($financial() === $before, 'Invalid moves changed financial bytes');

// Old individual assignments may have split a recipe. Whole-block movement fixes
// its classification explicitly, without deleting or rewriting any subrow.
$db->exec('UPDATE office_calc_heading_line_links SET heading_id=2 WHERE calculation_line_id=2');
$mixed = array_column($service->blocks(1,7,$rights)['blocks'],null,'key')['recipe:r1'];
$assert($mixed['heading_conflict'] && $mixed['heading_ids'] === [2,3], 'Split assignment must be visible');
$service->move(1,7,'recipe:r1',null,5,$rights,$token());
$assert((int)$db->query('SELECT COUNT(*) FROM office_calc_heading_line_links WHERE heading_id=5')->fetchColumn() === 3, 'Whole move repairs split recipe assignment');
$assert($financial() === $before, 'Repair changed immutable source or costs');

// Audit and source changes are one transaction, including all heading links.
$beforeFailure = $token(); $beforeOrder = $order();
$db->exec("CREATE TRIGGER reject_block_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
$failed = false; try { $service->move(1,7,'recipe:r1',null,3,$rights,$beforeFailure); } catch (PDOException) { $failed = true; }
$assert($failed && $token() === $beforeFailure && $order() === $beforeOrder && !$db->inTransaction(), 'Audit failure must roll back block and links');
$db->exec('DROP TRIGGER reject_block_audit');
$db->exec("UPDATE calculation_versions SET locked_at='2026-12-09' WHERE id=1");
$assert(!$service->blocks(1,7,$rights)['can_move'], 'Locked version must be visibly read-only');
$reject(fn()=>$service->move(1,7,'recipe:r1',null,3,$rights,$token()), 'Locked version moved');
$db->exec("UPDATE calculation_versions SET locked_at=NULL,status='approved' WHERE id=1");
$reject(fn()=>$service->move(1,7,'recipe:r1',null,3,$rights,$token()), 'Approved version moved');
$db->exec("UPDATE calculation_versions SET status='draft' WHERE id=1; UPDATE calculations SET status='locked' WHERE id=1");
$reject(fn()=>$service->move(1,7,'recipe:r1',null,3,$rights,$token()), 'Locked calculation moved');
$db->exec("UPDATE calculations SET status='draft' WHERE id=1");

// Reclassification cannot invalidate an existing financial allocation basis.
$distribution = json_encode(['_office_rule_v1'=>['type'=>'distributed','distribution'=>['basis'=>'direct_cost','targets'=>[2],'weights'=>[]]]],JSON_THROW_ON_ERROR);
$insert->execute([99,1,999,'O:distribution','Verdeling','st','1.0000','0.0000','0.0000','0.0000','0.0000','5.0000','manual',$distribution]);
$beforeInvalid = $token();
$reject(fn()=>$service->move(1,7,'line:first',null,null,$rights,$beforeInvalid), 'Move removed all distribution target basis');
$assert($token() === $beforeInvalid, 'Invalid distribution move was not rolled back');

// Reusing the same block position still repairs an interleaved old recipe.
$db->exec('DELETE FROM calculation_lines WHERE id=99');
$db->exec('UPDATE calculation_lines SET sort_order=1000 WHERE id=2; UPDATE calculation_lines SET sort_order=1002 WHERE id=3; UPDATE calculation_lines SET sort_order=1003 WHERE id=4; UPDATE calculation_lines SET sort_order=1001 WHERE id=5');
$db->exec('UPDATE office_calc_heading_line_links SET heading_id=5 WHERE calculation_line_id=5');
$service->move(1,7,'recipe:r1','line:extra',5,$rights,$token());
$repaired = $order(); $at = array_search(2,$repaired,true);
$assert(array_slice($repaired,$at,4) === [2,3,4,5], 'Historical interleaving must become one whole block even at the same first position');
$assert($financial() === $before, 'Contiguity repair changed financial source fields');
echo "OFFICE_CALC_BLOCK_ORDER_SERVICE_PASS\n";
