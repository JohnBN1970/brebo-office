<?php
declare(strict_types=1);
/**
 * Regression contract for capacity Gantt's fail-closed identity and ACL SQL.
 * Does not substitute for an integration test with real Office identities.
 */
$page = file_get_contents(__DIR__.'/../public/office-projects.php');
if ($page === false) throw new RuntimeException('GANTT_ROUTE_NOT_FOUND');
$start = strpos($page, '// Fail closed: team membership alone');
$end = strpos($page, '$personIds =', $start === false ? 0 : $start);
if ($start === false || $end === false || $end <= $start) throw new RuntimeException('CAPACITY_ACCESS_GUARD_MISSING');
$guard = substr($page,$start,$end-$start);
foreach ([
  'office_account_personnel_links',
  'linked_account.active=1',
  'viewer.active=1',
  "m.permission='manage'",
  'm.operator_id=?',
  't.project_id IN ($placeholders)',
  '$peopleQuery->execute([(int)$operator->operatorId, ...$projectIds])',
] as $required) {
  if (!str_contains($guard,$required)) throw new RuntimeException('CAPACITY_ACCESS_CONTRACT_MISSING: '.$required);
}
if (!str_contains($page,"getenv('OFFICE_PROJECT_CAPACITY_GANTT_ENABLED') === 'enabled'")) {
  throw new RuntimeException('CAPACITY_FEATURE_FLAG_MISSING');
}
// Critical-only must run after personnel capacity enrichment.
$enrichAt = strpos($page, 'OfficeProjectCapacityGanttPresenter::enrich(');
$filterAt = strpos($page, 'if ($criticalOnly) {', $enrichAt === false ? 0 : $enrichAt);
$formAt = strpos($page, 'echo \'<form method="get" action="\'', $enrichAt === false ? 0 : $enrichAt);
if ($enrichAt === false || $filterAt === false || $formAt === false || !($enrichAt < $filterAt && $filterAt < $formAt)) {
  throw new RuntimeException('CRITICAL_FILTER_MUST_FOLLOW_CAPACITY_ENRICHMENT');
}
echo "OfficeProjectCapacityGanttAccessTest OK\n";
