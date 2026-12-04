<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningPolicy.php';
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningWriter.php';

use Brebo\Office\Project\OfficeProjectPlanningWriter;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "SKIP: pdo_sqlite ontbreekt\n");
    exit(2);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_project_plan_activities (
 id INTEGER PRIMARY KEY, project_id INTEGER, wbs_node_id INTEGER,
 code TEXT, title TEXT, starts_at TEXT, ends_at TEXT,
 planned_minutes INTEGER, status TEXT, revision INTEGER, updated_by INTEGER
)');
$db->exec('CREATE TABLE office_project_plan_dependencies (
 project_id INTEGER, predecessor_id INTEGER, successor_id INTEGER,
 dependency_type TEXT, lag_minutes INTEGER
)');
$db->exec("INSERT INTO office_project_plan_activities VALUES
 (1,4,1,'A-010','Voorbereiding','2027-01-04 08:00:00','2027-01-04 12:00:00',240,'draft',1,1),
 (2,4,1,'A-020','Montage','2027-01-05 08:00:00','2027-01-05 16:00:00',480,'draft',1,1)");
$db->exec("INSERT INTO office_project_plan_dependencies VALUES (4,1,2,'FS',0)");
$writer = new OfficeProjectPlanningWriter($db);
$reject = static function(callable $run): void {
    try { $run(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Ongeldige wijziging werd toegestaan');
};
$revision = $writer->updateDraft(4,1,1,1,true,['title'=>'Voorbereiding gecontroleerd']);
if ($revision !== 2) throw new RuntimeException('Revisie niet verhoogd');
$reject(static fn()=>$writer->updateDraft(4,1,1,1,true,['title'=>'Verouderd']));
$reject(static fn()=>$writer->updateDraft(4,1,2,1,false,['title'=>'Onbevoegd']));
$reject(static fn()=>$writer->updateDraft(4,1,2,1,true,['ends_at'=>'2027-01-05 10:00:00']));
$reject(static fn()=>$writer->updateDraft(4,1,2,1,true,['status'=>'done']));
$row=$db->query('SELECT title,revision,ends_at FROM office_project_plan_activities WHERE id=1')->fetch(PDO::FETCH_ASSOC);
if ($row['title']!=='Voorbereiding gecontroleerd' || (int)$row['revision']!==2 || $row['ends_at']!=='2027-01-04 12:00:00') {
    throw new RuntimeException('Rollback of revisiecontrole onjuist');
}
echo "PROJECT_PLANNING_WRITER_INTEGRATION_OK\n";
