<?php
declare(strict_types=1);
require_once __DIR__.'/../src/WorkingBudget/ProjectBudgetExecutionPanel.php';
use Brebo\Office\WorkingBudget\ProjectBudgetExecutionPanel;

function executionPanelAssert(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);}
$row=['source_row_id'=>'1','description'=>'Fictief materiaal <script>','included'=>true,'rule_type'=>'normal',
    'primary_cost_type'=>'material','cost_types'=>['material','labor'],'physical_quantity'=>'1.2345','unit'=>'m²','canonical_unit'=>'m²','net_quantity'=>null,
    'labor'=>['applicable'=>true,'norm'=>'1.0000','hours'=>'1.2345','rate_code'=>'TEST','hourly_rate'=>'50.0000','norm_source'=>'Fictieve norm'],
    'price_source'=>['identity_key'=>'sales:supplier-article:41','article_code'=>'TEST-A','supplier'=>'Fictieve leverancier','price_id'=>'55','price_date'=>'2026-01-02','reference'=>'<script>bron</script>'],
    'recipe'=>null];
$second=array_replace($row,['source_row_id'=>'2','description'=>'Tweede fysieke bron','physical_quantity'=>'2.0000',
    'cost_types'=>['material'],'labor'=>['applicable'=>false]]);
$option=array_replace($second,['source_row_id'=>'3','description'=>'Fictieve optie','included'=>false,'rule_type'=>'option','physical_quantity'=>'1000.0000']);
$unknown=array_replace($second,['source_row_id'=>'4','description'=>'Onbekende maat','physical_quantity'=>null,'unit'=>null]);
$zero=array_replace($second,['source_row_id'=>'5','description'=>'Bewuste nul','physical_quantity'=>'0.0000']);
$snapshot=['schema'=>1,'rows'=>[$row,$second,$option,$unknown,$zero],
    'labor_summary'=>['hours'=>'1.2345','labor_lines'=>1,'unknown_lines'=>0,'complete'=>true]];
$html=ProjectBudgetExecutionPanel::render($snapshot);
executionPanelAssert(str_contains($html,'3,2345 m²'),'Four decimal physical quantities must sum exactly once per unique source.');
executionPanelAssert(!str_contains($html,'1003,2345'),'Options must remain outside material totals.');
executionPanelAssert(str_contains($html,'0 m²')&&str_contains($html,'Niet vastgelegd'),'Explicit zero and missing physical source must differ.');
executionPanelAssert(str_contains($html,'1,2345 begrote arbeidsuren'),'Exact accepted hours must be visible.');
executionPanelAssert(!str_contains($html,'<script>')&&str_contains($html,'&lt;script&gt;'),'All immutable source text must be escaped.');
executionPanelAssert(str_contains($html,'1 materiaalregel(s)'),'Unknown material quantity must not silently join totals.');
$snapshot['labor_summary']=['hours'=>'1.2345','labor_lines'=>2,'unknown_lines'=>1,'complete'=>false];
$partial=ProjectBudgetExecutionPanel::render($snapshot);
executionPanelAssert(str_contains($partial,'volledige urenbudget is daarom nog onbekend')&&!str_contains($partial,'1,2345 begrote arbeidsuren'),'Partial labor evidence cannot become a complete budget.');
$legacy=ProjectBudgetExecutionPanel::render(null);
executionPanelAssert(str_contains($legacy,'geen afzonderlijk vastgelegde uitvoeringsgegevens')&&!str_contains($legacy,'0 begrote arbeidsuren'),'Historical unknown execution must not become zero.');
$recipeLabor=array_replace($row,['primary_cost_type'=>'labor','canonical_unit'=>'uur','recipe'=>['factor'=>'1.5000','basis'=>'item','formula_matches'=>true],
    'labor'=>['applicable'=>true,'norm'=>'1.0000','hours_contract'=>'500.0000','hours'=>'0.0000'],'included'=>false,'rule_type'=>'option']);
$recipeHtml=ProjectBudgetExecutionPanel::render(array_replace($snapshot,['rows'=>[$recipeLabor],'labor_summary'=>['hours'=>'0.0000','labor_lines'=>0,'unknown_lines'=>0,'complete'=>true]]));
executionPanelAssert(str_contains($recipeHtml,'Receptnorm: 1,5 uur/bouwdeel')&&!str_contains($recipeHtml,'Norm: 1 uur/uur'),'Recipe norm must retain its actual measurement basis.');
executionPanelAssert(str_contains($recipeHtml,'500 uur')&&str_contains($recipeHtml,'Buiten het basisurenbudget'),'Option labor hours remain visible without entering the baseline total.');
$mixedMaterial=array_replace($row,['recipe'=>['factor'=>'12.0000','basis'=>'item','formula_matches'=>true],'labor'=>['applicable'=>true,'norm'=>null,'hours'=>null]]);
$mixedHtml=ProjectBudgetExecutionPanel::render(array_replace($snapshot,['rows'=>[$mixedMaterial]]));
executionPanelAssert(!str_contains($mixedHtml,'12 uur/')&&str_contains($mixedHtml,'Uren niet vastgelegd'),'A material recipe factor cannot become a labor norm in a mixed component row.');
$actual=array_replace($second,['rule_type'=>'adjustable','physical_quantity'=>'6.0000','contract_quantity'=>'8.0000','effective_quantity'=>'6.0000','net_quantity'=>'8.0000']);
$actualHtml=ProjectBudgetExecutionPanel::render(array_replace($snapshot,['rows'=>[$actual]]));
executionPanelAssert(str_contains($actualHtml,'6 m²')&&str_contains($actualHtml,'Contracthoeveelheid: 8 m²')&&str_contains($actualHtml,'Netto volgens oorspronkelijke invoer: 8 m²'),'Actual and original net quantities need their own context.');
$fractionalPack=array_replace($second,['physical_quantity'=>null,'physical_quantity_reason'=>'package_quantity_precision','unit'=>'kg','canonical_unit'=>'verpakking','effective_quantity'=>'1.2345']);
$packHtml=ProjectBudgetExecutionPanel::render(array_replace($snapshot,['rows'=>[$fractionalPack]]));
executionPanelAssert(str_contains($packHtml,'er is niet afgerond')&&str_contains($packHtml,'1,2345 verpakking'),'Unrepresentable physical conversion must retain exact canonical packs and an explicit reason.');
$snapshot['rows']=[$row,array_replace($row,['source_row_id'=>'2','price_source'=>array_replace($row['price_source'],['identity_key'=>'sales:supplier-article:99','supplier'=>'Andere leverancier'])])];
$snapshot['labor_summary']=['hours'=>'2.4690','labor_lines'=>2,'unknown_lines'=>0,'complete'=>true];
$separate=ProjectBudgetExecutionPanel::render($snapshot);
$totals=substr($separate,strpos($separate,'Materialen totaal'));
executionPanelAssert(substr_count($totals,'1,2345 m²')===2&&!str_contains($totals,'2,469 m²'),'Equal article labels from different canonical identities cannot merge.');
foreach ([[$row,$row],[array_replace($row,['physical_quantity'=>'1.23456'])]] as $bad) {
    try {ProjectBudgetExecutionPanel::render(array_replace($snapshot,['rows'=>$bad]));throw new RuntimeException('Invalid execution view was accepted.');}
    catch(InvalidArgumentException) {}
}
echo "PROJECT_BUDGET_EXECUTION_PANEL=PASS\n";
