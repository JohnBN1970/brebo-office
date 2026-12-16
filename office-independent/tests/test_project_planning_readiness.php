<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningReadiness.php';
use Brebo\Office\Project\OfficeProjectPlanningReadiness;

$draft = [['code'=>'A-010','starts_at'=>null,'ends_at'=>null,'planned_minutes'=>0]];
$blocked = OfficeProjectPlanningReadiness::assess($draft,false,false,true);
if ($blocked['ready'] || count($blocked['blockers']) !== 4) {
    throw new RuntimeException('Draft readiness gate failed: ' . json_encode($blocked));
}
$ready = OfficeProjectPlanningReadiness::assess([
    ['code'=>'A-010','starts_at'=>'2026-12-07 08:00:00','ends_at'=>'2026-12-07 16:00:00','planned_minutes'=>480]
],true,true,true);
if (!$ready['ready'] || $ready['blockers'] !== []) {
    throw new RuntimeException('Ready planning incorrectly blocked');
}
$invalid = OfficeProjectPlanningReadiness::assess([
    ['code'=>'A-020','starts_at'=>'2026-12-08 16:00:00','ends_at'=>'2026-12-08 08:00:00','planned_minutes'=>480]
],true,true,true);
if ($invalid['ready'] || !str_contains(implode(' ', $invalid['blockers']), 'ongeldige planningperiode')) {
    throw new RuntimeException('Invalid date range accepted');
}
echo "PROJECT_PLANNING_READINESS_OK\n";
