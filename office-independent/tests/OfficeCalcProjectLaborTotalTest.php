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
$headings=[
    ['id'=>10,'ancestor_ids'=>[]],
    ['id'=>20,'ancestor_ids'=>[10]],
    ['id'=>30,'ancestor_ids'=>[10,20]],
    ['id'=>40,'ancestor_ids'=>[]],
];
$rollup=OfficeCalcProjectLaborTotal::byHeading([
    ['heading_id'=>30,'cost_type'=>'labor','labor_hours'=>'2.0000','quantity_decimal'=>'2','effective_quantity'=>'3'],
    ['heading_id'=>20,'cost_type'=>'labor','labor_hours'=>'4'],
    ['heading_id'=>20,'cost_type'=>'labor','labor_hours'=>null],
    ['heading_id'=>30,'cost_type'=>'labor','labor_hours'=>'99','rule_type'=>'option'],
    ['heading_id'=>40,'cost_type'=>'material','cost_components'=>['labor'=>'2'],'labor_hours'=>'1.5'],
    ['heading_id'=>999,'cost_type'=>'labor','labor_hours'=>'2'],
],$headings);
$check($rollup[30]['hours']==='3.0000'&&$rollup[30]['complete'],'Leaf hours or optional line incorrect');
$check($rollup[10]['hours']==='7.0000'&&$rollup[20]['hours']==='7.0000'&&!$rollup[10]['complete']&&$rollup[10]['unknown_lines']===1,'Ancestor hours or missing evidence incorrect');
$check($rollup[40]['hours']==='1.5000'&&$rollup[0]['hours']==='2.0000','Separate chapter or unassigned hours incorrect');
echo "PROJECT_LABOR_TOTAL_OK\n";
