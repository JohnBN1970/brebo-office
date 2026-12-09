<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcElementCostPreview.php';
use Brebo\Office\Calculation\OfficeCalcElementCostPreview;
if (!extension_loaded('bcmath')) { fwrite(STDERR,"BCMath missing\n"); exit(2); }
$args=[
 ['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2','height_m'=>'1.5'],
 [['housing_type_id'=>1,'homes'=>8,'items_per_home'=>2]],
 [
  ['code'=>'BAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
  ['code'=>'SCREW','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100']
 ],
 [
  'BAND'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'25.00','source_reference'=>'sales:price:101'],
  'SCREW'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'15.00','source_reference'=>'sales:price:102']
 ],
 [['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
];
$result=OfficeCalcElementCostPreview::calculate(...$args);
if ($result['direct_purchase_cost_cents']!==133500 || $result['labor_surcharge_cents']!==21600 || $result['before_tail_costs_cents']!==155100 || $result['tail_costs_included']!==false) {
 throw new RuntimeException('Unexpected building element total');
}
$args[4][0]['element_quantity']='17';
try { OfficeCalcElementCostPreview::calculate(...$args); throw new RuntimeException('Mismatched element count accepted'); }
catch (DomainException $expected) {}
echo "Building element cost preview: OK\n";
