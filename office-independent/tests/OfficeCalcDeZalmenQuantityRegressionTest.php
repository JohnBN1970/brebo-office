<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcTypeQuantities.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcWindowMaterialTakeoff.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcBuildingRecipe.php';
use Brebo\Office\Calculation\OfficeCalcTypeQuantities;
use Brebo\Office\Calculation\OfficeCalcWindowMaterialTakeoff;
use Brebo\Office\Calculation\OfficeCalcBuildingRecipe;

$assert = static function(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
// Workbook De Zalmen Doorwerth: physical take-off is the oracle, no draft rates.
$marks = [
    ['Aa','1.865','1.935',36], ['Ab','1.865','1.935',36], ['Ac','1.865','1.935',36],
    ['B','2.755','2.550',36], ['C','2.150','2.550',36], ['D','2.055','1.475',36],
    ['E','2.970','1.475',36], ['F','1.830','0.750',21], ['G','2.500','1.600',3], ['H','0.700','1.600',3],
];
$items = $area = $perimeter = '0.0000';
foreach ($marks as [$mark,$width,$height,$count]) {
    $type = ['code'=>$mark,'discipline'=>'kozijnen','width_m'=>$width,'height_m'=>$height];
    $scope = [['housing_type_id'=>1,'homes'=>$count,'items_per_home'=>1]];
    $geometry = OfficeCalcTypeQuantities::calculate($type, $scope);
    $items = bcadd($items, $geometry['items_total'], 4);
    $area = bcadd($area, $geometry['area_total_m2'], 4);
    $perimeter = bcadd($perimeter, $geometry['perimeter_total_m'], 4);
    $takeoff = OfficeCalcWindowMaterialTakeoff::preview($type, $scope, [['code'=>'area','basis'=>'area_m2','unit'=>'m2','per_basis'=>'1']]);
    $assert($takeoff['lines'][0]['required_quantity'] === $geometry['area_total_m2'], 'Shared take-off uses exact type scope');
}
$assert($items === '279.0000' && $area === '1151.0367' && $perimeter === '2262.1200', 'De Zalmen quantities must preserve repeated-item precision');
$type = ['code'=>'Aa','discipline'=>'kozijnen','width_m'=>'1.865','height_m'=>'1.935'];
$precise = OfficeCalcTypeQuantities::calculate($type, [['housing_type_id'=>1,'homes'=>36,'items_per_home'=>1]]);
$assert($precise['area_per_item_m2'] === '3.60877500' && $precise['area_total_m2'] === '129.9159', 'Do not truncate area per item before repeat multiplication');
$source = ['id'=>1,'building_id'=>1,'housing_type_id'=>1,'quantity'=>'16','unit'=>'st','revision'=>1];
$input = ['recipe_instance_id'=>'sixteen','recipe_name'=>'Kozijnen','width_m'=>'1.865','height_m'=>'1.935','lines'=>[
    ['key'=>'glass','description'=>'Glas','cost_type'=>'material','unit'=>'m2','basis'=>'area_m2','factor'=>'1','unit_cost'=>'10'],
    ['key'=>'labor','description'=>'Montage','cost_type'=>'labor','unit'=>'uur','basis'=>'item','factor'=>'2','unit_cost'=>'45'],
]];
$sixteen = OfficeCalcBuildingRecipe::calculate($input, $source);
$source['quantity'] = '17'; $source['revision'] = 2;
$seventeen = OfficeCalcBuildingRecipe::calculate($input, $source, [], $sixteen['input']);
$assert($sixteen['geometry']['area_total_m2'] === '57.7404' && $seventeen['geometry']['area_total_m2'] === '61.3491', '16 to 17 uses shared high-precision geometry');
$assert($sixteen['labor_hours'] === '32.0000' && $seventeen['labor_hours'] === '34.0000', 'Physical change propagates to labor');
$assert($sixteen['lines'][0]['unit_cost'] === $seventeen['lines'][0]['unit_cost'], 'Quantity recalculation preserves price snapshot');
echo "OFFICE_CALC_DE_ZALMEN_QUANTITY_REGRESSION_PASS\n";
