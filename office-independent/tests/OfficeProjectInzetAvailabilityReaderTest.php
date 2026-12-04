<?php
declare(strict_types=1);

use Brebo\Office\Project\OfficeProjectInzetAvailabilityReader;
use Brebo\Office\Project\OfficeProjectInzetCapacityBridge;

require_once __DIR__ . '/../src/Project/OfficeProjectInzetAvailabilityReader.php';
require_once __DIR__ . '/../src/Project/OfficeProjectInzetCapacityBridge.php';

function assertSameValue(mixed $expected, mixed $actual): void {
    if ($expected !== $actual) throw new RuntimeException('Assertion failed: '.var_export([$expected,$actual],true));
}
function assertThrows(callable $fn, string $message): void {
    try { $fn(); } catch (InvalidArgumentException $e) {
        assertSameValue($message,$e->getMessage()); return;
    }
    throw new RuntimeException('Expected exception '.$message);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_inzet_availability (id INTEGER PRIMARY KEY, person_id INTEGER, starts_at TEXT, ends_at TEXT, availability_kind TEXT)');
$db->exec('CREATE TABLE office_inzet_shifts (id INTEGER PRIMARY KEY, project_id INTEGER, person_id INTEGER, starts_at TEXT, ends_at TEXT, status TEXT)');
$db->exec("INSERT INTO office_inzet_availability VALUES (1,7,'2026-12-04 08:00:00','2026-12-04 16:00:00','available')");
$db->exec("INSERT INTO office_inzet_shifts VALUES (1,11,7,'2026-12-04 08:00:00','2026-12-04 13:00:00','planned')");
$db->exec("INSERT INTO office_inzet_shifts VALUES (2,12,7,'2026-12-04 13:00:00','2026-12-04 17:00:00','planned')");
$reader = new OfficeProjectInzetAvailabilityReader($db);
$availability = $reader->read('2026-12-04','2026-12-04');
assertSameValue([['person_id'=>7,'date'=>'2026-12-04','minutes'=>480]],$availability);
$capacity = (new OfficeProjectInzetCapacityBridge($db))->compare('2026-12-04','2026-12-04',$availability);
assertSameValue('overbooked',$capacity[0]['status']);
assertSameValue(60,$capacity[0]['overload_minutes']);
assertSameValue(540,$capacity[0]['planned_minutes']);
assertSameValue([11=>300,12=>240],$capacity[0]['projects']);
assertThrows(fn()=>$reader->read('2026-12-05','2026-12-04'),'INVALID_AVAILABILITY_RANGE');
$db->exec("INSERT INTO office_inzet_availability VALUES (2,7,'2026-12-04 12:00:00','2026-12-04 14:00:00','available')");
assertThrows(fn()=>$reader->read('2026-12-04','2026-12-04'),'OVERLAPPING_AVAILABILITY');
echo "OfficeProjectInzetAvailabilityReaderTest OK\n";
