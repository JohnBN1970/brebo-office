<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Building/OfficeBuildingServiceRouter.php';

use Brebo\Office\Building\OfficeBuildingServiceRouter;

$building = ['id' => 17, 'parts' => [['id' => 'K-01', 'type' => 'kozijn', 'quantity' => 8]]];
$deal = ['id' => 9, 'services' => ['kozijnen_leveren_plaatsen', 'bouwadvies']];
$result = OfficeBuildingServiceRouter::propose($building, $deal);
if ($result['status'] !== 'proposed' || $result['requires_calculator_approval'] !== true) {
    throw new RuntimeException('Proposal must require approval');
}
if (count($result['recipe_candidates']) !== count(array_unique($result['recipe_candidates']))) {
    throw new RuntimeException('Duplicate recipe candidates');
}
foreach (['window_supply', 'install', 'technical_report'] as $required) {
    if (!in_array($required, $result['recipe_candidates'], true)) {
        throw new RuntimeException('Missing recipe: '.$required);
    }
}
if ($result['building_part_snapshot'] !== $building['parts']) {
    throw new RuntimeException('Building part snapshot changed');
}
try {
    OfficeBuildingServiceRouter::propose($building, ['id' => 9, 'services' => ['unknown']]);
    throw new RuntimeException('Unknown service accepted');
} catch (InvalidArgumentException $expected) {
}
echo "BUILDING_SERVICE_ROUTER=PASS\n";
