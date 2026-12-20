<?php
declare(strict_types=1);

use Brebo\Office\Project\OfficeProjectPlanningWriter;

require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningPolicy.php';
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningWriter.php';

function sourceProgressCheck(bool $condition,string $message):void {
    if(!$condition) throw new RuntimeException($message);
}
function sourceProgressReject(callable $action,string $message):void {
    try {$action();} catch(DomainException) {return;}
    throw new RuntimeException($message);
}
if(!in_array('sqlite',PDO::getAvailableDrivers(),true)) {
    echo "SKIP: SQLite PDO-driver ontbreekt\n";
    exit(0);
}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("
CREATE TABLE office_project_wbs_nodes(
 id INTEGER PRIMARY KEY,project_id INTEGER NOT NULL
);
CREATE TABLE office_project_plan_activities(
 id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER NOT NULL,wbs_node_id INTEGER NOT NULL,
 code TEXT NOT NULL,title TEXT NOT NULL,starts_at TEXT NULL,ends_at TEXT NULL,
 planned_minutes INTEGER NOT NULL,status TEXT NOT NULL,revision INTEGER NOT NULL,
 created_by INTEGER NOT NULL,updated_by INTEGER NOT NULL,
 UNIQUE(project_id,code)
);
CREATE TABLE office_project_plan_events(
 id INTEGER PRIMARY KEY AUTOINCREMENT,project_id INTEGER NOT NULL,activity_id INTEGER NOT NULL,
 revision_before INTEGER NOT NULL,revision_after INTEGER NOT NULL,actor_user_id INTEGER NOT NULL,
 event_type TEXT NOT NULL,before_json TEXT NOT NULL,after_json TEXT NOT NULL
);
INSERT INTO office_project_wbs_nodes(id,project_id) VALUES(11,7);
");
$writer=new OfficeProjectPlanningWriter($db);
$activity=$writer->createDraft(7,11,1,true,'PB25-0001',[
    'title'=>'Bronplanning v25 – Testproject',
    'starts_at'=>null,
    'ends_at'=>null,
    'planned_minutes'=>0
]);
sourceProgressCheck($activity>0,'draft_activity_created');
$sha=str_repeat('a',64);
$revision=$writer->recordSourceProgress(
    7,$activity,1,1,true,42.5,'2026-11-24','PB25-0001',$sha,
    'Planbord v25: plan 55%, werkelijk 42.5%; historische bronstand.'
);
sourceProgressCheck($revision===2,'source_progress_increments_revision');
$row=$db->query('SELECT status,revision FROM office_project_plan_activities WHERE id='.$activity)->fetch(PDO::FETCH_ASSOC);
sourceProgressCheck($row['status']==='draft'&&(int)$row['revision']===2,'source_progress_keeps_activity_draft');
$events=$db->query('SELECT event_type,revision_before,revision_after,after_json FROM office_project_plan_events ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
sourceProgressCheck(count($events)===2,'create_and_source_progress_events_recorded');
sourceProgressCheck($events[1]['event_type']==='source_progress_imported'
    &&(int)$events[1]['revision_before']===1&&(int)$events[1]['revision_after']===2,
    'source_progress_event_revision_chain');
$payload=json_decode($events[1]['after_json'],true,512,JSON_THROW_ON_ERROR);
sourceProgressCheck(($payload['source_snapshot_date']??'')==='2026-11-24'
    &&($payload['source_key']??'')==='PB25-0001'
    &&($payload['source_sha256']??'')===$sha
    &&(float)($payload['progress_percent']??-1)===42.5,
    'historical_source_identity_and_percent_preserved');
$repeat=$writer->recordSourceProgress(
    7,$activity,2,1,true,42.5,'2026-11-24','PB25-0001',$sha,
    'Planbord v25: plan 55%, werkelijk 42.5%; historische bronstand.'
);
sourceProgressCheck($repeat===2,'same_source_import_is_idempotent');
sourceProgressCheck((int)$db->query('SELECT COUNT(*) FROM office_project_plan_events')->fetchColumn()===2,
    'same_source_import_does_not_duplicate_event');
$nextSha=str_repeat('b',64);
$nextRevision=$writer->recordSourceProgress(
    7,$activity,2,1,true,51.25,'2026-12-01','PB25-0001',$nextSha,
    'Nieuwe bronrevisie: peildatum 01-12-2026.'
);
sourceProgressCheck($nextRevision===3,'new_source_hash_creates_a_revision');
$nextRepeat=$writer->recordSourceProgress(
    7,$activity,3,1,true,51.25,'2026-12-01','PB25-0001',$nextSha,
    'Nieuwe bronrevisie: peildatum 01-12-2026.'
);
sourceProgressCheck($nextRepeat===3,'new_source_revision_is_idempotent');
sourceProgressCheck((int)$db->query('SELECT COUNT(*) FROM office_project_plan_events')->fetchColumn()===3,
    'source_changes_are_revisions_not_duplicates');
sourceProgressReject(
    fn()=>$writer->recordSourceProgress(7,$activity,2,1,true,42.5,'2026-11-24','PB25-0001',$sha,'stale'),
    'stale revision must be rejected'
);
sourceProgressReject(
    fn()=>$writer->recordSourceProgress(7,$activity,3,1,true,140.0,'2026-12-01','PB25-0001',str_repeat('c',64),'invalid percent'),
    'invalid source percent must be rejected'
);
echo "PROJECT_PLANNING_SOURCE_PROGRESS_OK\n";
