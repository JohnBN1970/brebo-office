<?php
declare(strict_types=1);

// Prevent the project screen from silently reverting to a fixed false
// after the authoritative, fail-closed Take-off gate has been evaluated.
$projectPage = file_get_contents(__DIR__ . '/../public/office-project.php');
if (!is_string($projectPage)) {
    throw new RuntimeException('Project screen source unavailable');
}
$gateAssignment = '$planningTakeoffReleased = (new \\Brebo\\Office\\Project\\OfficeProjectPlanningTakeoffGate($db))';
if (!str_contains($projectPage, $gateAssignment)) {
    throw new RuntimeException('Authoritative Take-off gate missing in project screen');
}
$pattern = '/OfficeProjectPlanningReadiness::assess\\(\\s*\\$planningActivities,\\s*\\$planningTakeoffReleased,\\s*(?:\/\/[^\\r\\n]*\\R\\s*)?\\$planningPersonnelAssigned,\\s*\\$planningWorkBudgetLocked\\b/s';
if (preg_match($pattern, $projectPage) !== 1) {
    throw new RuntimeException('Planning readiness must consume the authoritative Take-off result');
}
require_once __DIR__ . '/../src/Project/OfficeProjectPlanningReadiness.php';
use Brebo\Office\Project\OfficeProjectPlanningReadiness;
$activities = [[
    'code' => 'A-010',
    'starts_at' => '2026-12-10 08:00:00',
    'ends_at' => '2026-12-10 16:00:00',
    'planned_minutes' => 480,
]];
$notReleased = OfficeProjectPlanningReadiness::assess($activities, false, true, true);
if ($notReleased['ready'] !== false || !in_array('Take-off is niet vrijgegeven', $notReleased['blockers'], true)) {
    throw new RuntimeException('Unreleased Take-off must block readiness');
}
$released = OfficeProjectPlanningReadiness::assess($activities, true, true, true);
if ($released['ready'] !== true || $released['blockers'] !== []) {
    throw new RuntimeException('Released Take-off must allow readiness when other guards pass');
}
foreach ([1, 2, 3] as $guard) {
    $flags = [true, true, true];
    $flags[$guard - 1] = false;
    $result = OfficeProjectPlanningReadiness::assess($activities, $flags[0], $flags[1], $flags[2]);
    if ($result['ready'] !== false) {
        throw new RuntimeException('Other fail-closed guards must still block readiness');
    }
}
echo "PROJECT_PLANNING_TAKEOFF_WIRING=PASS\n";
