<?php
declare(strict_types=1);
$source=file_get_contents(dirname(__DIR__).'/public/office-calc-crm-workbench.php');
$styles=file_get_contents(dirname(__DIR__).'/resources/office-calculation.css');
$scripts=file_get_contents(dirname(__DIR__).'/public/office-calc-workbench.js');
if(!is_string($source))throw new RuntimeException('Workbench source missing');
foreach([
 'Gezamenlijke calculaties',
 'office_calc_crm_drafts',
 'office-calc-crm-material-panel.php',
 'office-calc-crm-collaboration-panels.php',
 'element-tree',
 'Data · Calculatieregels',
 'Kosten/eh',
 'Subtotaal',
 'expected_revision',
 'office_project_csrf',
 'OfficeCalcCrmDraftLineRepository',
 'name="labor_norm"',
 'name="labor_hours"',
 'name="labor_hourly_rate"',
 'name="labor_driver"',
 'OFFICE_CALC_LABOR_SCHEMA_VERIFIED',
 'Vraaggestuurd calculeren',
 'guidedOptions',
 'guidedPreset',
 'calc-line-editor',
 'Kraan nodig?',
 'Steiger nodig?',
 'Bouwtoilet nodig?',
 'Extra arbeidsuren nodig?',
 'Extra transport nodig?',
 'Materiaalverlies voorzien?',
 'Bescherming werkgebied nodig?',
 'Geen automatische boeking',
 'material_loss_percent',
 'extra_labor_hours',
 'OfficeCalcQuantityAdjustments',
 'INVALID_MATERIAL_LOSS',
 'INVALID_EXTRA_HOURS',
 'ADJUSTMENT_CONFLICT',
 'ADJUSTMENT_SCHEMA_UNVERIFIED',
 'OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED'
] as $contract){
 if(!str_contains($source,$contract))throw new RuntimeException('Calc grid regression: '.$contract);
}
if(!str_contains($styles,'grid-template-columns:minmax(0,1fr) 300px') && !str_contains($styles,'.gridlayout{display:block}'))throw new RuntimeException('Grid layout missing');
if(substr_count($source,"echo '<!doctype")!==2)throw new RuntimeException('List and draft views must both exist');
if(!str_contains($source,'colspan="21"')||!str_contains($source,'<th>Btw</th><th>Controle</th>'))throw new RuntimeException('Empty grid column count mismatch');
foreach(['calc-inline-new','calc-inline-row','Verliesfactor %','name="material_loss_percent"'] as $inline)if(!str_contains($source,$inline))throw new RuntimeException('Inline entry missing: '.$inline);
foreach(['calc-inline-material-picker','class="calc-element-select"','href="#calc-inline-new"','aria-current'] as $uiContract){
 if(!str_contains($source.$scripts,$uiContract))throw new RuntimeException('Calculator UI regression: '.$uiContract);
}
if(str_contains($source,'<nav class="calc-topbar"'))throw new RuntimeException('Duplicate calculator toolbar must not return');
if(str_contains($source,'<button type="button" class="calc-element-select"'))throw new RuntimeException('Classification must use text links');
if(substr_count($source,"require __DIR__.'/office-calc-crm-material-panel.php'")!==2)throw new RuntimeException('Material picker must be available in new and edit rows');
foreach(['$materialLineId=(string)$line[\'line_id\']','Materiaal vervangen','Materiaal kiezen','NOT_MATERIAL_LINE','material_line_id'] as $contract)if(!str_contains($source,$contract))throw new RuntimeException('Line-level material picker missing: '.$contract);
if(str_contains($source,'<tr class="calc-material-row"><td colspan="19">'))throw new RuntimeException('Standalone material row must not return');
foreach(['calc-rule-dialog','data-calc-rule-dialog','data-calc-rule-close','calc-heading-toggle','calc-collapsible-line','office-calc-crm-line-properties.php','assign_heading'] as $contract){
 if(!str_contains($source,$contract))throw new RuntimeException('Rule settings and hierarchy regression: '.$contract);
}
foreach(['calc-lines-expand','calc-lines-collapse','calc-line-toggle','calc-line-detail','calc-line-costs'] as $obsolete)if(str_contains($source,$obsolete))throw new RuntimeException('Obsolete line expansion: '.$obsolete);
if(!str_contains($scripts,'dialog.showModal()'))throw new RuntimeException('Rule dialog binding missing');
foreach(['class="calc-standalone"','class="calc-return"','Terug naar CompanyControl','<!--calc-standalone-controls-->','d.opportunity_id FROM office_calc_crm_drafts'] as $contract)if(!str_contains($source,$contract))throw new RuntimeException('Standalone Calc regression: '.$contract);
foreach(['data','hours','tail','structure','recipes','sources','quantities','history'] as $sheet){
 if(!str_contains($source,'data-calc-tab="'.$sheet.'"')||!str_contains($source,'id="panel-'.$sheet.'"'))throw new RuntimeException('Calc sheet missing: '.$sheet);
}
$repositorySource=file_get_contents(dirname(__DIR__).'/src/Calculation/OfficeCalcCrmDraftLineRepository.php');
if(!is_string($repositorySource)||!str_contains($repositorySource,"'cost_components'=>["))throw new RuntimeException('Canonical cost component read model missing');
foreach(["'labor'=>(string)","'material'=>(string)","'equipment'=>(string)","'subcontract'=>(string)","'other'=>(string)"] as $component)if(!str_contains($repositorySource,$component))throw new RuntimeException('Missing cost component: '.$component);
if(!str_contains($source,"line['cost_components']"))throw new RuntimeException('Cost details not linked to canonical values');
if(!str_contains($repositorySource,'if(is_array($existingRow))')||!str_contains($repositorySource,'$costs[$column]=(string)$existingRow[$column]'))throw new RuntimeException('Editing a cost component must preserve other stored components');
if(!str_contains($source,'name="component_')||!str_contains($source,"['labor','material','equipment','subcontract','other']"))throw new RuntimeException('Combined cost input generation missing');
foreach(['if($costComponents!==null)','array_keys($costComponents)!==array_keys(self::COST_COLUMNS)','$costs[$column]=$costComponents[$kind]'] as $contract){
 if(!str_contains($repositorySource,$contract))throw new RuntimeException('Atomic mixed-cost save missing: '.$contract);
}
if(!str_contains($source,'$components[$kind]=$amount'))throw new RuntimeException('Mixed cost POST validation missing');
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcGridRecipeRows.php';
$lineEntry=static fn(string $id,string $total,array $path):array=>['line'=>['line_id'=>$id,'direct_total'=>$total],'path'=>$path];
$heading=['heading'=>['id'=>1]];
$entries=[$heading,$lineEntry('a','120.12345678',[1]),$lineEntry('b','30.10000000',[1]),$lineEntry('loose','7.00000000',[1]),$lineEntry('c','40.00000000',[1]),$lineEntry('d','5.00000000',[2]),$lineEntry('e','0.00000000',[2])];
$groups=[['instance_id'=>'r1','name'=>'Kozijn','canonical_lines'=>[['line_id'=>'a'],['line_id'=>'b'],['line_id'=>'c'],['line_id'=>'d']]],['instance_id'=>'r2','name'=>'Optie','canonical_lines'=>[['line_id'=>'e']]]];
$rendered=\Brebo\Office\Calculation\OfficeCalcGridRecipeRows::group($entries,$groups);
$actualLines=array_values(array_map(static fn(array $entry):string=>$entry['line']['line_id'],array_filter($rendered,static fn(array $entry):bool=>isset($entry['line']))));
if($actualLines!==['a','b','loose','c','d','e'])throw new RuntimeException('Recipe grouping changed canonical row sequence');
$headers=array_values(array_map(static fn(array $entry):array=>$entry['recipe'],array_filter($rendered,static fn(array $entry):bool=>isset($entry['recipe']))));
if(count($headers)!==4||array_column($headers,'direct_total')!==['150.22345678','40.00000000','5.00000000','0.00000000']||array_column($headers,'partial')!==[true,true,true,false]||count(array_unique(array_column($headers,'token')))!==4)throw new RuntimeException('Recipe subtotals or split tokens incorrect');
if(\Brebo\Office\Calculation\OfficeCalcGridRecipeRows::group($entries,[])!==$entries)throw new RuntimeException('Ungrouped rows changed');
foreach(['data-calc-recipe-toggle','data-calc-recipe-member','Recept wijzigen','OfficeCalcGridRecipeRows::group'] as $contract)if(!str_contains($source,$contract))throw new RuntimeException('Inline recipe grid missing: '.$contract);
echo "NATIVE_CALC_GRID_CONTRACT=PASS\\n";
