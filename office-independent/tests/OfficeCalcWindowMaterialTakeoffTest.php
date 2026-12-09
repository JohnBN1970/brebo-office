<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWindowMaterialTakeoff.php';
use Brebo\Office\Calculation\OfficeCalcWindowMaterialTakeoff;
if (!extension_loaded('bcmath')) { fwrite(STDERR, "BCMath missing\n"); exit(2); }
function same(string $expected,string $actual,string $field): void { if (bccomp($expected,$actual,4)!==0) throw new RuntimeException($field.': '.$actual); }
$type=['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2000','height_m'=>'1.5000'];
$housing=[['housing_type_id'=>1,'homes'=>8,'items_per_home'=>2]];
$result=OfficeCalcWindowMaterialTakeoff::preview($type,$housing,[
 ['code'=>'COMPRIBAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
 ['code'=>'SCHROEVEN','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100'],
 ['code'=>'PUR','basis'=>'item','unit'=>'bus','per_basis'=>'0.5','loss_pct'=>'0','package_size'=>'1'],
]);
same('16',$result['geometry']['items_total'],'window count');
same('95.04',$result['lines'][0]['required_quantity'],'compriband incl loss');
same('100',$result['lines'][0]['purchase_quantity'],'compriband purchased');
if ($result['lines'][0]['package_count']!==10) throw new RuntimeException('compriband packages');
same('128',$result['lines'][1]['required_quantity'],'screws needed');
if ($result['lines'][1]['package_count']!==2) throw new RuntimeException('screw boxes');
same('8',$result['lines'][2]['required_quantity'],'PUR');
echo "Window material takeoff: OK\n";
