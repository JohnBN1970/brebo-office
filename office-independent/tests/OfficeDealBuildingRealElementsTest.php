<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Crm/OfficeCrmDealBuildingLink.php';
require_once dirname(__DIR__).'/src/Project/OfficeBuildingElementRepository.php';
require_once dirname(__DIR__).'/src/Building/OfficeBuildingServiceRouter.php';
require_once dirname(__DIR__).'/src/Building/OfficeBuildingRecipeProposal.php';
require_once dirname(__DIR__).'/src/Building/OfficeDealBuildingRecipeContext.php';

use Brebo\Office\Building\OfficeDealBuildingRecipeContext;

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "OFFICE_ELEMENT_RECIPE_CONTEXT=SKIP sqlite unavailable\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_crm_deal_buildings (opportunity_id INTEGER, building_id INTEGER)');
$db->exec('CREATE TABLE office_buildings (id INTEGER PRIMARY KEY, building_name TEXT, active INTEGER)');
$db->exec('CREATE TABLE office_housing_types (id INTEGER PRIMARY KEY, building_id INTEGER)');
$db->exec('CREATE TABLE office_building_elements (id INTEGER PRIMARY KEY, building_id INTEGER, housing_type_id INTEGER, classification_code TEXT, element_code TEXT, description TEXT, unit TEXT, quantity TEXT, source_kind TEXT, source_reference TEXT)');
$db->exec("INSERT INTO office_buildings VALUES (17,'Building A',1)");
$db->exec('INSERT INTO office_crm_deal_buildings VALUES (9,17)');
$db->exec("INSERT INTO office_building_elements VALUES (1,17,NULL,'31','K-01','Kozijn hout','st','2.1250','drawing','D-01')");
$db->exec("INSERT INTO office_building_elements VALUES (2,17,NULL,'31','G-01','Glas HR++','m2','8.2500','measurement','M-01')");
$db->exec("INSERT INTO office_building_elements VALUES (3,17,NULL,'27','D-01','Dakvlak','m2','40','manual',NULL)");
$db->exec("INSERT INTO office_housing_types VALUES (4,17)");
$db->exec("INSERT INTO office_building_elements VALUES (4,17,4,'31','K-04','Kozijn woningtype','st','2','manual',NULL)");
putenv('OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED=enabled');
$result = (new OfficeDealBuildingRecipeContext($db))->proposeFromOfficeElements(9, ['kozijnen_leveren_plaatsen', 'glas_leveren']);
if (count($result['buildings']) !== 1 || !$result['requires_calculator_approval']) {
    throw new RuntimeException('Office context unavailable');
}
$proposal = $result['buildings'][0];
$found = [];
foreach ($proposal['lines'] as $line) {
    $found[$line['building_part_id'].'/'.$line['recipe_code']] = $line;
    if ($line['status'] !== 'requires_review' || $line['material_unit_cost_cents'] !== null) {
        throw new RuntimeException('Unapproved prices or recipes');
    }
}
if (($found['1/window_supply']['quantity'] ?? null) !== '2.1250'
    || ($found['2/glass_supply']['quantity'] ?? null) !== '8.2500'
    || (!isset($found['4/window_supply']) || $found['4/window_supply']['quantity'] !== null)
    || !in_array('Bouwdeel 4 is per woningtype; bepaal eerst de totale gebouwhoeveelheid', $proposal['questions'], true)
    || isset($found['2/glass_install'])
    || !in_array('Bouwdeel 3 vereist classificatiecontrole', $proposal['questions'], true)) {
    throw new RuntimeException('Incorrect building element mapping or precision');
}
$db->exec("UPDATE office_building_elements SET quantity='9' WHERE id=1");
if ($found['1/window_supply']['quantity'] !== '2.1250') {
    throw new RuntimeException('Proposal snapshot mutated after source update');
}
echo "OFFICE_ELEMENT_RECIPE_CONTEXT=PASS\n";
