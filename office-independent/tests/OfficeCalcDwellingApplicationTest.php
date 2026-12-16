<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcBuildingRecipe.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcQuantityControl.php';
use Brebo\Office\Calculation\{OfficeCalcBuildingRecipe,OfficeCalcQuantityControl};
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$deny=static function(callable $fn):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException('Expected invalid dwelling application');};
$source=['id'=>19,'revision'=>2,'building_id'=>4,'housing_type_id'=>401,'quantity'=>'16','unit'=>'st'];
$object=static fn(int $id,?string $q=null,array $lines=[]):array=>['dwelling_id'=>$id,'selected'=>'1','dwelling_code'=>'A'.$id,
    'dwelling_revision'=>str_repeat('b',64),'quantity'=>$q,'reason'=>'Fictieve afwijking','line_quantities'=>$lines];
$snapshot=['schema'=>1,'mode'=>'selection','building_id'=>4,'housing_type_id'=>401,'element_id'=>19,'element_revision'=>2,
    'source_hash'=>str_repeat('a',64),'quantity_per_dwelling'=>'2','objects'=>[7001=>$object(7001),7002=>$object(7002,'3'),7003=>$object(7003,'0')]];
$input=['recipe_instance_id'=>'homes','recipe_name'=>'Woningtype A','recipe_quantity'=>'','dwelling_application'=>$snapshot,'lines'=>[
    ['key'=>'frames','description'=>'Materiaal','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'1','unit_cost'=>'80','package_size'=>'10','loss_pct'=>'10'],
    ['key'=>'labor','description'=>'Montage','cost_type'=>'labor','unit'=>'uur','basis'=>'item','factor'=>'1.5','unit_cost'=>'45'],
]];
$result=OfficeCalcBuildingRecipe::calculate($input,$source);
$assert($result['quantity']==='5.0000' && $result['source_quantity']==='16.0000','Explicit homes and exceptions must not multiply the scope total');
$assert($result['lines'][0]['required_quantity']==='5.5000' && $result['lines'][0]['purchase_quantity']==='10.0000'
    && $result['labor_hours']==='7.5000' && $result['direct_cost']==='1137.50000000','Loss and packaging must apply once to selected totals');
$override=$input;$override['dwelling_application']['objects'][7002]['line_quantities']['labor']='0';
$zero=OfficeCalcBuildingRecipe::calculate($override,$source);
$assert($zero['labor_hours']==='3.0000' && $zero['input']['dwelling_application']['objects'][7002]['line_quantities']['labor']==='0.0000','Explicit zero exception must not inherit');
$override['dwelling_application']['objects'][7002]['line_quantities']['labor']=null;
$assert(OfficeCalcBuildingRecipe::calculate($override,$source)['labor_hours']==='7.5000','Null exception must inherit the type rule');
$precise=$input;$precise['lines'][0]['factor']='0.3333';$precise['lines'][0]['package_size']='1';
$precise['lines'][1]['basis']='line';$precise['lines'][1]['parent_line_key']='frames';$precise['lines'][1]['factor']='1';
$exact=OfficeCalcBuildingRecipe::calculate($precise,$source);
$assert($exact['lines'][0]['base_quantity']==='1.6665' && $exact['lines'][0]['required_quantity']==='1.8331'
    && $exact['lines'][1]['required_quantity']==='1.8331','Shared loss must round once and drive dependent lines exactly');
$allocated='0.0000';foreach($exact['dwelling_breakdown']['required_quantities']['frames'] as $q)$allocated=bcadd($allocated,$q,4);
$assert($allocated==='1.8331','Per-home allocation must sum exactly to canonical required quantity');
$geometry=$input;$geometry['width_m']='1.1234';$geometry['height_m']='1.5678';$geometry['lines'][0]['basis']='area_m2';
$area=OfficeCalcBuildingRecipe::calculate($geometry,$source);
$assert($area['geometry']['area_total_m2']==='8.8063','Native geometry must retain original high precision over physical total');
$many=$geometry;$many['dwelling_application']['quantity_per_dwelling']='1';$many['dwelling_application']['objects']=[];
for($i=1;$i<=279;$i++)$many['dwelling_application']['objects'][$i]=$object($i);
$manyArea=OfficeCalcBuildingRecipe::calculate($many,$source);
$assert($manyArea['lines'][0]['base_quantity']===$manyArea['geometry']['area_total_m2'],
    'Concrete homes must not reintroduce area truncation per dwelling before the scope total');
$allZero=$input;$allZero['dwelling_application']['objects']=[];$allZero['width_m']='1.2';$allZero['height_m']='1.5';
$empty=OfficeCalcBuildingRecipe::calculate($allZero,$source);
$assert($empty['quantity']==='0.0000' && $empty['direct_cost']==='0.00000000' && $empty['geometry']['area_total_m2']==='0.0000','Explicit empty selection is known zero, not missing source');
$bad=$input;$bad['dwelling_application']['housing_type_id']=999;$deny(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source));
$bad=$input;$bad['dwelling_application']['objects'][7001]['line_quantities']['unknown']='2';$deny(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source));
$bad=$input;$bad['recipe_quantity']='16';$deny(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source));
$bad=$input;$bad['lines'][0]['manual_quantity']='3';$deny(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source));
$bad=$geometry;$bad['dwelling_application']['objects'][7001]['quantity']='0.5';$deny(fn()=>OfficeCalcBuildingRecipe::calculate($bad,$source));
$assert(OfficeCalcBuildingRecipe::calculate($result['input'],$source)===$result,'Saved source snapshot must reproduce the exact projection');
$rows=[['building_id'=>4,'housing_type_id'=>401,'mark'=>'A','unit'=>'st','quantity'=>'5','source_ref'=>'element:19','element_id'=>19,'revision'=>2]];
$subset=$input;$subset['recipe_instance_id']='extra';$subset['dwelling_application']['objects']=[7002=>$object(7002,'3')];
$extra=OfficeCalcBuildingRecipe::calculate($subset,$source);
$coverage=OfficeCalcQuantityControl::recipeCoverage($rows,[$result,$extra]);
$assert($coverage['equal'] && $coverage['rows'][0]['measured']==='5.0000','Additional work on an already selected dwelling must not double physical quantities');
$subset['dwelling_application']['objects'][7002]['quantity']='4';
$conflict=OfficeCalcQuantityControl::recipeCoverage($rows,[$result,OfficeCalcBuildingRecipe::calculate($subset,$source)]);
$assert(!$conflict['complete']&&$conflict['rows'][0]['measured']===null,'Conflicting same-home physical quantities must remain unknown');
// An area-based discipline also uses the existing native dwelling allocation, not an item-count conversion.
$paintSource=array_replace($source,['quantity'=>'120','unit'=>'m²']);
$paint=$input;$paint['recipe_instance_id']='paint';$paint['recipe_name']='Schilderwerk per woning';
$paint['dwelling_application']['quantity_per_dwelling']='24';
$paint['dwelling_application']['objects']=[7001=>$object(7001),7002=>$object(7002,'30')];
$paint['lines']=[['key'=>'work','description'=>'Schilderwerk','cost_type'=>'labor','unit'=>'uur','basis'=>'area_m2','factor'=>'0.25','unit_cost'=>'40']];
$painted=OfficeCalcBuildingRecipe::calculate($paint,$paintSource);
$assert($painted['quantity']==='54.0000'&&$painted['labor_hours']==='13.5000'&&$painted['direct_cost']==='540.00000000'
    &&$painted['geometry']===null,'Area source and dwelling override remain square metres; no window count inferred');

echo "OFFICE_CALC_DWELLING_APPLICATION_PASS\n";
