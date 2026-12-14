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
echo "OFFICE_CALC_COMMERCIAL_CALCULATOR=PASS\n";
