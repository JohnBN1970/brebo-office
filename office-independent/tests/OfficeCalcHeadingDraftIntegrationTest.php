<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCrmDraftLineRepository.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcDraftCollaboration.php';
use Brebo\Office\Calculation\{OfficeCalcCrmDraftLineRepository,OfficeCalcDraftCollaboration};
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([
    'CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,username TEXT,active INTEGER,can_edit_crm INTEGER)',
    'CREATE TABLE office_crm_opportunities(id INTEGER PRIMARY KEY,revision INTEGER,stage TEXT,status TEXT)',
    'CREATE TABLE office_calc_crm_drafts(id INTEGER PRIMARY KEY,opportunity_id INTEGER,crm_revision INTEGER,project_id INTEGER,created_by INTEGER,calculation_id INTEGER UNIQUE)',
    'CREATE TABLE calculations(id INTEGER PRIMARY KEY AUTOINCREMENT,office_project_id INTEGER,office_calculation_id INTEGER UNIQUE,code TEXT UNIQUE,title TEXT,status TEXT)',
    'CREATE TABLE calculation_versions(id INTEGER PRIMARY KEY AUTOINCREMENT,calculation_id INTEGER,version_no INTEGER,status TEXT,direct_cost NUMERIC DEFAULT 0)',
    'CREATE TABLE calculation_lines(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,parent_id INTEGER,sort_order INTEGER,line_type TEXT,code TEXT,description TEXT,unit TEXT,quantity NUMERIC,labour_unit_cost NUMERIC DEFAULT 0,material_unit_cost NUMERIC DEFAULT 0,equipment_unit_cost NUMERIC DEFAULT 0,subcontracting_unit_cost NUMERIC DEFAULT 0,other_unit_cost NUMERIC DEFAULT 0)',
    'CREATE TABLE office_calc_crm_draft_collaborators(draft_id INTEGER,operator_id INTEGER,granted_by INTEGER,PRIMARY KEY(draft_id,operator_id))',
    'CREATE TABLE office_calc_crm_draft_changes(id INTEGER PRIMARY KEY AUTOINCREMENT,draft_id INTEGER,actor_id INTEGER,event_kind TEXT,reason TEXT,before_json TEXT,after_json TEXT,content_hash TEXT,created_at TEXT)',
    'CREATE TABLE office_calc_version_headings(id INTEGER PRIMARY KEY AUTOINCREMENT,version_id INTEGER,code_system TEXT,heading_code TEXT,title TEXT,sort_order INTEGER,UNIQUE(version_id,code_system,heading_code))',
    'CREATE TABLE office_calc_heading_line_links(heading_id INTEGER,calculation_line_id INTEGER PRIMARY KEY)',
] as $sql) $db->exec($sql);
$db->exec("INSERT INTO office_operator_accounts VALUES(7,'Calculator',1,1),(8,'No rights',1,1);
    INSERT INTO office_crm_opportunities VALUES(11,4,'proposal','open');
    INSERT INTO office_calc_crm_drafts VALUES(1,11,4,NULL,7,101)");
foreach (['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
$repo = new OfficeCalcCrmDraftLineRepository($db);
$audit = new OfficeCalcDraftCollaboration($db);
$rights = static fn(PDO $db, int $actor, int $opportunity): bool => $actor === 7 && $opportunity === 11;
$token = static fn(): string => $audit->token($audit->state(1));
$expect = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$reject = static function(callable $action, string $message): void {
    try { $action(); } catch (DomainException) { return; }
    throw new RuntimeException($message);
};
$firstToken = $token();
$reject(fn() => $repo->addHeading(1,8,'nlsfb','31','Kozijnen',$rights,$firstToken), 'Unauthorized heading created');
$heading = $repo->addHeading(1,7,'nlsfb','31','Kozijnen',$rights,$firstToken);
$expect($heading > 0 && count($audit->state(1)['headings']) === 1, 'Heading not in audited canonical state');
$reject(fn() => $repo->addHeading(1,7,'free','A','Oude revisie',$rights,$firstToken), 'Stale heading write accepted');
$reject(fn() => $repo->addHeading(1,7,'nlsfb','31','Dubbel',$rights,$token()), 'Duplicate heading accepted');
$repo->save(1,7,'window','material','Kozijn',1,12345,null,$rights,$token(),'Kozijn toegevoegd','1','123.45','st');
$cost = $db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
$old = $token();
$repo->assignHeading(1,7,'window',$heading,$rights,$old);
$line = $repo->list(1,7,$rights)[0];
$expect($line['heading_id'] === $heading && $line['heading_code'] === '31' && $line['heading_system'] === 'nlsfb', 'Assigned classification not returned to workbench');
$expect($db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn() === $cost, 'Classification altered financial totals');
$reject(fn() => $repo->assignHeading(1,7,'window',null,$rights,$old), 'Stale assignment accepted');
$reject(fn() => $repo->assignHeading(1,8,'window',null,$rights,$token()), 'Unauthorized assignment accepted');
$db->exec("INSERT INTO office_calc_version_headings(version_id,code_system,heading_code,title,sort_order) VALUES(99,'stabu','32','Andere versie',1)");
$foreign = (int)$db->lastInsertId();
$reject(fn() => $repo->assignHeading(1,7,'window',$foreign,$rights,$token()), 'Cross-version heading assignment');
$repo->assignHeading(1,7,'window',null,$rights,$token());
$expect($repo->list(1,7,$rights)[0]['heading_id'] === null, 'Clearing assignment failed');
$repo->assignHeading(1,7,'window',$heading,$rights,$token());
$event = $audit->history(1,7,$rights)[0];
$detail = $audit->detail(1,7,(int)$event['id'],$rights);
$after = json_decode($detail['after_json'], true, 512, JSON_THROW_ON_ERROR);
$expect(count($after['heading_links']) === 1 && (int)$after['heading_links'][0]['heading_id'] === $heading, 'Heading assignment audit incomplete');
$repo->remove(1,7,'window',$token(),'Kozijn vervallen',$rights);
$expect((int)$db->query('SELECT COUNT(*) FROM office_calc_heading_line_links')->fetchColumn() === 0, 'Deleted row left orphaned heading link');
$before = $token();
$db->exec("CREATE TRIGGER reject_heading_audit BEFORE INSERT ON office_calc_crm_draft_changes BEGIN SELECT RAISE(ABORT,'audit failure'); END");
$failed = false;
try { $repo->addHeading(1,7,'free','T','Terugrollen',$rights,$before); } catch (PDOException) { $failed = true; }
$expect($failed && $token() === $before, 'Heading edit committed without audit');
$db->exec("DROP TRIGGER reject_heading_audit; UPDATE calculation_versions SET status='accepted'");
$reject(fn() => $repo->addHeading(1,7,'free','LOCK','Geblokkeerd',$rights,$token()), 'Accepted version heading altered');
echo "OFFICE_CALC_HEADING_DRAFT_INTEGRATION=PASS\n";
