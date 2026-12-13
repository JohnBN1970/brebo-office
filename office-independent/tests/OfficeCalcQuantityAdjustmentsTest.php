<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcQuantityAdjustments.php';
use Brebo\Office\Calculation\OfficeCalcQuantityAdjustments as Adjustments;
$material=Adjustments::material('100','8','25');
if ($material['gross_quantity']!=='108.0000'||$material['extra_quantity']!=='8.0000'||$material['material_cost']!=='2700.0000') {
    throw new RuntimeException('Materiaalverlies berekening onjuist');
}
$labor=Adjustments::labor('40','12','45');
if ($labor['total_hours']!=='52.0000'||$labor['labor_cost']!=='2340.0000') {
    throw new RuntimeException('Extra arbeidsuren berekening onjuist');
}
foreach ([['100','101','25'],['-1','5','25'],['100','5','-1'], ['1x2','5','25'], ['100','1x2','25']] as $invalid) {
    try { Adjustments::material(...$invalid); }
    catch (DomainException) { continue; }
    throw new RuntimeException('Ongeldige invoer werd geaccepteerd');
}
$snapshot=Adjustments::snapshot('108.0000','100','8',null,'material');
if($snapshot['net_quantity']!=='100'||$snapshot['material_loss_percent']!=='8')throw new RuntimeException('Materiaalcorrectie snapshot onjuist');
$hours=Adjustments::snapshot('52.0000','40',null,'12','labor');
if($hours['extra_labor_hours']!=='12')throw new RuntimeException('Arbeidscorrectie snapshot onjuist');
$legacy=Adjustments::snapshot('15.0000',null,null,null,'material');
if($legacy['net_quantity']!=='15.0000')throw new RuntimeException('Legacy hoeveelheden onjuist');
$rejected=false;
try {Adjustments::snapshot('109.0000','100','8',null,'material');}
catch (DomainException) {$rejected=true;}
if(!$rejected)throw new RuntimeException('Mismatch accepted');
echo "CALC_QUANTITY_ADJUSTMENTS=PASS\n";


require_once dirname(__DIR__).'/src/Calculation/OfficeCalcComponentAdjustments.php';
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExecutionSnapshot.php';
use Brebo\Office\Calculation\{OfficeCalcComponentAdjustments as Components,OfficeCalcExecutionSnapshot,OfficeCalcLineRules};
$check=static function(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);};
$reject=static function(callable $fn):void{try{$fn();}catch(DomainException){return;}throw new RuntimeException('Invalid component correction accepted');};
$base=['labor'=>'125','material'=>'450','equipment'=>'25','subcontract'=>'5','other'=>'10'];
$norm=['driver'=>'norm','input'=>'2.5','hourly_rate'=>'50','rate_code'=>'MONTAGE'];
$adjusted=Components::apply('10',$base,$norm,'10','5');
$check($adjusted['components']===['labor'=>'150.0000','material'=>'495.0000','equipment'=>'25.0000','subcontract'=>'5.0000','other'=>'10.0000']
    &&$adjusted['labor']['hours']==='30.0000'&&$adjusted['metadata']['base_labor']['hours']==='25.0000'
    &&$adjusted['metadata']['material_gross_quantity']==='11.0000','Separate components and exact base quantities');
$row=['id'=>501,'code'=>'L:combined','description'=>'Fictieve activiteit','quantity'=>'10.0000','unit'=>'m','price_source_type'=>'manual',
    'calc_net_quantity'=>'10.0000','calc_labor_norm'=>'3.0000','calc_labor_hours'=>'30.0000','calc_labor_driver'=>'hours','calc_labor_hourly_rate'=>'50.0000',
    'source_details'=>json_encode([Components::KEY=>$adjusted['metadata']])];
foreach(Components::COLUMNS as $kind=>$column)$row[$column]=$adjusted['components'][$kind];
$check(Components::read($row)===$adjusted['metadata']&&OfficeCalcLineRules::project($row)['direct_total']==='6850.00000000','Canonical cost reconciliation');
$again=Components::apply('10',$base,$norm,'10','5');
$check($again===$adjusted,'Repeated save does not compound loss or hours');
$hash=str_repeat('a',64);
$snapshot=OfficeCalcExecutionSnapshot::build([$row],$hash);
$check($snapshot['rows'][0]['physical_quantity']==='11.0000'&&$snapshot['rows'][0]['effective_quantity']==='10.0000'
    &&$snapshot['rows'][0]['labor']['hours']==='30.0000','Physical material gross, financial net and hours separated');
$financial=[];
foreach($adjusted['components'] as $type=>$price)$financial[]=['line_id'=>'501-'.$type,'cost_type'=>$type,'unit_cost_decimal'=>$price,'quantity_decimal'=>'10.0000','description'=>'Fictieve activiteit'];
$check(OfficeCalcExecutionSnapshot::validate($snapshot,$financial,$hash)===$snapshot,'Accepted execution evidence reconciles exact component prices');
$bad=$snapshot;$bad['rows'][0]['physical_quantity']='10.0000';
$reject(fn()=>OfficeCalcExecutionSnapshot::validate($bad,$financial,$hash));
$bad=$financial;$bad[1]['unit_cost_decimal']='450.0000';
$reject(fn()=>OfficeCalcExecutionSnapshot::validate($snapshot,$bad,$hash));
$reject(fn()=>Components::read(array_replace($row,['material_unit_cost'=>'450.0000'])));
$reject(fn()=>Components::apply('10',$base,null,'10','5'));
$reject(fn()=>Components::apply('3',$base,$norm,'0','1'));
$reject(fn()=>Components::apply('1.2345',$base,null,'0.01','0'));
$reject(fn()=>Components::apply('10',$base,$norm,'101','0'));

$zeroBase=$base;$zeroBase['labor']='0';
$zero=Components::apply('10',$zeroBase,['driver'=>'norm','input'=>'2.5','hourly_rate'=>'0'],'10','5');
$zeroRow=array_replace($row,['code'=>'M:free-labor','calc_labor_hourly_rate'=>'0.0000','source_details'=>json_encode([Components::KEY=>$zero['metadata']])]);
foreach(Components::COLUMNS as $kind=>$column)$zeroRow[$column]=$zero['components'][$kind];
$zeroSnapshot=OfficeCalcExecutionSnapshot::build([$zeroRow],$hash);
$check($zeroSnapshot['rows'][0]['labor']['applicable']&&$zeroSnapshot['rows'][0]['labor']['hours']==='30.0000'
    &&in_array('labor',$zeroSnapshot['rows'][0]['cost_types'],true)&&!isset($zeroSnapshot['financial_line_sources']['501-labor']),
    'Zero priced but explicit labor retains hours without fake cost line');
$check(\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([[
    'cost_type'=>'material','cost_components'=>$zero['components'],'labor_hours'=>'30.0000','component_adjustment'=>$zero['metadata'],
]])['hours']==='30.0000','Zero-priced corrected labor contributes to worksheet totals');

// Review regression: adding free labor to an existing non-labor primary
// code without any loss/extra-hour correction must not drop its stored hours.
foreach(['material'=>'M','equipment'=>'E','other'=>'O'] as $primary=>$prefix){
    $plain=array_replace($row,['code'=>$prefix.':plain-free-labor','calc_labor_norm'=>'2.5000',
        'calc_labor_hours'=>'25.0000','calc_labor_driver'=>'norm','calc_labor_hourly_rate'=>'0.0000','source_details'=>null]);
    foreach(Components::COLUMNS as $kind=>$column)$plain[$column]=$zeroBase[$kind];
    $readLine=['cost_type'=>$primary,'cost_components'=>$zeroBase,'labor_hours'=>'25.0000',
        'labor_norm'=>'2.5000','labor_hourly_rate'=>'0.0000','labor_driver'=>'norm',
        'quantity_decimal'=>'10.0000','effective_quantity'=>'10.0000'];
    $expected=['hours'=>'25.0000','labor_lines'=>1,'unknown_lines'=>0,'complete'=>true];
    $check(\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([$readLine])===$expected,'Uncorrected zero-tariff labor counted on '.$primary);
    $actual=OfficeCalcExecutionSnapshot::build([$plain],$hash);
    $check($actual['labor_summary']===$expected&&$actual['rows'][0]['labor']['applicable']
        &&$actual['rows'][0]['labor']['hours']==='25.0000'
        &&in_array('labor',$actual['rows'][0]['cost_types'],true)&&!isset($actual['financial_line_sources']['501-labor']),
        'Zero-tariff labor retained in accepted execution without a financial labor line');
    $plainFinancial=[];
    foreach($zeroBase as $type=>$price)if(bccomp($price,'0',4)>0)$plainFinancial[]=[
        'line_id'=>'501-'.$type,'cost_type'=>$type,'unit_cost_decimal'=>bcadd($price,'0',4),
        'quantity_decimal'=>'10.0000','description'=>'Fictieve activiteit'];
    $check(OfficeCalcExecutionSnapshot::validate($actual,$plainFinancial,$hash)===$actual,'New immutable labor evidence validates');
    // Simulate the original schema-1 snapshot created before this correction.
    // The historical hash and frozen applicability are never overwritten.
    $historical=$actual;
    $historical['rows'][0]['labor']['applicable']=false;
    $historical['rows'][0]['labor']['hours']=null;
    $historical['rows'][0]['cost_types']=array_values(array_diff($historical['rows'][0]['cost_types'],['labor']));
    $historical['labor_summary']=['hours'=>'0.0000','labor_lines'=>0,'unknown_lines'=>0,'complete'=>true];
    $check(OfficeCalcExecutionSnapshot::validate($historical,$plainFinancial,$hash)===$historical,'Historical accepted snapshot remains readable');
}
$empty=['cost_type'=>'material','cost_components'=>['labor'=>'0'],'labor_hours'=>null,'labor_norm'=>null,'labor_hourly_rate'=>null,'labor_driver'=>null];
$check(\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([$empty])['labor_lines']===0,'No invented labor on material-only line');
$incomplete=array_replace($empty,['labor_norm'=>'2.5000','labor_hourly_rate'=>'0.0000']);
$summary=\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([$incomplete]);
$check(!$summary['complete']&&$summary['unknown_lines']===1,'Incomplete stored labor remains unknown');
$explicitZero=array_replace($empty,['labor_hours'=>'0.0000','labor_hourly_rate'=>'0.0000']);
$summary=\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([$explicitZero]);
$check($summary['complete']&&$summary['labor_lines']===1&&$summary['hours']==='0.0000','Explicit zero hours remain valid labor evidence');
$excluded=array_replace($explicitZero,['labor_hours'=>'25.0000','rule_type'=>'option','included'=>false]);
$check(\Brebo\Office\Calculation\OfficeCalcProjectLaborTotal::summarize([$excluded])['labor_lines']===0,'Options are not added to project labor budget');

echo "CALC_COMPONENT_ADJUSTMENTS=PASS\n";
