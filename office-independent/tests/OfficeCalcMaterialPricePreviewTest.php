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
 [
  ['code'=>'BAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
  ['code'=>'SCREW','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100']
 ]
);
$prices=[
 'BAND'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'25.00','source_reference'=>'sales:price:101'],
 'SCREW'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'15.00','source_reference'=>'sales:price:102']
];
$result=OfficeCalcMaterialPricePreview::calculate($takeoff['lines'],$prices);
if ($result['purchase_cost_cents']!==25500) throw new RuntimeException('Unexpected material cost');
$prices['BAND']['approved']=false;
try { OfficeCalcMaterialPricePreview::calculate($takeoff['lines'],$prices); throw new RuntimeException('Unapproved price accepted'); }
catch (DomainException $expected) {}
echo "Reviewed material price preview: OK\n";
