<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWindowMaterialTakeoff.php';
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcMaterialPricePreview.php';
use Brebo\Office\Calculation\OfficeCalcWindowMaterialTakeoff;
use Brebo\Office\Calculation\OfficeCalcMaterialPricePreview;
if (!extension_loaded('bcmath')) { fwrite(STDERR,"BCMath missing\n"); exit(2); }
$takeoff=OfficeCalcWindowMaterialTakeoff::preview(
 ['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2','height_m'=>'1.5'],
 [['housing_type_id'=>1,'homes'=>8,'items_per_home'=>2]],
 [['code'=>'BAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10']]
);
$result=OfficeCalcMaterialPricePreview::calculate($takeoff['lines'],[
 'BAND'=>['approved'=>true,'basis'=>'consumption_unit','currency'=>'EUR','unit_price'=>'2.50','source_reference'=>'sales:price:101']
]);
if ($result['purchase_cost_cents']!==25000 || $result['lines'][0]['priced_quantity']!=='100.0000') {
 throw new RuntimeException('Consumption-unit price must cover full purchased rolls');
}
echo "Consumption unit rounded purchase price: OK\n";
