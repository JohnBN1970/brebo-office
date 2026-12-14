<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcCommercialCalculator.php';
use Brebo\Office\Calculation\OfficeCalcCommercialCalculator;

$calc=new OfficeCalcCommercialCalculator();
$check=static function(bool $truth,string $message):void{
    if(!$truth)throw new RuntimeException('CALC_MARGIN_TEST: '.$message);
};
$reject=static function(callable $run,string $message)use($check):void{
    try{$run();}catch(InvalidArgumentException){return;}
    $check(false,$message);
};
$defaults=['ak'=>800,'risk'=>300,'profit'=>500];
$parts=[['id'=>'recipe:kozijnen','direct_cents'=>100000,'overrides'=>[]],
    ['id'=>'line:30','direct_cents'=>50000,'overrides'=>['margin'=>1000]]];
$margin=$calc->calculate($defaults,$parts,-500,'single_margin',2000);
$check($margin['recipes']['recipe:kozijnen']['sale_cents']===120000,
    '20 pct central margin applied to recipe direct cost');
$check($margin['recipes']['line:30']['sale_cents']===55000,
    'Independent 10 pct override applied to loose line');
$check($margin['totals']['direct_cents']===150000
    && $margin['totals']['margin_cents']===25000
    && $margin['totals']['ak_cents']===0
    && $margin['totals']['risk_cents']===0
    && $margin['totals']['profit_cents']===0
    && $margin['totals']['sale_cents']===174500,
    'Single-margin mode does not silently stack tail percentages');
$parts[1]['overrides']=['margin'=>0];
$zero=$calc->calculate($defaults,$parts,0,'single_margin',2000);
$check($zero['recipes']['line:30']['sale_cents']===50000
    && $zero['recipes']['line:30']['rates_basis_points']['margin']===0,
    'Explicit zero is not replaced by inherited rate');
$tail=$calc->calculate($defaults,$parts,0);
$check($tail['totals']['ak_cents']>0 && $tail['totals']['risk_cents']>0
    && $tail['totals']['profit_cents']>0 && !isset($tail['totals']['margin_cents']),
    'Legacy tail model remains byte-compatible in its component structure');
$reject(fn()=>$calc->calculate($defaults,$parts,0,'single_margin',10001),'rate above 100 refused');
$reject(fn()=>$calc->calculate($defaults,$parts,0,'both',0),'simultaneous methods refused');
$reject(fn()=>$calc->calculate($defaults,[['id'=>'a','direct_cents'=>100,'overrides'=>['margin'=>10001]]],0,'single_margin',0),'bad part rate refused');
$round=$calc->calculate(['ak'=>0,'risk'=>0,'profit'=>0],
    [['id'=>'a','direct_cents'=>5,'overrides'=>[]]],0,'single_margin',1000);
$check($round['recipes']['a']['margin_cents']===1 && $round['totals']['sale_cents']===6,
    'Commercial markup rounds half up to whole cents');
echo "CALC_MARGIN_OR_TAIL_EXCLUSIVE_KERNEL=PASS\n";
