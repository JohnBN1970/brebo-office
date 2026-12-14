<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcElementCostPreview.php';
use Brebo\Office\Calculation\OfficeCalcElementCostPreview;
$type=['code'=>'T','discipline'=>'kozijnen','width_m'=>'1.2','height_m'=>'1.5'];
$recipe=[
 ['code'=>'BAND','basis'=>'perimeter_m','unit'=>'m','per_basis'=>'1','loss_pct'=>'10','package_size'=>'10'],
 ['code'=>'SCREW','basis'=>'item','unit'=>'st','per_basis'=>'8','loss_pct'=>'0','package_size'=>'100'],
];
$prices=[
 'BAND'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'25.00','source_reference'=>'sales:price:101'],
 'SCREW'=>['approved'=>true,'basis'=>'package','currency'=>'EUR','unit_price'=>'15.00','source_reference'=>'sales:price:102'],
];
$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$calculate=static function(int $windows,string $hours)use($type,$recipe,$prices):array{
 return OfficeCalcElementCostPreview::calculate($type,[['housing_type_id'=>1,'homes'=>$windows,'items_per_home'=>1]],$recipe,$prices,[
  ['role_code'=>'MONTEUR','hours'=>$hours,'purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>(string)$windows]
 ]);
};
$base=$calculate(16,'24');
$changed=$calculate(17,'25.5');
foreach([
 [$base,16,10,2,28000,108000,21600,136000,157600],
 [$changed,17,11,2,30500,114750,22950,145250,168200],
]as[$result,$count,$bandPacks,$screwPacks,$material,$labor,$surcharge,$purchase,$total]){
 $expect((int)$result['building_element']['items_total']===$count,'Window count');
 $expect($result['material_takeoff'][0]['package_count']===$bandPacks,'Band packaging');
 $expect($result['material_takeoff'][1]['package_count']===$screwPacks,'Screw packaging');
 $expect($result['material_prices']['purchase_cost_cents']===$material,'Approved material snapshot cost');
 $expect($result['labor']['purchase_cost_cents']===$labor,'Labor hours and purchase rate');
 $expect($result['labor_surcharge_cents']===$surcharge,'Labor surcharge');
 $expect($result['direct_purchase_cost_cents']===$purchase,'Combined direct purchase cost');
 $expect($result['before_tail_costs_cents']===$total,'Combined total before tail costs');
 $expect($result['tail_costs_included']===false&&$result['status']==='preview_only','Preview is not final sales price');
}
$expect($changed['before_tail_costs_cents']-$base['before_tail_costs_cents']===10600,'16 to 17 delta');
// Norm-based labor is recomputed from approved building quantity, not copied from the old draft.
$normPreview=static function(int $windows)use($type,$recipe,$prices):array{
 return OfficeCalcElementCostPreview::calculate($type,[['housing_type_id'=>1,'homes'=>$windows,'items_per_home'=>1]],$recipe,$prices,[
  ['role_code'=>'MONTEUR','hours_per_element'=>'1.5','purchase_hourly_rate'=>'45',
   'surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>(string)$windows]
 ]);
};
$norm16=$normPreview(16);
$norm17=$normPreview(17);
$expect($norm16['labor']['lines'][0]['hours']==='24.0000','16 windows norm hours');
$expect($norm17['labor']['lines'][0]['hours']==='25.5000','17 windows norm hours');
$expect($norm16['before_tail_costs_cents']===157600&&$norm17['before_tail_costs_cents']===168200,
 'Norm-driven material and labor totals');
$rejectNorm=static function(callable $run):void{
 try{$run();}catch(DomainException){return;}
 throw new RuntimeException('Mixed fixed hours and labor norm accepted');
};
$rejectNorm(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>17,'items_per_home'=>1]],$recipe,$prices,
 [['role_code'=>'MONTEUR','hours'=>'24','hours_per_element'=>'1.5',
   'purchase_hourly_rate'=>'45','surcharge_pct'=>'20',
   'quantity_source'=>'approved_element_takeoff','element_quantity'=>'17']]
));
// Norms must be non-negative, numeric and tied to the current takeoff.
foreach (['-1','abc','1,5','1.12345'] as $badNorm) {
 $rejectNorm(static fn()=>OfficeCalcElementCostPreview::calculate(
  $type,[['housing_type_id'=>1,'homes'=>17,'items_per_home'=>1]],$recipe,$prices,
  [['role_code'=>'MONTEUR','hours_per_element'=>$badNorm,'purchase_hourly_rate'=>'45',
    'surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'17']]
 ));
}
$rejectNorm(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>17,'items_per_home'=>1]],$recipe,$prices,
 [['role_code'=>'MONTEUR','hours_per_element'=>'1.5','purchase_hourly_rate'=>'45',
   'surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
));
// Reject stale building quantities, unapproved catalog prices and mismatched units.
$reject=static function(callable $run,string $label):void{
 try{$run();}catch(DomainException){return;}
 throw new RuntimeException('Expected rejection: '.$label);
};
$reject(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>17,'items_per_home'=>1]],$recipe,$prices,
 [['role_code'=>'MONTEUR','hours'=>'25.5','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
),'stale 16-window labor quantity for 17-window takeoff');
$unapproved=$prices;
$unapproved['BAND']['approved']=false;
$reject(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>16,'items_per_home'=>1]],$recipe,$unapproved,
 [['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
),'unapproved supplier price');
$untraceable=$prices;
$untraceable['SCREW']['source_reference']='';
$reject(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>16,'items_per_home'=>1]],$recipe,$untraceable,
 [['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
),'missing price provenance');
$reject(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>16,'items_per_home'=>1]],$recipe,$prices,
 [['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'manual','element_quantity'=>'16']]
),'unverified labor source');

// A duplicated line must never inflate the approved material subtotal.
$duplicate=$recipe;
$duplicate[]=$recipe[0];
$reject(static fn()=>OfficeCalcElementCostPreview::calculate(
 $type,[['housing_type_id'=>1,'homes'=>16,'items_per_home'=>1]],$duplicate,$prices,
 [['role_code'=>'MONTEUR','hours'=>'24','purchase_hourly_rate'=>'45','surcharge_pct'=>'20','quantity_source'=>'approved_element_takeoff','element_quantity'=>'16']]
),'duplicate recipe material line');
echo "OFFICE_CALC_WINDOW_FULL_COST=PASS\n";
