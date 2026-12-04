<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanningMetrics.php';
use Brebo\Office\Project\OfficeProjectPlanningMetrics;
$items = [
  ['title'=>'Gereed','planned_start'=>'2026-11-01','planned_end'=>'2026-11-30','status'=>'done'],
  ['title'=>'Te laat','planned_start'=>'2026-11-01','planned_end'=>'2026-12-01','status'=>'in_progress'],
  ['title'=>'Kritiek','planned_start'=>'2026-12-01','planned_end'=>'2026-12-08','status'=>'critical'],
  ['title'=>'Binnenkort','planned_start'=>'2026-12-02','planned_end'=>'2026-12-06','status'=>'planned'],
  ['title'=>'Ongeldig','planned_start'=>'2026-02-30','planned_end'=>'2026-12-06','status'=>'planned'],
];
$m = OfficeProjectPlanningMetrics::summarize($items, '2026-12-04');
foreach (['total'=>4,'done'=>1,'active'=>1,'critical'=>1,'overdue'=>1,'due_soon'=>2,'at_risk'=>1,'completion_percent'=>25] as $key=>$expected) {
  if ($m[$key] !== $expected) throw new RuntimeException("$key expected $expected, got ".$m[$key]);
}
if (count($m['attention']) !== 3) throw new RuntimeException('Expected three attention items');
$empty = OfficeProjectPlanningMetrics::summarize([], '2026-12-04');
if ($empty['completion_percent'] !== 0) throw new RuntimeException('Empty planning must be 0%');
$timeline = OfficeProjectPlanningMetrics::summarize([
 ['title'=>'Halverwege','planned_start'=>'2026-12-01','planned_end'=>'2026-12-10','status'=>'planned'],
 ['title'=>'Toekomst','planned_start'=>'2026-12-20','planned_end'=>'2026-12-30','status'=>'planned'],
], '2026-12-05');
if ($timeline['planned_percent'] !== 25 || $timeline['schedule_variance_pp'] !== -25 || $timeline['at_risk'] !== 1) {
  throw new RuntimeException('Expected 25% scheduled and -25 percentage points variance');
}
$finished = OfficeProjectPlanningMetrics::summarize([
 ['title'=>'Afgerond','planned_start'=>'2026-12-01','planned_end'=>'2026-12-05','status'=>'done'],
], '2026-12-05');
if ($finished['planned_percent'] !== 100 || $finished['schedule_variance_pp'] !== 0) {
  throw new RuntimeException('Completed task should be on schedule');
}
$milestones = OfficeProjectPlanningMetrics::summarize([
 ['title'=>'Opdracht','planned_start'=>'2026-12-01','planned_end'=>'2026-12-01','status'=>'done'],
 ['title'=>'Oplevering','planned_start'=>'2026-12-07','planned_end'=>'2026-12-07','status'=>'planned'],
 ['title'=>'Uitvoering','planned_start'=>'2026-12-01','planned_end'=>'2026-12-20','status'=>'in_progress'],
], '2026-12-04');
if ($milestones['milestones'] !== 2 || $milestones['milestones_done'] !== 1 || $milestones['milestones_due_soon'] !== 1) {
  throw new RuntimeException('Milestone metrics do not match schedule');
}
echo "PROJECT_PLANNING_METRICS_TEST_OK\n";
