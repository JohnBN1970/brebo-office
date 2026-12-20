<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Calculation/OfficeCalcLineRules.php';
$legacy=dirname(__DIR__,2).'/web/modules/custom/brebo_calculation/src/';
foreach(['RuleType','CalculationRow','CostBreakdown','CalculationTotals','DistributionBasis','DistributionRule'] as $class)require_once $legacy.'Domain/'.$class.'.php';
foreach(['CalculationTotalizer','DistributionCalculator'] as $class)require_once $legacy.'Service/'.$class.'.php';

use Brebo\Office\Calculation\OfficeCalcLineRules as Rules;
use Drupal\brebo_calculation\Domain\{RuleType,CalculationRow,CostBreakdown,DistributionBasis,DistributionRule};
use Drupal\brebo_calculation\Service\{CalculationTotalizer,DistributionCalculator};

$expect=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$reject=static function(callable $run,string $message):void{try{$run();}catch(DomainException){return;}throw new RuntimeException($message);};
$make=static function(string $type,int $id,array $properties=[]):array{
    $meta=array_replace(['type'=>$type,'actual_quantity'=>'3','vat_percent'=>'9','reviewed'=>true],$properties);
    if($type==='distributed'&&!isset($meta['distribution']))$meta['distribution']=['basis'=>'manual','targets'=>[11,12],'weights'=>[11=>'1',12=>'2']];
    return ['id'=>$id,'code'=>'M:'.$id,'quantity'=>'2.0000','labour_unit_cost'=>'1.2500','material_unit_cost'=>'2.5000',
        'equipment_unit_cost'=>'0.7500','subcontracting_unit_cost'=>'0.5000','other_unit_cost'=>'0.2500',
        'source_details'=>json_encode([Rules::KEY=>$meta],JSON_THROW_ON_ERROR)];
};
$rows=[];$domain=[];
foreach(Rules::TYPES as $i=>$type){
    $row=$make($type,$i+1);$rows[]=$row;
    $old=new CalculationRow($i+1,'leaf',RuleType::from($type),'Voorbeeld',2,'st',new CostBreakdown(1.25,2.5,.75,.5,.25),actualQuantity:3);
    $domain[]=$old;$new=Rules::project($row);
    $expect((float)$new['effective_quantity']===$old->effectiveQuantity(),'Effective quantity differs from existing domain for '.$type);
    $expect((float)($type==='option'?$new['option_total']:$new['direct_total'])===$old->directCost(),'Financial semantics differ from domain for '.$type);
    $expect($new['reviewed']&&$new['vat_percent']==='9.00','VAT/review projection lost');
}
$totals=Rules::summarize($rows);$old=(new CalculationTotalizer())->total($domain);
$expect($totals['direct_total']==='47.25000000'&&(float)$totals['direct_total']===$old->pricedScope(),'Current priced scope differs from existing financial authority');
$expect($totals['options_total']==='10.50000000'&&(float)$totals['including_options']===$old->includingOptions(),'Options must remain separate');
$expect($totals['vat_total']==='4.25250000'&&$totals['reviewed_lines']===6,'VAT or review count incorrect');

// Every distribution basis agrees with the existing allocation authority. The
// option and note have large entered prices but never contribute target weights.
$headings=[['id'=>11],['id'=>12]];
$links=[['calculation_line_id'=>1,'heading_id'=>11],['calculation_line_id'=>2,'heading_id'=>12],
    ['calculation_line_id'=>3,'heading_id'=>11],['calculation_line_id'=>4,'heading_id'=>11],['calculation_line_id'=>6,'heading_id'=>12]];
foreach(Rules::BASES as $basis){
    $work=$rows;$work[4]=$make('distributed',5,['distribution'=>['basis'=>$basis,'targets'=>[11,12],'weights'=>[11=>'1',12=>'2']]]);
    $allocated=Rules::allocations($work,$headings,$links);
    $weights=match($basis){'direct_cost'=>['11'=>10.5,'12'=>26.25],'labour'=>['11'=>2.5,'12'=>6.25],
        'material'=>['11'=>5.0,'12'=>12.5],'quantity'=>['11'=>2.0,'12'=>5.0],default=>[]};
    $expected=(new DistributionCalculator())->allocate($domain[4],new DistributionRule(5,DistributionBasis::from($basis),['11','12'],['11'=>1.0,'12'=>2.0]),$weights);
    foreach($allocated as $part)$expect(abs((float)$part['amount']-$expected[$part['heading_id']])<0.00000001,'Distribution parity '.$basis);
    $expect(bcadd($allocated[0]['amount'],$allocated[1]['amount'],8)==='10.50000000','Distribution source must be allocated once');
    $expect(Rules::summarize($work)['direct_total']===$totals['direct_total'],'Allocations changed total source cost');
}

$exact=$make('normal',7);$exact['quantity']='1.2345';
foreach(Rules::COSTS as $column)$exact[$column]='0.4050';
$exact['source_details']='';
$projection=Rules::project($exact);
$expect($projection['direct_total']==='2.49986250'&&$projection['component_totals']['material']==='0.49997250','Four-decimal exact composition was rounded');
$expect($projection['rule_type']==='normal'&&!$projection['reviewed']&&$projection['vat_percent']==='21.00','Legacy row defaults changed');
$zero=$make('adjustable',8,['actual_quantity'=>'0']);
$expect(Rules::project($zero)['direct_total']==='0.00000000'&&Rules::project($zero)['contract_quantity']==='2.0000','Explicit actual zero must retain contract source');
$reset=$make('adjustable',8,['actual_quantity'=>'']);
$expect(Rules::project($reset)['effective_quantity']==='2.0000','Blank actual amount must restore contract quantity');

foreach([['type'=>'invented'],['actual_quantity'=>'-1'],['actual_quantity'=>'0.00001'],['vat_percent'=>'101'],['reviewed'=>'yes'],
    ['type'=>'distributed','distribution'=>['basis'=>'manual','targets'=>[11,11],'weights'=>[11=>'1']]],
    ['type'=>'distributed','distribution'=>['basis'=>'unknown','targets'=>[11]]]] as $bad)$reject(fn()=>Rules::normalize($bad),'Invalid rule input accepted');
$reject(fn()=>Rules::allocations([$rows[4]],[['id'=>11]],[]),'Foreign target accepted');
$reject(fn()=>Rules::allocations([$rows[4]],[['id'=>11],['id'=>12,'parent_heading_id'=>11]],[]),'Parent heading accepted as target');
$reject(fn()=>Rules::allocations([$rows[4]],[['id'=>11,'depth'=>0],['id'=>12,'depth'=>1]],[]),'Root group accepted as target');
$noBasis=$make('distributed',5,['distribution'=>['basis'=>'direct_cost','targets'=>[11,12]]]);
$reject(fn()=>Rules::allocations([$noBasis],$headings,[]),'Zero distribution basis accepted');
// Visibility is independent of every financial rule and of the reviewed mark.
foreach(Rules::TYPES as $i=>$type){
    $before=Rules::project($rows[$i]);
    $expect($before['print_visibility']==='profile','Legacy visibility default changed');
    foreach(array_keys(Rules::PRINT_VISIBILITY) as $visibility){
        $after=Rules::project($make($type,$i+1,['print_visibility'=>$visibility]));
        $expect($after['print_visibility']===$visibility,'Print visibility not preserved');
        unset($after['print_visibility']);
        $baseline=$before;unset($baseline['print_visibility']);
        $expect($after===$baseline,'Print visibility changed financial rule output');
    }
}
foreach(['offerte','customer',[],1] as $visibility)$reject(fn()=>Rules::normalize(['print_visibility'=>$visibility]),'Unknown or customer visibility accepted');
echo "OFFICE_CALC_LINE_RULES=PASS\n";

// External mapping preflight is part of the existing native line-rule gate.
require __DIR__.'/OfficeCalcExternalImportPreflightTest.php';
require __DIR__.'/OfficeCalcExternalRevisionPlanTest.php';
