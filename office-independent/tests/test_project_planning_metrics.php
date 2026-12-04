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
foreach (['total'=>4,'done'=>1,'active'=>1,'critical'=>1,'overdue'=>1,'due_soon'=>2,'completion_percent'=>25] as $key=>$expected) {
  if ($m[$key] !== $expected) throw new RuntimeException("$key expected $expected, got ".$m[$key]);
}
if (count($m['attention']) !== 2) throw new RuntimeException('Expected two attention items');
$empty = OfficeProjectPlanningMetrics::summarize([], '2026-12-04');
if ($empty['completion_percent'] !== 0) throw new RuntimeException('Empty planning must be 0%');
echo "PROJECT_PLANNING_METRICS_TEST_OK\n";
