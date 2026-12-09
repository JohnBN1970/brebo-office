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
echo "OFFICE_CALC_BUILDING_RECIPE_DEPENDENCIES=PASS\n";
