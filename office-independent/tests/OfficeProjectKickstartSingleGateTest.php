<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Project/OfficeProjectKickstartPolicy.php';
require_once __DIR__.'/../src/Project/OfficeProjectKickstartRepository.php';

use Brebo\Office\Project\OfficeProjectKickstartPolicy;
use Brebo\Office\Project\OfficeProjectKickstartRepository;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "SKIP: pdo_sqlite unavailable\n");
    exit(0);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_project_start_dossiers (id INTEGER PRIMARY KEY, project_id INTEGER, scope_type TEXT, scope_id INTEGER, revision INTEGER, project_leader_user_id INTEGER, items_json TEXT, critical_open_points INTEGER, status TEXT)');
$db->exec('CREATE TABLE office_project_start_questions (dossier_id INTEGER, is_critical INTEGER, decision_text TEXT)');
$db->exec('CREATE TABLE office_project_start_approvals (id INTEGER PRIMARY KEY AUTOINCREMENT, dossier_id INTEGER, dossier_revision INTEGER, actor_user_id INTEGER, decision TEXT)');
$db->exec('CREATE TABLE office_project_memberships (project_id INTEGER, operator_id INTEGER, permission TEXT)');
$db->exec('CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY, active INTEGER)');
$items = array_fill_keys(OfficeProjectKickstartPolicy::REQUIRED_ITEMS, true);
$db->prepare("INSERT INTO office_project_start_dossiers VALUES (1,4,'project',0,3,10,?,0,'released')")->execute([json_encode($items, JSON_THROW_ON_ERROR)]);
$db->exec("INSERT INTO office_operator_accounts VALUES (10,1),(11,1)");
$db->exec("INSERT INTO office_project_memberships VALUES (4,10,'manage'),(4,11,'manage')");
$db->exec("INSERT INTO office_project_start_approvals (dossier_id,dossier_revision,actor_user_id,decision) VALUES (1,3,10,'approved_first')");
$single = new OfficeProjectKickstartRepository($db, 'single');
$four = new OfficeProjectKickstartRepository($db, 'four_eyes');
function allowed(callable $fn): void { $fn(); }
function blocked(callable $fn): void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Expected execution to be blocked');
}
allowed(fn() => $single->assertReleased(4,'project',0));
blocked(fn() => $four->assertReleased(4,'project',0));
$db->exec("INSERT INTO office_project_start_approvals (dossier_id,dossier_revision,actor_user_id,decision) VALUES (1,3,11,'approved_second')");
allowed(fn() => $four->assertReleased(4,'project',0));
$db->exec("UPDATE office_project_start_approvals SET actor_user_id=10 WHERE decision='approved_second'");
blocked(fn() => $four->assertReleased(4,'project',0));
$db->exec("UPDATE office_operator_accounts SET active=0 WHERE id=10");
blocked(fn() => $single->assertReleased(4,'project',0));
$db->exec("UPDATE office_operator_accounts SET active=1 WHERE id=10");
$db->exec("UPDATE office_project_start_approvals SET dossier_revision=2 WHERE decision='approved_first'");
blocked(fn() => $single->assertReleased(4,'project',0));
$db->exec("UPDATE office_project_start_approvals SET dossier_revision=3 WHERE decision='approved_first'");
$db->exec("INSERT INTO office_project_start_questions VALUES (1,1,'')");
blocked(fn() => $single->assertReleased(4,'project',0));
echo "PASS SINGLE and FOUR_EYES execution gate regression\n";
