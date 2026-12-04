<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Project/OfficeProjectPlanDependencies.php';
use Brebo\Office\Project\OfficeProjectPlanDependencies;

$tasks = [
 ['id'=>1,'planned_start'=>'2026-12-01','planned_end'=>'2026-12-03'],
 ['id'=>2,'predecessor_id'=>1,'planned_start'=>'2026-12-04','planned_end'=>'2026-12-06'],
];
if (OfficeProjectPlanDependencies::validate($tasks) !== []) throw new RuntimeException('Valid chain rejected');
$overlap=$tasks;
$overlap[1]['planned_start']='2026-12-03';
if (!isset(OfficeProjectPlanDependencies::validate($overlap)[2])) throw new RuntimeException('Overlap accepted');
$cycle=$tasks;
$cycle[0]['predecessor_id']=2;
if (!str_contains(OfficeProjectPlanDependencies::validate($cycle)[1] ?? '', 'Circulaire')) throw new RuntimeException('Cycle accepted');
$missing=$tasks;
$missing[1]['predecessor_id']=99;
if (!isset(OfficeProjectPlanDependencies::validate($missing)[2])) throw new RuntimeException('Missing predecessor accepted');
echo "PROJECT_PLAN_DEPENDENCIES_TEST_OK\n";
