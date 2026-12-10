<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcProjectLaborTotal.php';
use Brebo\Office\Calculation\OfficeCalcProjectLaborTotal;
$check=static function(bool $condition,string $message):void{if(!$condition)throw new RuntimeException($message);};
$r=OfficeCalcProjectLaborTotal::summarize([
 ['cost_type'=>'labor','labor_hours'=>'288.0000'],
 ['cost_type'=>'labor','labor_hours'=>'103.6800'],
 ['cost_type'=>'material','labor_hours'=>null],
 ['cost_type'=>'material','cost_components'=>['labor'=>'50.0000'],'labor_hours'=>'77.7600'],
]);
$check($r['hours']==='469.4400'&&$r['complete']&&$r['labor_lines']===3,'Projecttotaal klopt niet');
$r=OfficeCalcProjectLaborTotal::summarize([['cost_type'=>'labor','labor_hours'=>null]]);
$check(!$r['complete']&&$r['unknown_lines']===1&&$r['hours']==='0.0000','Ontbrekende uren niet gemarkeerd');
$r=OfficeCalcProjectLaborTotal::summarize([
 ['cost_type'=>'labor','labor_hours'=>'24.0000','quantity_decimal'=>'16.0000','effective_quantity'=>'17.0000','rule_type'=>'adjustable','included'=>true],
 ['cost_type'=>'labor','labor_hours'=>'30.0000','rule_type'=>'option','included'=>false],
 ['cost_type'=>'labor','labor_hours'=>null,'rule_type'=>'note','included'=>false],
 ['cost_type'=>'labor','labor_hours'=>null,'quantity_decimal'=>'16','effective_quantity'=>'0.0000','rule_type'=>'adjustable','included'=>true],
]);
$check($r['hours']==='25.5000'&&$r['labor_lines']===2&&$r['complete'],'Optie/notitie of werkelijk aantal onjuist in urenbudget');
$r=OfficeCalcProjectLaborTotal::summarize([
 ['cost_type'=>'labor','labor_hours'=>'0.0000','quantity_decimal'=>'0','effective_quantity'=>'2.0000','rule_type'=>'adjustable','included'=>true],
]);
$check(!$r['complete']&&$r['unknown_lines']===1,'Ontbrekende norm bij nulcontract mag geen verzonnen uren geven');
echo "PROJECT_LABOR_TOTAL_OK\n";
