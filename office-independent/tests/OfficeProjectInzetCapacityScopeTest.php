<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Project/OfficeProjectInzetCapacityService.php';
use Brebo\Office\Project\OfficeProjectInzetCapacityService;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_inzet_availability (person_id INTEGER, starts_at TEXT, ends_at TEXT, availability_kind TEXT)');
$db->exec('CREATE TABLE office_inzet_shifts (id INTEGER, project_id INTEGER, person_id INTEGER, starts_at TEXT, ends_at TEXT, status TEXT)');
$db->exec("INSERT INTO office_inzet_availability VALUES (7,'2026-12-04 08:00:00','2026-12-04 16:00:00','available')");
$db->exec("INSERT INTO office_inzet_availability VALUES (8,'2026-12-04 08:00:00','2026-12-04 16:00:00','available')");
$db->exec("INSERT INTO office_inzet_shifts VALUES (1,11,7,'2026-12-04 08:00:00','2026-12-04 13:00:00','planned')");
$db->exec("INSERT INTO office_inzet_shifts VALUES (2,99,7,'2026-12-04 13:00:00','2026-12-04 17:00:00','planned')");
$db->exec("INSERT INTO office_inzet_shifts VALUES (3,99,8,'2026-12-04 08:00:00','2026-12-04 17:00:00','planned')");
$service = new OfficeProjectInzetCapacityService($db);
$days = $service->readForAuthorizedScope('2026-12-04','2026-12-04',[7],[11]);
if (count($days)!==1 || $days[0]['person_id']!==7 || $days[0]['projects']!==[11=>300]) {
    throw new RuntimeException('SCOPED_DATA_LEAK');
}
if ($days[0]['status']!=='within_capacity') throw new RuntimeException('UNEXPECTED_SCOPE_STATUS');
try {
    $service->readForAuthorizedScope('2026-12-04','2026-12-04',[],[11]);
    throw new RuntimeException('EMPTY_SCOPE_NOT_REJECTED');
} catch (InvalidArgumentException $e) {
    if ($e->getMessage()!=='EMPTY_AUTHORIZED_SCOPE') throw $e;
}
echo "OfficeProjectInzetCapacityScopeTest OK\n";
