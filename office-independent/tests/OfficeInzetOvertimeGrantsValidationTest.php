<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Inzet/OfficeInzetOvertimeGrants.php';

use Brebo\Office\Inzet\OfficeInzetOvertimeGrants;

$validate = new ReflectionMethod(OfficeInzetOvertimeGrants::class, 'validate');
$valid = [42, '2026-12-15', [7], '20:00', 'individual', 'projectleider', 'Gepland avondwerk', [42]];
$validate->invokeArgs(null, $valid);

$invalid = [
    [0, '2026-12-15', [7], '20:00', 'individual', 'planner', 'reden', [42]],
    [42, '2026-12-15', [7], '20:00', 'individual', 'planner', 'reden', [99]],
    [42, '2026-02-30', [7], '20:00', 'individual', 'planner', 'reden', [42]],
    [42, '2026-12-15', [0], '20:00', 'individual', 'planner', 'reden', [42]],
    [42, '2026-12-15', [7], '18:00', 'individual', 'planner', 'reden', [42]],
    [42, '2026-12-15', [7], '24:00', 'individual', 'planner', 'reden', [42]],
    [42, '2026-12-15', [7], '20:00', 'unknown', 'planner', 'reden', [42]],
    [42, '2026-12-15', [7], '20:00', 'individual', '', 'reden', [42]],
    [42, '2026-12-15', [7], '20:00', 'individual', 'planner', ' ', [42]],
];
foreach ($invalid as $case) {
    try {
        $validate->invokeArgs(null, $case);
    } catch (DomainException $expected) {
        continue;
    }
    throw new RuntimeException('Invalid overtime grant input accepted: '.json_encode($case));
}
echo "OnSite overtime grant validation PASS\n";

putenv('OFFICE_ONSITE_LIVE_END=20:00');
try {
    $validate->invokeArgs(null,$valid);
    throw new RuntimeException('Grant at configured end accepted');
} catch (DomainException $expected) {}
$custom=$valid;$custom[3]='21:00';$validate->invokeArgs(null,$custom);
putenv('OFFICE_ONSITE_LIVE_END=16:00');
$custom[3]='17:00';$validate->invokeArgs(null,$custom);
putenv('OFFICE_ONSITE_LIVE_END');
echo "ONSITE_OVERTIME_CONFIGURED_END_VALIDATION_PASS\\n";
