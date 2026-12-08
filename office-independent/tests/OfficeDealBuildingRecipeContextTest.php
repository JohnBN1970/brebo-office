<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealBuildingLink.php';
require_once dirname(__DIR__).'/src/Building/OfficeBuildingServiceRouter.php';
require_once dirname(__DIR__).'/src/Building/OfficeBuildingRecipeProposal.php';
require_once dirname(__DIR__).'/src/Building/OfficeDealBuildingRecipeContext.php';

use Brebo\Office\Building\OfficeDealBuildingRecipeContext;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "DEAL_BUILDING_RECIPE_CONTEXT=SKIP sqlite unavailable\n";
    exit(0);
}
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE office_crm_deal_buildings (opportunity_id INTEGER, building_id INTEGER)');
$db->exec('CREATE TABLE office_buildings (id INTEGER PRIMARY KEY, building_name TEXT, active INTEGER)');
$db->exec("INSERT INTO office_buildings VALUES (17,'Building A',1),(18,'Building B',1)");
$db->exec('INSERT INTO office_crm_deal_buildings VALUES (9,17),(9,18)');
$context = new OfficeDealBuildingRecipeContext($db);
$result = $context->propose(9, ['kozijnen_leveren_plaatsen'], static function (int $id): array {
    return [['id' => 'K-'.$id, 'type' => 'kozijn', 'quantity' => '2']];
});
if (count($result['buildings']) !== 2 || !$result['requires_calculator_approval']) {
    throw new RuntimeException('Multi-building deal context lost');
}
foreach ($result['buildings'] as $building) {
    if (count($building['lines']) !== 4 || $building['status'] !== 'proposed') {
        throw new RuntimeException('Building scoped recipe candidates incorrect');
    }
}
$db->exec('UPDATE office_buildings SET active=0 WHERE id=18');
try {
    $context->propose(9, ['montage'], static fn(int $id): array => []);
    throw new RuntimeException('Inactive building should fail');
} catch (RuntimeException $expected) {
    if ($expected->getMessage() !== 'Linked building unavailable') {
        throw $expected;
    }
}
echo "DEAL_BUILDING_RECIPE_CONTEXT=PASS\n";
