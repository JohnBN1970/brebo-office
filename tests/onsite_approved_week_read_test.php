<?php
declare(strict_types=1);
// Run: php tests/onsite_approved_week_read_test.php
require_once dirname(__DIR__) . '/office-independent/src/Inzet/OfficeInzetApprovedWeekReadRepository.php';
use Brebo\Office\Inzet\OfficeInzetApprovedWeekReadRepository;
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) { fwrite(STDERR, "FAIL: pdo_sqlite required\n"); exit(2); }
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE office_onsite_hours_decisions (person_id INTEGER, project_id INTEGER, work_date TEXT, reviewed_seconds INTEGER, status TEXT)");
$db->exec("CREATE TABLE office_project_memberships (operator_id TEXT, project_id INTEGER, permission TEXT)");
$db->exec("CREATE TABLE office_operator_accounts (id TEXT, active INTEGER)");
$db->exec("INSERT INTO office_operator_accounts VALUES ('manager',1),('disabled',0)");
$db->exec("INSERT INTO office_project_memberships VALUES ('manager',11,'read'),('disabled',11,'manage')");
$db->exec("INSERT INTO office_onsite_hours_decisions VALUES (7,11,'2026-12-07',3600,'approved'),(7,11,'2026-12-07',1800,'approved'),(7,11,'2026-12-07',7200,'rejected'),(7,12,'2026-12-07',9000,'approved'),(8,11,'2026-12-08',1200,'approved'),(7,11,'2026-11-30',3600,'approved')");
$reader = new OfficeInzetApprovedWeekReadRepository($db);
function check(array $expected, array $actual, string $case): void {
  if ($expected !== $actual) { fwrite(STDERR, "FAIL $case: ".json_encode($actual)."\n"); exit(1); }
}
check([7=>['2026-12-07'=>90],8=>['2026-12-08'=>20]], $reader->listWeek('manager',[11,12],2026,50), 'approved aggregation and project access');
check([], $reader->listWeek('disabled',[11],2026,50), 'inactive operator');
check([], $reader->listWeek('manager',[12],2026,50), 'unauthorized project');
check([], $reader->listWeek('manager',[],2026,50), 'empty scope');
try { $reader->listWeek('manager',[11],2026,54); fwrite(STDERR, "FAIL invalid week accepted\n"); exit(1); } catch (InvalidArgumentException $expected) {}
echo "PASS OnSite approved-week read regression\n";
