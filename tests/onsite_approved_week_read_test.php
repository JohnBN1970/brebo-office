<?php
declare(strict_types=1);

// MariaDB regression test. Uses connection-local TEMPORARY tables only.
// Run: OFFICE_TEST_DB_DSN='mysql:host=127.0.0.1;dbname=brebo_office_test;charset=utf8mb4' \
//      OFFICE_TEST_DB_USER='...' OFFICE_TEST_DB_PASSWORD='...' \
//      php tests/onsite_approved_week_read_test.php
require_once dirname(__DIR__) . '/office-independent/src/Inzet/OfficeInzetApprovedWeekReadRepository.php';
use Brebo\Office\Inzet\OfficeInzetApprovedWeekReadRepository;

$dsn = getenv('OFFICE_TEST_DB_DSN') ?: '';
$user = getenv('OFFICE_TEST_DB_USER') ?: '';
$password = getenv('OFFICE_TEST_DB_PASSWORD') ?: '';
if (!str_starts_with($dsn, 'mysql:') || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "FAIL: MariaDB PDO mysql driver and OFFICE_TEST_DB_DSN required\n");
    exit(2);
}
if (!preg_match('/(?:^|;)dbname=(?:brebo_office_test|brebo_report_studio_ci_actions)(?:;|$)/', substr($dsn, 6))) {
    fwrite(STDERR, "FAIL: only Office-test or disposable CI database is allowed\n");
    exit(2);
}
$db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TEMPORARY TABLE office_onsite_hours_decisions (person_id INT, project_id INT, work_date DATE, reviewed_seconds INT, status VARCHAR(32))");
$db->exec("CREATE TEMPORARY TABLE office_project_memberships (operator_id VARCHAR(128), project_id INT, permission VARCHAR(32))");
$db->exec("CREATE TEMPORARY TABLE office_operator_accounts (id VARCHAR(128), active TINYINT)");
$db->exec("INSERT INTO office_operator_accounts VALUES ('manager',1),('disabled',0)");
$db->exec("INSERT INTO office_project_memberships VALUES ('manager',11,'read'),('disabled',11,'manage')");
$db->exec("INSERT INTO office_onsite_hours_decisions VALUES (7,11,'2026-12-07',3600,'approved'),(7,11,'2026-12-07',1800,'approved'),(7,11,'2026-12-07',7200,'rejected'),(7,12,'2026-12-07',9000,'approved'),(8,11,'2026-12-08',1200,'approved'),(7,11,'2026-11-30',3600,'approved')");
$reader = new OfficeInzetApprovedWeekReadRepository($db);
function check(array $expected, array $actual, string $case): void {
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL $case: ".json_encode($actual)."\n");
        exit(1);
    }
}
check([7=>['2026-12-07'=>90],8=>['2026-12-08'=>20]], $reader->listWeek('manager',[11,12],2026,50), 'approved aggregation and project access');
check([], $reader->listWeek('disabled',[11],2026,50), 'inactive operator');
check([], $reader->listWeek('manager',[12],2026,50), 'unauthorized project');
check([], $reader->listWeek('manager',[],2026,50), 'empty scope');
try {
    $reader->listWeek('manager',[11],2026,54);
    fwrite(STDERR, "FAIL invalid week accepted\n");
    exit(1);
} catch (InvalidArgumentException $expected) {}
echo "PASS MariaDB OnSite approved-week read regression\n";
