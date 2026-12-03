<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Project/OfficeProjectSchedule.php';
use Brebo\Office\Project\OfficeProjectSchedule;
function check(bool $ok): void { if (!$ok) throw new RuntimeException('Schedule assertion failed'); }
$r = OfficeProjectSchedule::calculate('2026-12-04', [
 ['id'=>1,'duration'=>2],
 ['id'=>2,'duration'=>2,'predecessors'=>[1]],
 ['id'=>3,'duration'=>1],
], ['2026-12-07']);
check($r['activities'][1]['planned_end']==='2026-12-08');
check($r['activities'][2]['planned_start']==='2026-12-09');
check($r['project_end']==='2026-12-10');
check($r['activities'][1]['critical'] && $r['activities'][2]['critical']);
check($r['activities'][3]['total_float_days']===3);
foreach ([
 [['id'=>1,'duration'=>1,'predecessors'=>[1]]],
 [['id'=>1,'duration'=>1,'predecessors'=>[2]]],
 [['id'=>1,'duration'=>0]],
] as $bad) {
 try { OfficeProjectSchedule::calculate('2026-12-04',$bad); }
 catch (InvalidArgumentException $e) { continue; }
 throw new RuntimeException('Invalid schedule accepted');
}
echo "OfficeProjectScheduleTest OK\n";
