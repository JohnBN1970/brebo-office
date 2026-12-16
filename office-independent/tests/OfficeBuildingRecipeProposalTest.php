<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Building/OfficeBuildingServiceRouter.php';
require_once dirname(__DIR__).'/src/Building/OfficeBuildingRecipeProposal.php';

use Brebo\Office\Building\OfficeBuildingServiceRouter;
use Brebo\Office\Building\OfficeBuildingRecipeProposal;

$building = ['id' => 17, 'parts' => [
    ['id' => 'K-01', 'type' => 'kozijn', 'quantity' => '8'],
    ['id' => 'GL-01', 'type' => 'glas', 'quantity' => '4'],
]];
$routing = OfficeBuildingServiceRouter::propose($building, [
    'id' => 9,
    'services' => ['kozijnen_leveren_plaatsen', 'glas_leveren', 'bouwadvies'],
]);
$proposal = OfficeBuildingRecipeProposal::fromRouting($routing);
if ($proposal['status'] !== 'proposed' || !$proposal['requires_calculator_approval']) {
    throw new RuntimeException('Proposal must remain unapproved');
}
$codes = [];
foreach ($proposal['lines'] as $line) {
    $codes[$line['building_part_id']][] = $line['recipe_code'];
    if ($line['status'] !== 'requires_review' || $line['labor_norm'] !== null
        || $line['material_unit_cost_cents'] !== null) {
        throw new RuntimeException('Agent proposal may not invent rates or approval');
    }
}
if (!in_array('window_supply', $codes['K-01'] ?? [], true)
    || !in_array('install', $codes['K-01'] ?? [], true)
    || !in_array('glass_supply', $codes['GL-01'] ?? [], true)
    || in_array('glass_install', $codes['GL-01'] ?? [], true)) {
    throw new RuntimeException('Incorrect service-to-building-part routing');
}
foreach ($proposal['lines'] as $line) {
    if (in_array($line['recipe_code'], ['seal', 'equipment'], true)
        && ($line['quantity'] !== null || $line['unit'] !== null)) {
        throw new RuntimeException('Seal and equipment quantities require explicit calculator measurement');
    }
}
if ($proposal['questions'] === [] || $building['parts'][0]['quantity'] !== '8') {
    throw new RuntimeException('Scope questions or building snapshot lost');
}
echo "BUILDING_RECIPE_PROPOSAL=PASS\n";
