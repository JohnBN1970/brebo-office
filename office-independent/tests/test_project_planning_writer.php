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
// Progress uses the same revision ledger, never draft activities.
$reject(static fn()=>$writer->recordProgress(4,1,2,1,true,50,'Concept'));
$db->exec("UPDATE office_project_plan_activities SET status='planned' WHERE id=1");
$reject(static fn()=>$writer->recordProgress(5,1,2,1,true,50,'Wrong project'));
$reject(static fn()=>$writer->recordProgress(4,1,2,1,false,50,'Denied'));
$reject(static fn()=>$writer->recordProgress(4,1,2,1,true,101,'Invalid'));
$reject(static fn()=>$writer->recordProgress(4,1,2,1,true,50,''));
if($writer->recordProgress(4,1,2,1,true,50,'Montage half gereed')!==3)throw new RuntimeException('Progress revision missing');
$reject(static fn()=>$writer->recordProgress(4,1,2,1,true,80,'Stale'));
$progress=$db->query("SELECT after_json FROM office_project_plan_events WHERE activity_id=1 AND revision_after=3")->fetchColumn();
if(json_decode($progress,true,512,JSON_THROW_ON_ERROR)['progress_percent']!==50)throw new RuntimeException('Progress evidence missing');
if($writer->recordProgress(4,1,3,1,true,100,'Montage gereed')!==4)throw new RuntimeException('Completion revision missing');
if($db->query('SELECT status FROM office_project_plan_activities WHERE id=1')->fetchColumn()!=='done')throw new RuntimeException('Completion status missing');
$reject(static fn()=>$writer->recordProgress(4,1,4,1,true,80,'Closed'));
$reject(static fn()=>$writer->createDraft(4,1,9,true,'A-040',$draft));
$db->exec('DROP TABLE office_project_plan_events');
try {
    $writer->createDraft(5,2,9,true,'A-040',$draft);
    throw new RuntimeException('Opslag zonder historie toegestaan');
} catch (PDOException $expected) {
    if ((int)$db->query("SELECT COUNT(*) FROM office_project_plan_activities WHERE code='A-040'")->fetchColumn()!==0) {
        throw new RuntimeException('Concept bleef staan zonder audit');
    }
}
foreach(['OfficeProjectPlanningReadiness','OfficeProjectKickstartPolicy','OfficeProjectPlanningTakeoffGate'] as $class) require_once dirname(__DIR__).'/src/Project/'.$class.'.php';
$db->exec('CREATE TABLE office_project_plan_events (id INTEGER PRIMARY KEY,project_id INTEGER,activity_id INTEGER,revision_before INTEGER,revision_after INTEGER,actor_user_id INTEGER,event_type TEXT,before_json TEXT,after_json TEXT)');
$db->exec('CREATE TABLE office_inzet_project_team(project_id INTEGER,person_id INTEGER)');
$db->exec('CREATE TABLE office_inzet_people(id INTEGER,active INTEGER)');
$db->exec('CREATE TABLE office_calc_work_budget_baselines(id INTEGER,acceptance_transfer_id INTEGER,locked_at TEXT)');
$db->exec('CREATE TABLE office_calc_crm_acceptance_transfers(id INTEGER,office_project_id INTEGER)');
$db->exec('CREATE TABLE office_project_start_dossiers(id INTEGER,project_id INTEGER,scope_type TEXT,scope_id INTEGER,status TEXT,critical_open_points INTEGER,items_json TEXT)');
$db->exec('CREATE TABLE office_project_start_questions(id INTEGER,dossier_id INTEGER,is_critical INTEGER,answer TEXT,decision_text TEXT)');
$db->exec('INSERT INTO office_project_wbs_nodes VALUES (7,4)');
$db->exec("INSERT INTO office_project_plan_activities VALUES (10,7,4,'B-1','Montage','2027-01-04 08:00:00','2027-01-04 12:00:00',240,'draft',1,1,1),(11,7,4,'B-2','Controle','2027-01-04 12:00:00','2027-01-04 16:00:00',240,'draft',1,1,1)");
$db->exec("INSERT INTO office_project_plan_dependencies VALUES (7,10,11,'FS',0)");
$revisions=[10=>1,11=>1];
$reject(static fn()=>$writer->publishBaseline(7,1,false,$revisions));
$reject(static fn()=>$writer->publishBaseline(7,1,true,[10=>1]));
$reject(static fn()=>$writer->publishBaseline(7,1,true,$revisions));
$db->exec('INSERT INTO office_inzet_people VALUES (1,1)');
$db->exec('INSERT INTO office_inzet_project_team VALUES (7,1)');
$db->exec('INSERT INTO office_calc_crm_acceptance_transfers VALUES (1,7)');
$db->exec("INSERT INTO office_calc_work_budget_baselines VALUES (1,1,'2027-01-01')");
$items=array_fill_keys(\Brebo\Office\Project\OfficeProjectKickstartPolicy::REQUIRED_ITEMS,true);
$db->prepare("INSERT INTO office_project_start_dossiers VALUES (1,7,'project',0,'released',0,?)")->execute([json_encode($items)]);
$db->exec("UPDATE office_project_plan_dependencies SET lag_minutes=1 WHERE project_id=7");
$reject(static fn()=>$writer->publishBaseline(7,1,true,$revisions));
$db->exec("UPDATE office_project_plan_dependencies SET lag_minutes=0 WHERE project_id=7");
$db->exec("CREATE TRIGGER reject_second_audit BEFORE INSERT ON office_project_plan_events WHEN NEW.activity_id=11 BEGIN SELECT RAISE(ABORT,'audit failure'); END");
try { $writer->publishBaseline(7,1,true,$revisions); throw new RuntimeException('Missing audit rollback'); } catch(PDOException $expected) {}
if((int)$db->query("SELECT COUNT(*) FROM office_project_plan_activities WHERE project_id=7 AND status='draft' AND revision=1")->fetchColumn()!==2) throw new RuntimeException('Partial baseline publication');
$db->exec('DROP TRIGGER reject_second_audit');
if($writer->publishBaseline(7,1,true,$revisions)!==2) throw new RuntimeException('Baseline not published');
if((int)$db->query("SELECT COUNT(*) FROM office_project_plan_events WHERE project_id=7 AND event_type='baseline_published'")->fetchColumn()!==2) throw new RuntimeException('Baseline audit missing');
$reject(static fn()=>$writer->publishBaseline(7,1,true,[10=>2,11=>2]));
$reject(static fn()=>$writer->updateDraft(7,10,2,1,true,['title'=>'Changed']));
$reject(static fn()=>$writer->createDraft(7,4,1,true,'B-3',$draft));
echo "PROJECT_PLANNING_WRITER_INTEGRATION_OK\n";

require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanReader.php';
$db->exec("ATTACH DATABASE ':memory:' AS information_schema");
$db->exec('CREATE TABLE information_schema.TABLES(TABLE_SCHEMA TEXT,TABLE_NAME TEXT)');
$db->sqliteCreateFunction('DATABASE',static fn()=>'office_fixture');
$db->exec("INSERT INTO information_schema.TABLES VALUES ('office_fixture','office_project_plan_activities'),('office_fixture','office_project_wbs_nodes'),('office_fixture','office_project_plan_items'),('office_fixture','office_inzet_shifts')");
$db->exec('CREATE TABLE office_project_plan_items(id INTEGER,project_id INTEGER,title TEXT,planned_start TEXT,planned_end TEXT,status TEXT,critical_note TEXT)');
$db->exec("INSERT INTO office_project_plan_items VALUES (1,4,'Verouderde planning','2025-01-01','2025-01-02','planned',''),(2,5,'Bestaande planning','2027-02-01','2027-02-02','planned',''),(3,99,'Onbevoegd','2027-02-01','2027-02-02','planned','')");
$db->exec('CREATE TABLE office_inzet_shifts(id INTEGER,project_id INTEGER,person_id INTEGER,starts_at TEXT,ends_at TEXT,status TEXT)');
$db->exec("INSERT INTO office_inzet_shifts VALUES (1,4,3,'2027-01-04 07:00:00','2027-01-04 11:00:00','planned'),(2,4,3,'2027-01-05 07:00:00','2027-01-05 15:00:00','cancelled'),(3,99,3,'2027-01-05 07:00:00','2027-01-05 15:00:00','planned')");
putenv('OFFICE_TEST_INZET_SHIFTS_ENABLED=enabled');
putenv('OFFICE_TEST_INZET_SHIFTS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_BASE_PATH=/office');
putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED=enabled');
$productionProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4]]);
if($productionProjection[0]['planning_source']!=='legacy'||array_key_exists('project_assigned_minutes',$productionProjection[0]))throw new RuntimeException('WBS projection escaped test mount');
putenv('OFFICE_BASE_PATH=/office-test');
putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED=disabled');
$disabledProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4]]);
if($disabledProjection[0]['planning_source']!=='legacy')throw new RuntimeException('WBS planning bypassed feature gate');
putenv('OFFICE_TEST_PROJECT_PLANNING_ENABLED=enabled');
$db->exec("INSERT INTO information_schema.TABLES VALUES ('office_fixture','office_project_plan_events')");
$observed=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d H:i:s');
$db->exec("UPDATE office_project_plan_activities SET status='done',revision=4,starts_at='2027-01-04 08:00:00',ends_at='2027-01-04 12:00:00',planned_minutes=240 WHERE id=1");
$db->exec("UPDATE office_project_plan_activities SET status='in_progress',revision=2,starts_at='2027-01-05 08:00:00',ends_at='2027-01-05 16:00:00',planned_minutes=480 WHERE id=2");
$db->exec("UPDATE office_project_plan_activities SET status='cancelled' WHERE id=3");
$completedObserved=(new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d H:i:s');
$evidence1=json_encode(['progress_percent'=>100,'observed_at'=>$completedObserved,'status'=>'done','revision'=>4],JSON_THROW_ON_ERROR);
$evidence2=json_encode(['progress_percent'=>25,'observed_at'=>$observed,'status'=>'in_progress','revision'=>2],JSON_THROW_ON_ERROR);
$eventInsert=$db->prepare("INSERT INTO office_project_plan_events VALUES (NULL,4,?,0,?,1,'progress_recorded','{}',?)");
$eventInsert->execute([1,4,$evidence1]);
$eventInsert->execute([2,2,$evidence2]);
$projection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4],['id'=>5]]);
if(count($projection)!==2||$projection[0]['planning_source']!=='wbs'||$projection[0]['planned_start']!=='2027-01-04'
  ||$projection[0]['planned_end']!=='2027-01-05'||$projection[0]['wbs_planned_minutes']!==720
  ||$projection[0]['project_assigned_minutes']!==240||$projection[0]['planning_missing_dates']!==0
  ||$projection[1]['planning_source']!=='legacy'||$projection[1]['project_assigned_minutes']!==0
  ||str_contains(json_encode($projection),'Verouderde planning')||str_contains(json_encode($projection),'Onbevoegd'))throw new RuntimeException('Canonical WBS/legacy/assigned scope incorrect');
$summary=$projection[0]['progress_summary']??[];
if(($summary['available']??false)!==true||abs((float)$summary['actual_percent']-50.0)>0.01
  ||($summary['color']??null)!=='darkgreen'||($summary['comparison']??'')!=='lineaire kalenderreferentie; geen resource-loaded baseline')
  throw new RuntimeException('Weighted, revision-bound actual progress summary incorrect');
$db->exec('INSERT INTO office_project_wbs_nodes VALUES (6,3)');
$earlyStart=(new DateTimeImmutable($observed,new DateTimeZone('Europe/Amsterdam')))->modify('-10000 minutes')->format('Y-m-d H:i:s');
$earlyEnd=(new DateTimeImmutable($observed,new DateTimeZone('Europe/Amsterdam')))->modify('+10 minutes')->format('Y-m-d H:i:s');
$db->prepare("INSERT INTO office_project_plan_activities VALUES (4,6,3,'A-040','Vroeg afgerond',?,?,10000,'done',2,1,1)")
  ->execute([$earlyStart,$earlyEnd]);
$earlyEvidence=json_encode(['progress_percent'=>100,'observed_at'=>$observed,'status'=>'done','revision'=>2],JSON_THROW_ON_ERROR);
$db->prepare("INSERT INTO office_project_plan_events VALUES (NULL,6,4,1,2,1,'progress_recorded','{}',?)")->execute([$earlyEvidence]);
$earlyProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>6]]);
if(($earlyProjection[0]['progress_summary']['color']??null)!=='darkgreen'
  ||(float)($earlyProjection[0]['progress_summary']['delta_percent_points']??0)<=0)
  throw new RuntimeException('Early completion must remain dark green even inside the one-point margin');
$staleEvidence=json_encode(['progress_percent'=>25,'observed_at'=>(new DateTimeImmutable('yesterday',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d H:i:s'),'status'=>'in_progress','revision'=>2],JSON_THROW_ON_ERROR);
$db->prepare("UPDATE office_project_plan_events SET after_json=? WHERE activity_id=2")->execute([$staleEvidence]);
$staleProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4]]);
if(($staleProjection[0]['progress_summary']['color']??null)!=='gray')
  throw new RuntimeException('Stale progress must remain gray, never green');
$lateStart=(new DateTimeImmutable($observed))->modify('-7 days')->format('Y-m-d H:i:s');
$lateEnd=(new DateTimeImmutable($observed))->modify('-6 days')->format('Y-m-d H:i:s');
$db->exec("UPDATE office_project_plan_activities SET starts_at='".$lateStart."',ends_at='".$lateEnd."' WHERE id=2");
$currentEvidence=json_encode(['progress_percent'=>25,'observed_at'=>$observed,'status'=>'in_progress','revision'=>2],JSON_THROW_ON_ERROR);
$db->prepare("UPDATE office_project_plan_events SET after_json=? WHERE activity_id=2")->execute([$currentEvidence]);
$lateProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4]]);
if(($lateProjection[0]['progress_summary']['color']??null)!=='red')
  throw new RuntimeException('Six days overdue must be BREBO red');
// The same existing execution writer must change the very next portfolio read.
if($writer->recordProgress(4,2,2,1,true,50,'Fictieve voortgangsproef')!==3)
  throw new RuntimeException('Live progress revision not recorded');
$updatedProjection=\Brebo\Office\Project\OfficeProjectPlanReader::enrich($db,[['id'=>4]]);
$updated=$updatedProjection[0]['progress_summary']??[];
if(($updated['available']??false)!==true||($updated['fresh']??false)!==true
  ||abs((float)($updated['actual_percent']??0)-66.7)>0.01||($updated['color']??null)!=='red')
  throw new RuntimeException('Execution writer not reflected in current portfolio progress');
echo "PROJECT_PORTFOLIO_WBS_AND_LABOR_SOURCE_PASS\\n";

require_once dirname(__DIR__).'/src/Project/OfficeProjectPortfolioGantt.php';
$portfolio=\Brebo\Office\Project\OfficeProjectPortfolioGantt::class;
$period=$portfolio::window(['scope'=>'all','mode'=>'planning']);
$sample=['id'=>9,'title'=>'Test & planning','planning_source'=>'wbs','planning_draft_count'=>1,'status'=>'active'];
$bulkView=$portfolio::renderCompact([$sample],'/office-test',$period,null,false,'test');
if(!str_contains($bulkView,'data-plan-state="Concept"')||!str_contains($bulkView,'<input type="checkbox" data-plan-select')
   ||!str_contains($bulkView,'data-publish hidden')) throw new RuntimeException('Concept selection or confirmation missing');
$sample['planning_draft_count']=0;
if(str_contains($portfolio::renderCompact([$sample],'/office-test',$period,null,false,'test'),'<input type="checkbox" data-plan-select'))
    throw new RuntimeException('Non-draft selected');
foreach([['/office',false,'test'],['/office-test',true,'test'],['/office-test',false,null]] as [$mount,$demoMode,$scriptNonce]){
    if(str_contains($portfolio::renderCompact([$sample],$mount,$period,null,$demoMode,$scriptNonce),'id="baseline-tools"'))
        throw new RuntimeException('Bulk outside test context');
}

$sample['source_snapshot']=['start'=>'2026-01-01','end'=>'2026-03-01'];
if(str_contains($portfolio::renderCompact([$sample],'/office-test',$period,null,false,'test'),'data-plan-state="Vastgesteld"'))
    throw new RuntimeException('Historical dates treated as established');
require_once dirname(__DIR__).'/src/Project/OfficeProjectDashboardSources.php';
$sourceClass=\Brebo\Office\Project\OfficeProjectDashboardSources::class;
$entries=['manual_labor_entries'=>0,'legacy_hours_entries'=>0,'purchase_cents'=>12500,'manual_cents'=>500];
if($sourceClass::visibleCostTotal($entries,['cents'=>7000])!==20000 || $sourceClass::visibleCostTotal($entries,null)!==null)
    throw new RuntimeException('Planning labor valuation missing or guessed');
$entries['manual_labor_entries']=1;
if($sourceClass::visibleCostTotal($entries,['cents'=>7000])!==null)throw new RuntimeException('Double labor count');
