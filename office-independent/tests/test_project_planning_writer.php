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
 planned_minutes INTEGER, status TEXT, revision INTEGER, updated_by INTEGER, created_by INTEGER,
 UNIQUE (project_id,code)
)');
$db->exec('CREATE TABLE office_project_plan_dependencies (
 project_id INTEGER, predecessor_id INTEGER, successor_id INTEGER,
 dependency_type TEXT, lag_minutes INTEGER
)');
$db->exec('CREATE TABLE office_project_plan_events (
 id INTEGER PRIMARY KEY, project_id INTEGER, activity_id INTEGER,
 revision_before INTEGER, revision_after INTEGER, actor_user_id INTEGER,
 event_type TEXT, before_json TEXT NOT NULL, after_json TEXT NOT NULL
)');
$db->exec("INSERT INTO office_project_plan_activities VALUES
 (1,4,1,'A-010','Voorbereiding','2027-01-04 08:00:00','2027-01-04 12:00:00',240,'draft',1,1,1),
 (2,4,1,'A-020','Montage','2027-01-05 08:00:00','2027-01-05 16:00:00',480,'draft',1,1,1)");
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
$db->exec("UPDATE office_project_plan_dependencies SET dependency_type='SS' WHERE project_id=4");
$reject(static fn()=>$writer->updateDraft(4,2,1,1,true,['starts_at'=>'2027-01-03 08:00:00']));
$db->exec("UPDATE office_project_plan_dependencies SET dependency_type='FF' WHERE project_id=4");
$reject(static fn()=>$writer->updateDraft(4,2,1,1,true,['ends_at'=>'2027-01-04 10:00:00']));
$db->exec("UPDATE office_project_plan_dependencies SET dependency_type='SF' WHERE project_id=4");
$reject(static fn()=>$writer->updateDraft(4,2,1,1,true,['ends_at'=>'2027-01-04 07:00:00']));
$db->exec("UPDATE office_project_plan_dependencies SET dependency_type='FS' WHERE project_id=4");

$row=$db->query('SELECT title,revision,ends_at FROM office_project_plan_activities WHERE id=1')->fetch(PDO::FETCH_ASSOC);
if ($row['title']!=='Voorbereiding gecontroleerd' || (int)$row['revision']!==2 || $row['ends_at']!=='2027-01-04 12:00:00') {
    throw new RuntimeException('Rollback of revisiecontrole onjuist');
}
$event=$db->query('SELECT * FROM office_project_plan_events')->fetchAll(PDO::FETCH_ASSOC);
if (count($event)!==1 || (int)$event[0]['revision_before']!==1 ||
    (int)$event[0]['revision_after']!==2 || (int)$event[0]['actor_user_id']!==1) {
    throw new RuntimeException('Audit event ontbreekt of onjuist');
}
$before=json_decode($event[0]['before_json'],true,512,JSON_THROW_ON_ERROR);
$after=json_decode($event[0]['after_json'],true,512,JSON_THROW_ON_ERROR);
if ($before['title']!=='Voorbereiding' || $after['title']!=='Voorbereiding gecontroleerd') {
    throw new RuntimeException('Audit snapshot onjuist');
}
$db->exec('CREATE TABLE office_project_wbs_nodes (project_id INTEGER, id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO office_project_wbs_nodes VALUES (4,1),(5,2)');
$draft=['title'=>'Controle voor oplevering','starts_at'=>null,'ends_at'=>null,'planned_minutes'=>0];
$reject(static fn()=>$writer->createDraft(4,1,1,false,'A-030',$draft));
$reject(static fn()=>$writer->createDraft(4,2,1,true,'A-030',$draft));
$reject(static fn()=>$writer->createDraft(4,1,1,true,'A-030',array_replace($draft,['starts_at'=>'2027-01-05 08:00:00'])));
$id=$writer->createDraft(4,1,9,true,'A-030',$draft);
$created=$db->query('SELECT * FROM office_project_plan_activities WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
$audit=$db->query('SELECT * FROM office_project_plan_events WHERE activity_id='.$id)->fetch(PDO::FETCH_ASSOC);
if ($created['status']!=='draft' || (int)$created['revision']!==1 || (int)$created['created_by']!==9
    || $audit['event_type']!=='draft_created' || (int)$audit['revision_before']!==0 || (int)$audit['revision_after']!==1
    || json_decode($audit['after_json'],true,512,JSON_THROW_ON_ERROR)['wbs_node_id']!==1) {
    throw new RuntimeException('Conceptactiviteit en aanmaakrevisie sluiten niet aan');
}
$db->exec('DROP TABLE office_project_plan_events');
try {
    $writer->createDraft(4,1,9,true,'A-040',$draft);
    throw new RuntimeException('Opslag zonder historie toegestaan');
} catch (PDOException $expected) {
    if ((int)$db->query("SELECT COUNT(*) FROM office_project_plan_activities WHERE code='A-040'")->fetchColumn()!==0) {
        throw new RuntimeException('Concept bleef staan zonder audit');
    }
}
echo "PROJECT_PLANNING_WRITER_INTEGRATION_OK\n";
