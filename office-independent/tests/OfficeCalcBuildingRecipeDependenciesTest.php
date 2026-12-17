<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcBuildingRecipe.php';
use Brebo\Office\Calculation\OfficeCalcBuildingRecipe;

$expect=static function(bool $value,string $message):void { if (!$value) throw new RuntimeException($message); };
$reject=static function(callable $action,string $message):void { try {$action();} catch (DomainException) {return;} throw new RuntimeException($message); };
$source=['id'=>19,'building_id'=>4,'revision'=>2,'housing_type_id'=>null,'quantity'=>'16','unit'=>'st','description'=>'16 kozijnen'];
$input=['recipe_instance_id'=>'linked','recipe_name'=>'Kozijnmontage met gekoppelde regels','width_m'=>'1.2','height_m'=>'1.5','lines'=>[
    ['key'=>'labor','description'=>'Montage per benodigde meter','cost_type'=>'labor','unit'=>'uur','basis'=>'line','parent_line_key'=>'wood','factor'=>'0.15','unit_cost'=>'55'],
    ['key'=>'screws','description'=>'Bevestiging','cost_type'=>'material','unit'=>'st','basis'=>'line','parent_line_key'=>'wood','factor'=>'4','unit_cost'=>'15','package_size'=>'100','price_basis'=>'package'],
    ['key'=>'wood','description'=>'Stelhout','cost_type'=>'material','unit'=>'m','basis'=>'perimeter_m','factor'=>'1','unit_cost'=>'999','loss_pct'=>'10','package_size'=>'6'],
    ['key'=>'glue','description'=>'Lijm per bevestiging','cost_type'=>'material','unit'=>'l','basis'=>'line','parent_line_key'=>'screws','factor'=>'0.001','unit_cost'=>'10'],
]];
$price=['unit'=>'m','unit_price'=>'4.0000','source_reference'=>'catalogue:fixture:price-1'];
$prices=['wood'=>$price];
$result=OfficeCalcBuildingRecipe::calculate($input,$source,$prices);
$lines=array_column($result['lines'],null,'key');
$expect(array_column($result['lines'],'key')===['labor','screws','wood','glue'],'Presentation order is retained');
$expect($result['dependency_order']===['wood','labor','screws','glue'],'Later parent is calculated before its dependents');
$expect($lines['wood']['required_quantity']==='95.0400' && $lines['wood']['purchase_quantity']==='96.0000','Parent loss and packaging remain separate');
$expect($lines['screws']['source_quantity']==='95.0400' && $lines['screws']['required_quantity']==='380.1600'
    && $lines['screws']['canonical_quantity']==='4.0000','Child uses consumption, not rounded parent purchase');
$expect($lines['glue']['source_quantity']==='380.1600' && $lines['glue']['required_quantity']==='0.3801','Grandchild follows consumption, not parent package count');
$expect($lines['labor']['hours']==='14.2560' && $lines['labor']['cost_total']==='784.08000000','Labor follows the explicit dependent quantity');
$expect($result['direct_cost']==='1231.88100000','Dependent costs total once with unchanged price basis');
$expect($lines['wood']['unit_cost']==='4.0000' && $lines['wood']['price_source']===$price,'Server-resolved price snapshot remains authoritative');
$expect($result['input']['lines'][0]['parent_line_key']==='wood' && $result['input']['lines'][2]['parent_line_key']===null,'Dependency is persisted in the normal recipe snapshot');

$manual=$input;
$manual['lines'][2]['manual_quantity']='100';
$manualResult=OfficeCalcBuildingRecipe::calculate($manual,$source,$prices);
$manualLines=array_column($manualResult['lines'],null,'key');
$expect($manualLines['wood']['purchase_quantity']==='102.0000' && $manualLines['labor']['hours']==='15.0000','Parent manual consumption propagates without purchase overstatement');
$expect($manualResult['direct_cost']==='1297.00000000','Manual parent gives reproducible exact total');
$frozenChild=$manual;
$frozenChild['lines'][1]['manual_quantity']='200';
$frozen=OfficeCalcBuildingRecipe::calculate($frozenChild,$source,$prices);
$frozenLines=array_column($frozen['lines'],null,'key');
$expect($frozenLines['screws']['required_quantity']==='200.0000' && $frozenLines['glue']['required_quantity']==='0.2000','Explicit child override drives its own descendants');
$legacyEditor=$frozen['input'];
unset($legacyEditor['lines'][0]['parent_line_key'],$legacyEditor['lines'][1]['manual_quantity']);
$roundtrip=OfficeCalcBuildingRecipe::calculate($legacyEditor,$source,$prices,$frozen['input']);
$expect($roundtrip['lines']===$frozen['lines'],'Omitted fields preserve dependency and manual override');
$reset=$frozen['input'];
$reset['lines'][2]['manual_quantity']='';
$reset['lines'][1]['manual_quantity']='';
$resetResult=OfficeCalcBuildingRecipe::calculate($reset,$source,$prices,$frozen['input']);
$expect($resetResult['lines']===$result['lines'],'Explicit empty overrides restore dependent formulas');
$resetDependency=$input;
$resetDependency['lines'][0]['basis']='item';
$resetDependency['lines'][0]['parent_line_key']='';
$resetDependency['lines'][0]['factor']='1.5';
$resetLines=array_column(OfficeCalcBuildingRecipe::calculate($resetDependency,$source,$prices)['lines'],null,'key');
$expect($resetLines['labor']['hours']==='24.0000' && $resetLines['labor']['parent_line_key']===null,'Direct building basis explicitly resets a dependency');

$shuffled=$input;
$shuffled['lines']=array_reverse($shuffled['lines']);
$shuffleResult=OfficeCalcBuildingRecipe::calculate($shuffled,$source,$prices);
$expect($shuffleResult['direct_cost']===$result['direct_cost'],'Calculation is independent of entered row order');
foreach ([
    static function(array $v):array {$v['lines'][0]['parent_line_key']='missing';return $v;},
    static function(array $v):array {$v['lines'][0]['parent_line_key']='labor';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='labor';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='glue';return $v;},
    static function(array $v):array {$v['lines'][2]['basis']='line';$v['lines'][2]['parent_line_key']='labor';$v['lines'][0]['manual_quantity']='2';$v['lines'][2]['manual_quantity']='3';return $v;},
    static function(array $v):array {unset($v['lines'][0]['parent_line_key']);return $v;},
    static function(array $v):array {$v['lines'][0]['parent_line_key']=['wood'];return $v;},
    static function(array $v):array {$v['lines'][0]['basis']='item';return $v;},
    static function(array $v):array {$v['lines'][3]['key']='wood';return $v;},
] as $change) {
    $bad=$change($input);
    $reject(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source,$prices),'Invalid, ambiguous or cyclic dependency must fail before persistence');
}

// The same recipe kernel works across disciplines, without a dwelling type or rectangular dimensions.
$scenarios=[
    ['description'=>'Schilderwerk gevel','quantity'=>'120','unit'=>'m²','recipe'=>'paint','factor'=>'0.25','basis'=>'area_m2','cost_type'=>'labor','line_unit'=>'uur','unit_cost'=>'40','expected'=>'1200.00000000'],
    ['description'=>'Dakbedekking','quantity'=>'60','unit'=>'m2','recipe'=>'roof','factor'=>'1.05','basis'=>'source','cost_type'=>'material','line_unit'=>'m2','unit_cost'=>'12','expected'=>'756.00000000'],
    ['description'=>'Installatie leiding','quantity'=>'25','unit'=>'m','recipe'=>'pipe','factor'=>'0.4','basis'=>'source','cost_type'=>'labor','line_unit'=>'uur','unit_cost'=>'50','expected'=>'500.00000000'],
    ['description'=>'Fundering beton','quantity'=>'8','unit'=>'m3','recipe'=>'foundation','factor'=>'1','basis'=>'source','cost_type'=>'material','line_unit'=>'m3','unit_cost'=>'110','expected'=>'880.00000000'],
    ['description'=>'Staalconstructie','quantity'=>'400','unit'=>'kg','recipe'=>'steel','factor'=>'1','basis'=>'source','cost_type'=>'subcontract','line_unit'=>'kg','unit_cost'=>'3.5','expected'=>'1400.00000000'],
    ['description'=>'Materieelinzet','quantity'=>'3','unit'=>'dag','recipe'=>'equipment','factor'=>'1','basis'=>'source','cost_type'=>'equipment','line_unit'=>'dag','unit_cost'=>'150','expected'=>'450.00000000'],
    ['description'=>'Bouwplaatsvoorziening','quantity'=>'1','unit'=>'post','recipe'=>'site','factor'=>'1','basis'=>'source','cost_type'=>'other','line_unit'=>'post','unit_cost'=>'250','expected'=>'250.00000000']
];
foreach($scenarios as $case){
    $native=array_replace($source,['quantity'=>$case['quantity'],'unit'=>$case['unit'],'description'=>$case['description']]);
    $general=['recipe_instance_id'=>$case['recipe'],'recipe_name'=>$case['description'],'lines'=>[
        ['key'=>'work','description'=>$case['description'],'cost_type'=>$case['cost_type'],'unit'=>$case['line_unit'],'basis'=>$case['basis'],
            'factor'=>$case['factor'],'unit_cost'=>$case['unit_cost']]
    ]];
    $projection=OfficeCalcBuildingRecipe::calculate($general,$native);
    $expect($projection['geometry']===null&&$projection['direct_cost']===$case['expected'],'Native quantity without window geometry: '.$case['description']);
}
$panels=array_replace($source,['quantity'=>'10','unit'=>'st','description'=>'Plafondpanelen']);
$panelRecipe=['recipe_instance_id'=>'ceiling','recipe_name'=>'Plafondpanelen','width_m'=>'0.6','height_m'=>'1.2','lines'=>[
    ['key'=>'surface','description'=>'Afwerken plafondpanelen','cost_type'=>'material','unit'=>'m2','basis'=>'area_m2','factor'=>'1','unit_cost'=>'10'],
    ['key'=>'edge','description'=>'Randafwerking','cost_type'=>'labor','unit'=>'uur','basis'=>'perimeter_m','factor'=>'0.1','unit_cost'=>'50']
]];
$panelResult=OfficeCalcBuildingRecipe::calculate($panelRecipe,$panels);
$expect($panelResult['geometry']['area_total_m2']==='7.2000'&&$panelResult['geometry']['perimeter_total_m']==='36.0000'
    &&!isset($panelResult['geometry']['discipline'],$panelResult['geometry']['housing_types'])
    &&$panelResult['direct_cost']==='252.00000000','Generic rectangular panels require no fabricated window or housing identity');
$linear=array_replace($source,['quantity'=>'25','unit'=>'m','description'=>'Leiding']);
$invalid=$panelRecipe;$invalid['width_m']='';$invalid['height_m']='';
$reject(fn()=>OfficeCalcBuildingRecipe::calculate($invalid,$linear),'A linear source must never imply area or perimeter');
echo "OFFICE_CALC_GENERIC_RECIPE_DISCIPLINES=PASS\n";

echo "OFFICE_CALC_BUILDING_RECIPE_DEPENDENCIES=PASS\n";
