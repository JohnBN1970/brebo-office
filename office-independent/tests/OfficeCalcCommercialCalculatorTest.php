<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCommercialCalculator.php';
use Brebo\Office\Calculation\OfficeCalcCommercialCalculator;
$engine = new OfficeCalcCommercialCalculator();
$expect = static function(bool $value,string $message):void { if (!$value) throw new RuntimeException($message); };
$result = $engine->calculate(['ak'=>800,'risk'=>300,'profit'=>500], [
    ['id'=>'frames','direct_cents'=>10000000],
    ['id'=>'glass','direct_cents'=>2000000,'overrides'=>['risk'=>600]],
], -5000);
$expect($result['recipes']['frames']['ak_cents']===800000, 'AK uses direct cost');
$expect($result['recipes']['frames']['risk_cents']===324000, 'Risk uses direct + AK');
$expect($result['recipes']['frames']['profit_cents']===556200, 'Profit uses direct + AK + risk');
$expect($result['recipes']['glass']['risk_cents']===129600, 'Recipe risk override');
$expect($result['totals']['sale_cents']===array_sum(array_column($result['recipes'],'sale_cents'))-5000, 'Adjustment counted exactly once');
$half = $engine->calculate(['ak'=>5000,'risk'=>5000,'profit'=>5000],[['id'=>'cent','direct_cents'=>1]]);
$expect($half['recipes']['cent']===['direct_cents'=>1,'ak_cents'=>1,'risk_cents'=>1,'profit_cents'=>2,'sale_cents'=>5,'rates_basis_points'=>['ak'=>5000,'risk'=>5000,'profit'=>5000],'overrides'=>[]], 'Half cents round upwards at each explicit layer');
foreach ([
    fn()=>$engine->calculate(['ak'=>-1,'risk'=>0,'profit'=>0],[]),
    fn()=>$engine->calculate(['ak'=>0,'risk'=>0,'profit'=>0],[['id'=>'x','direct_cents'=>1],['id'=>'x','direct_cents'=>2]]),
    fn()=>$engine->calculate(['ak'=>10000,'risk'=>10000,'profit'=>10000],[['id'=>'x','direct_cents'=>PHP_INT_MAX]]),
    fn()=>$engine->calculate(['ak'=>0,'risk'=>0,'profit'=>0],[['id'=>'x','direct_cents'=>0,'overrides'=>['risk'=>'3']]]),
] as $invalid) {
    try { $invalid(); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Invalid or overflowing commercial input accepted');
}
// Independent synthetic example: component markup, checkpoint, cumulative
// markup, fixed addition and discount. No subtotal or note adds a second time.
$components=['labor'=>40000,'material'=>50000,'equipment'=>5000,'subcontract'=>4000,'other'=>1000];
$rules=[
    ['id'=>'labor-ak','type'=>'percentage','label'=>'Arbeidsopslag','basis'=>'components','components'=>['labor'],'basis_points'=>1000],
    ['id'=>'purchase','type'=>'percentage','label'=>'Inkoopopslag','basis'=>'components','components'=>['material','subcontract'],'basis_points'=>500],
    ['id'=>'subtotal-a','type'=>'subtotal','label'=>'Subtotaal'],
    ['id'=>'fixed','type'=>'fixed','label'=>'Vast bedrag','amount_cents'=>5000],
    ['id'=>'checkpoint-risk','type'=>'percentage','label'=>'Risico','basis'=>'subtotal','subtotal_id'=>'subtotal-a','basis_points'=>200],
    ['id'=>'profit','type'=>'percentage','label'=>'Winst','basis'=>'running','basis_points'=>500],
    ['id'=>'discount','type'=>'fixed','label'=>'Korting','amount_cents'=>-1500],
    ['id'=>'note','type'=>'note','label'=>'Toelichting'],
];
$tail=$engine->calculateOrderedTail($components,$rules);
$expect($tail['direct_cents']===100000,'Direct costs must remain unchanged');
$expect(array_column($tail['rows'],'basis_cents')===[40000,54000,null,null,106700,113834,null,null],'Explicit bases and original checkpoint');
$expect(array_column($tail['rows'],'delta_cents')===[4000,2700,0,5000,2134,5692,-1500,0],'Exact rounded signed increments, no subtotal double-count');
$expect($tail['sale_cents']===118026,'Ordered tail final sale');
$expect($engine->calculateOrderedTail($components,[])['sale_cents']===100000,'No implicit legacy markups');
$small=['labor'=>1,'material'=>0,'equipment'=>0,'subcontract'=>0,'other'=>0];
$half=$engine->calculateOrderedTail($small,[['id'=>'half','type'=>'percentage','label'=>'Korting','basis'=>'direct','basis_points'=>-5000]]);
$expect($half['sale_cents']===0,'Signed half-cent rounds away from zero');
foreach([
    [['id'=>'x','type'=>'percentage','label'=>'X','basis'=>'components','components'=>['labor','labor'],'basis_points'=>100]],
    [['id'=>'x','type'=>'percentage','label'=>'X','basis'=>'subtotal','subtotal_id'=>'future','basis_points'=>100]],
    [['id'=>'x','type'=>'percentage','label'=>'X','basis'=>true,'basis_points'=>100]],
    [['id'=>'x','type'=>'note','label'=>'X','amount_cents'=>100]],
    [['id'=>'x','type'=>'subtotal','label'=>'X'],['id'=>'x','type'=>'note','label'=>'Y']],
    [['id'=>'x','type'=>'fixed','label'=>'X','amount_cents'=>-100001]],
    [['id'=>'x','type'=>'fixed','label'=>'X','amount_cents'=>PHP_INT_MAX]],
    [['id'=>'x','type'=>'percentage','label'=>'X','basis'=>'direct','basis_points'=>10001]],
] as $invalidRules){
    try {$engine->calculateOrderedTail($components,$invalidRules);}
    catch(InvalidArgumentException){continue;}
    throw new RuntimeException('Invalid ordered tail accepted');
}
echo "OFFICE_CALC_COMMERCIAL_CALCULATOR=PASS\n";
