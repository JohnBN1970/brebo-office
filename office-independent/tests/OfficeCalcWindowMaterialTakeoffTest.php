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
// Quantity change must propagate to material need and purchasing packs.
$housing17=[['housing_type_id'=>1,'homes'=>17,'items_per_home'=>1]];
$changed=OfficeCalcWindowMaterialTakeoff::preview($type,$housing17,[
 ['code'=>'COMPRIBAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
 ['code'=>'SCHROEVEN','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100'],
 ['code'=>'PUR','basis'=>'item','unit'=>'bus','per_basis'=>'0.5','loss_pct'=>'0','package_size'=>'1'],
]);
same('17',$changed['geometry']['items_total'],'changed window count');
same('100.98',$changed['lines'][0]['required_quantity'],'changed compriband need');
same('110',$changed['lines'][0]['purchase_quantity'],'changed compriband purchase');
if ($changed['lines'][0]['package_count']!==11) throw new RuntimeException('changed compriband packages');
same('136',$changed['lines'][1]['required_quantity'],'changed screw need');
if ($changed['lines'][1]['package_count']!==2) throw new RuntimeException('changed screw boxes');
same('8.5',$changed['lines'][2]['required_quantity'],'changed PUR need');
// Separate prepared quantity from the budget, with fictitious reviewed facts.
$piece=['id'=>'head','profile_key'=>'wood-44x69','scope_key'=>'building-1:type-A',
 'source_ref'=>'office:measurement:1','source_revision'=>2,'approved'=>true,
 'angle_deg'=>90,'other_processing'=>false,'length_mm'=>1800,'count'=>10];
$stock=['supplier_article_id'=>101,'price_id'=>301,'source_reference'=>'sales:price:301',
 'length_source_ref'=>'office:catalog:101','length_source_revision'=>1,'profile_key'=>'wood-44x69',
 'approved'=>true,'currency'=>'EUR','stock_length_mm'=>4000,'pack_size'=>1,'price_basis'=>'stock','unit_price'=>'9.00'];
$longer=array_replace($stock,['supplier_article_id'=>102,'price_id'=>302,'source_reference'=>'sales:price:302',
 'length_source_ref'=>'office:catalog:102','stock_length_mm'=>6000,'unit_price'=>'10.00']);
$parameters=['kerf_mm'=>3,'end_trim_mm'=>5,'min_reusable_mm'=>300,'max_handling_mm'=>6500];
$budget=['code'=>'PROFILE','unit'=>'m','base_quantity'=>'18.0000','required_quantity'=>'19.8000','purchase_quantity'=>'20.0000'];
$preview=OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$stock],$parameters);
$plan=$preview['cutting_plan']['chosen'];
if ($plan['used_stock_count']!==5 || $plan['net_mm']!==18000 || $plan['gross_purchase_mm']!==20000
    || $plan['kerf_mm']!==30 || $plan['end_trim_mm']!==50 || $plan['reusable_rest_mm']!==1920
    || $plan['unusable_rest_mm']!==0 || $plan['unused_stock_mm']!==0 || $plan['cost_cents']!=='4500')
    throw new RuntimeException('Linear cutting reconciliation');
if ($preview['budgeted']!==$budget || $preview['prepared']['purchase_quantity_m']!=='20.0000'
    || $preview['prepared']['includes_cutting_loss']!==true || $preview['prepared']['includes_packaging_rounding']!==true)
    throw new RuntimeException('Budget and preparation must be separate, no double loss');
$compare=OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$stock,$longer],$parameters);
if ($compare['cutting_plan']['chosen']['variant']['supplier_article_id']!==102
    || $compare['cutting_plan']['chosen']['cost_cents']!=='4000'
    || $compare['cutting_plan']['chosen']['gross_purchase_mm']!==24000
    || $compare['cutting_plan']['alternatives'][0]['variant']['supplier_article_id']!==101
    || $compare['cutting_plan']['global_optimum_proven']!==false)
    throw new RuntimeException('Cheaper variant can use more stock; no global-optimality claim');
if ($compare!==OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$longer,$stock],$parameters))
    throw new RuntimeException('Variant order changed plan');
$packed=array_replace($stock,['pack_size'=>3,'price_basis'=>'package','unit_price'=>'23.50']);
$p=OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$packed],$parameters)['cutting_plan']['chosen'];
if ($p['used_stock_count']!==5 || $p['purchased_stock_count']!==6 || $p['package_count']!==2
    || $p['unused_stock_mm']!==4000 || $p['cost_cents']!=='4700'
    || $p['gross_purchase_mm']!==$p['net_mm']+$p['waste_mm']+$p['reusable_rest_mm']+$p['unused_stock_mm'])
    throw new RuntimeException('Whole packages, unused bars and cost reconciliation');
$meter=array_replace($stock,['price_basis'=>'m','unit_price'=>'2.3456']);
$p=OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$meter],$parameters)['cutting_plan']['chosen'];
if ($p['cost_eur_exact']!=='46.91200000' || $p['cost_cents']!=='4691')
    throw new RuntimeException('Explicit price per metre and exact cent rounding');
$blocked=static function(callable $fn):void {
    try { $fn(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Invalid cutting source accepted');
};
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[array_replace($piece,['approved'=>false])],[$stock],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[array_replace($piece,['angle_deg'=>45])],[$stock],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$stock,$stock],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$stock],array_replace($parameters,['max_handling_mm'=>3000])));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[$stock+[]],array_replace($parameters,['kerf_mm'=>0])));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting(array_replace($budget,['base_quantity'=>'17.9999']),[$piece],[$stock],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[array_replace($stock,['profile_key'=>'wrong-profile'])],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[array_replace($stock,['unit_price'=>'unknown'])],$parameters));
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece],[array_replace($stock,['stock_length_mm'=>1802])],$parameters));
$other=array_replace($piece,['id'=>'sill','scope_key'=>'building-2:type-A','count'=>1]);
$blocked(static fn()=>OfficeCalcWindowMaterialTakeoff::previewCutting($budget,[$piece,$other],[$stock],$parameters));
echo "OFFICE_CALC_LINEAR_CUTTING_PROPOSAL_OK\n";
echo "Window material takeoff: OK\n";
