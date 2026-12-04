<?php
declare(strict_types=1);
/**
 * In-memory SQL integration test of the exact personnel selection query used by
 * the Gantt route. No VPS, migration, production data or external credentials.
 */
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
foreach ([
 'CREATE TABLE office_inzet_people (id INTEGER PRIMARY KEY, active INTEGER)',
 'CREATE TABLE office_operator_accounts (id INTEGER PRIMARY KEY, active INTEGER)',
 'CREATE TABLE office_account_personnel_links (operator_id INTEGER, person_id INTEGER)',
 'CREATE TABLE office_inzet_project_team (project_id INTEGER, person_id INTEGER)',
 'CREATE TABLE office_project_memberships (project_id INTEGER, operator_id INTEGER, permission TEXT)'
] as $ddl) $db->exec($ddl);
foreach ([
 'INSERT INTO office_inzet_people VALUES (1,1),(2,1),(3,1),(4,0)',
 'INSERT INTO office_operator_accounts VALUES (10,1),(11,1),(12,0),(13,1),(14,1)',
 'INSERT INTO office_account_personnel_links VALUES (10,1),(12,2),(13,4)',
 'INSERT INTO office_inzet_project_team VALUES (100,1),(100,2),(100,3),(100,4),(200,1)',
 "INSERT INTO office_project_memberships VALUES (100,10,'manage'),(100,11,'read'),(100,12,'manage'),(200,14,'manage')"
] as $sql) $db->exec($sql);
$page = file_get_contents(__DIR__.'/../public/office-projects.php');
if ($page === false || !preg_match('/\\$peopleQuery\\s*=\\s*\\$db->prepare\\("(SELECT DISTINCT t\\.person_id.*?)"\\);/s', $page, $match)) {
 throw new RuntimeException('Gantt personnel query not found');
}
$query = $match[1];
function people(PDO $db, string $query, int $operator, int $project): array {
 $stmt = $db->prepare(str_replace('$placeholders','?', $query));
 $stmt->execute([$operator,$project]);
 return array_map('intval',$stmt->fetchAll(PDO::FETCH_COLUMN));
}
$cases = [
 [10,100,[1],'manage operator sees only linked active employee'],
 [11,100,[],'read permission cannot access capacity'],
 [12,100,[],'inactive operator denied'],
 [14,100,[],'operator without project membership denied'],
 [14,200,[1],'manage on separate project permitted'],
 [10,200,[],'out-of-scope project denied'],
];
foreach ($cases as [$operator,$project,$expected,$label]) {
 $actual=people($db,$query,$operator,$project);
 if ($actual!==$expected) throw new RuntimeException($label.': '.json_encode($actual));
}
echo "OfficeProjectCapacityGanttSqlIntegrationTest OK\\n";
