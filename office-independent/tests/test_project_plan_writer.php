<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Project/OfficeNativeProjectAccess.php';
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanWriter.php';

use Brebo\Office\Project\OfficeProjectPlanWriter;

function ensure(bool $condition, string $message): void {
  if (!$condition) throw new RuntimeException($message);
}
function mustFail(callable $fn, string $message): void {
  try { $fn(); } catch (InvalidArgumentException|RuntimeException $e) { return; }
  throw new RuntimeException('Expected rejection: '.$message);
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
  fwrite(STDERR, "SQLite PDO driver required for project plan integration test\n");
  exit(2);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_projects (id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY, active INTEGER NOT NULL)');
$db->exec('CREATE TABLE office_project_memberships (project_id INTEGER, operator_id INTEGER, permission TEXT)');
$db->exec('CREATE TABLE office_project_plan_items (
  id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL,
  title TEXT NOT NULL, planned_start TEXT NOT NULL, planned_end TEXT NOT NULL,
  status TEXT NOT NULL, critical_note TEXT, sort_order INTEGER NOT NULL DEFAULT 0)');
$db->exec("INSERT INTO office_projects VALUES (1),(2)");
$db->exec("INSERT INTO office_operator_accounts VALUES (10,1),(11,1),(12,0)");
$db->exec("INSERT INTO office_project_memberships VALUES (1,10,'manage'),(1,11,'read'),(2,10,'read'),(1,12,'manage')");
$writer = new OfficeProjectPlanWriter($db);
$task = ['title'=>'Werkvoorbereiding','planned_start'=>'2026-12-07',
  'planned_end'=>'2026-12-11','status'=>'planned','sort_order'=>3];
$id = $writer->save(10,1,$task);
ensure($id > 0, 'insert returns task ID');
ensure((int)$db->query('SELECT COUNT(*) FROM office_project_plan_items')->fetchColumn() === 1, 'one task inserted');
$writer->save(10,1,$task + ['id'=>$id]);
$changed = $task;
$changed['id'] = $id;
$changed['title'] = 'Uitvoering';
$changed['status'] = 'in_progress';
$writer->save(10,1,$changed);
ensure($db->query('SELECT title FROM office_project_plan_items')->fetchColumn() === 'Uitvoering', 'existing task updated');
mustFail(fn()=>$writer->save(11,1,$task), 'read-only member cannot write');
mustFail(fn()=>$writer->save(12,1,$task), 'inactive operator cannot write');
mustFail(fn()=>$writer->save(10,2,$task), 'other project cannot be written');
mustFail(fn()=>$writer->save(10,1,$task+['id'=>999]), 'nonexistent task cannot be updated');
$wrongProject = $changed;
$wrongProject['id'] = $id;
mustFail(fn()=>$writer->save(10,2,$wrongProject), 'cross-project update rejected');
$bad = $task;
$bad['planned_end'] = '2026-12-01';
mustFail(fn()=>$writer->save(10,1,$bad), 'reversed dates rejected');
$bad['planned_end'] = '2026-02-30';
mustFail(fn()=>$writer->save(10,1,$bad), 'impossible dates rejected');
$bad = $task;
$bad['id'] = 'invalid';
mustFail(fn()=>$writer->save(10,1,$bad), 'invalid ID rejected');
ensure((int)$db->query('SELECT COUNT(*) FROM office_project_plan_items')->fetchColumn() === 1, 'rejected writes create no records');
echo "PROJECT_PLAN_WRITER_TEST_OK\n";
