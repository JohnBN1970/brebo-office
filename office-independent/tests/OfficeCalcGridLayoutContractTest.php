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
foreach(['data','hours','tail','structure','recipes','sources','quantities','history','print','management'] as $sheet){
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
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcWorksheetUnitConversion.php';
$conversion=\Brebo\Office\Calculation\OfficeCalcWorksheetUnitConversion::convert('kg','ton','1500.0000',['labor'=>'0.0010','material'=>'0.0005']);
if($conversion!==['quantity'=>'1.5000','components'=>['labor'=>'1.0000','material'=>'0.5000']])throw new RuntimeException('Component-level exact conversion failed');
foreach([['st','m²','10','240'],['m¹','mm','1.0000','0.0001'],['mm','m¹','0.0001','1.0000']] as [$from,$to,$quantity,$price]){
 try {\Brebo\Office\Calculation\OfficeCalcWorksheetUnitConversion::convert($from,$to,$quantity,['material'=>$price]);}
 catch (DomainException) {continue;}
 throw new RuntimeException('Unsupported or lossy conversion did not block');
}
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
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcPrintProjection.php';
$printLines=[
 ['line_id'=>'a','heading_id'=>2,'direct_total'=>'120.12345678','option_total'=>'0.00000000'],
 ['line_id'=>'b','heading_id'=>2,'direct_total'=>'30.10000000','option_total'=>'0.00000000'],
 ['line_id'=>'c','heading_id'=>2,'direct_total'=>'0.00000000','option_total'=>'15.00000000'],
 ['line_id'=>'d','heading_id'=>null,'direct_total'=>'40.00000000','option_total'=>'0.00000000','rule_type'=>'distributed'],
 ['line_id'=>'note','heading_id'=>2,'direct_total'=>'0.00000000','option_total'=>'0.00000000','rule_type'=>'note'],
];
$printHeadings=[['id'=>1,'heading_code'=>'31','title'=>'Buitenwand'],['id'=>2,'heading_code'=>'A','title'=>'Kozijnen','ancestor_ids'=>[1]]];
$printModel=\Brebo\Office\Calculation\OfficeCalcPrintProjection::project($printLines,$printHeadings,$groups,'190.22345678');
if($printModel['direct_total']!=='190.22345678'||$printModel['options_total']!=='15.00000000'||count($printModel['sections'])!==2||$printModel['sections'][0]['label']!=='31 Buitenwand / A Kozijnen'||$printModel['sections'][0]['direct']!=='150.22345678'||$printModel['sections'][1]['direct']!=='40.00000000')throw new RuntimeException('Print canonical reconciliation failed');
foreach([[$printLines,'190.22345679'],[array_merge($printLines,[$printLines[0]]),'310.34691356']] as [$invalid,$total]){
    $blocked=false;
    try{\Brebo\Office\Calculation\OfficeCalcPrintProjection::project($invalid,$printHeadings,$groups,$total);}catch(DomainException){$blocked=true;}
    if(!$blocked)throw new RuntimeException('Print accepted conflicting canonical totals or duplicate rows');
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcPrintProfileRepository.php';
$mask=\Brebo\Office\Calculation\OfficeCalcPrintProfileRepository::columnMask(['material','hours','material']);
$decoded=\Brebo\Office\Calculation\OfficeCalcPrintProfileRepository::decode(['profile_key'=>str_repeat('a',32),'revision'=>2,'label'=>'Fictief','columns_mask'=>$mask,'show_details'=>1,'show_notes'=>0,'created_by'=>7,'reason'=>'Test','created_at'=>'2026-12-11 00:00:00']);
if($mask!==10||$decoded['columns']['material']!==true||$decoded['columns']['labor']!==false||$decoded['id']!=='company-'.str_repeat('a',32).'-v2')throw new RuntimeException('Company print profile defaults differ');
$rejected=false;try{\Brebo\Office\Calculation\OfficeCalcPrintProfileRepository::columnMask(['direct']);}catch(DomainException){$rejected=true;}
if(!$rejected)throw new RuntimeException('Mandatory financial total may not be hidden through persisted column settings');
$detail=\Brebo\Office\Calculation\OfficeCalcPrintProjection::PROFILES['detail-v1'];
foreach([
    [['rule_type'=>'normal'],$detail,true],
    [['rule_type'=>'normal','print_visibility'=>'hide'],$detail,false],
    [['rule_type'=>'note'],$detail,false],
    [['rule_type'=>'note','print_visibility'=>'show'],$detail,true],
    [['rule_type'=>'note'],array_replace($detail,['notes'=>true]),true],
    [['rule_type'=>'note','print_visibility'=>'hide'],array_replace($detail,['notes'=>true]),false],
] as [$row,$preset,$wanted])if(\Brebo\Office\Calculation\OfficeCalcPrintProjection::defaultLineVisible($row,$preset)!==$wanted)
    throw new RuntimeException('Persisted visibility does not override the internal profile default');
$hiddenLines=$printLines;$hiddenLines[0]['print_visibility']='hide';$hiddenLines[4]['print_visibility']='show';
$hiddenModel=\Brebo\Office\Calculation\OfficeCalcPrintProjection::project($hiddenLines,$printHeadings,$groups,'190.22345678');
if($hiddenModel['direct_total']!==$printModel['direct_total']||$hiddenModel['options_total']!==$printModel['options_total']||
    array_column($hiddenModel['sections'],'direct')!==array_column($printModel['sections'],'direct'))
    throw new RuntimeException('Visibility changed printed subtotals or direct and option totals');
echo "NATIVE_CALC_GRID_CONTRACT=PASS\\n";


require_once dirname(__DIR__).'/src/Calculation/OfficeCalcMeasuredConversion.php';
use Brebo\Office\Calculation\{OfficeCalcUnitCatalog as UnitCatalog,OfficeCalcMeasuredConversion as MeasuredConversion};
if(UnitCatalog::physical('m1')!==UnitCatalog::physical('m¹')||UnitCatalog::physical('pakket')!==null||UnitCatalog::physical('montagepakket')!==null)
    throw new RuntimeException('Fixed physical factors and custom units must stay distinct');
$geometry=['source_reference'=>'office-doc:1:'.str_repeat('a',64).':takeoff:'.str_repeat('b',32).':row:0',
    'width_m'=>'1.2','height_m'=>'1.5','area_m2'=>'18.00000000','perimeter_m'=>'54.00000000'];
$element=['id'=>5,'building_id'=>8,'revision'=>2,'housing_type_id'=>null,'unit'=>'st','quantity'=>'10.0000','source_reference'=>$geometry['source_reference']];
$line=['line_id'=>'reviewed','unit'=>'st','price_source_type'=>'manual','rule_type'=>'normal','building_element_id'=>5,'source_building_id'=>8,
    'building_element_revision'=>2,'quantity_source_ref'=>'building_element:5:2','quantity_decimal'=>'10.0000',
    'cost_components'=>['labor'=>'90','material'=>'18','equipment'=>'0','subcontract'=>'0','other'=>'0'],
    'labor_driver'=>'hours','labor_hours'=>'18','labor_hourly_rate'=>'50'];
$area=MeasuredConversion::preview($line,$element,$geometry,'area');
if($area['quantity']!=='18.0000'||$area['components']['material']!=='10.0000'||$area['components']['labor']!=='50.0000'||$area['labor']['hours']!=='18.0000'||$area['labor']['norm']!=='1.0000'||$area['writes_performed'])
    throw new RuntimeException('Area total, five costs and labor must reconcile');
$perimeterLine=array_replace($line,['labor_driver'=>null,'cost_components'=>['labor'=>'0','material'=>'54','equipment'=>'0','subcontract'=>'0','other'=>'0']]);
$perimeter=MeasuredConversion::preview($perimeterLine,$element,$geometry,'perimeter');
if($perimeter['quantity']!=='54.0000'||$perimeter['components']['material']!=='10.0000'||$perimeter['unit']!=='m¹')throw new RuntimeException('Perimeter used twice or confused with width');
foreach([
 [$line,array_replace($element,['revision'=>3]),$geometry,'area'],
 [$line,$element,array_replace($geometry,['area_m2'=>'180.00000000']),'area'],
 [$line,$element,array_replace($geometry,['width_m'=>null]),'area'],
 [$line,$element,$geometry,'width'],
 [$line,$element,$geometry,'perimeter'],
 [array_replace($line,['quantity_decimal'=>'9']),$element,$geometry,'area'],
] as [$badLine,$badElement,$badGeometry,$badBasis]){
    $blocked=false;try{MeasuredConversion::preview($badLine,$badElement,$badGeometry,$badBasis);}catch(DomainException){$blocked=true;}
    if(!$blocked)throw new RuntimeException('Unproven measured conversion accepted');
}
echo "OFFICE_CALC_CENTRAL_UNITS_MEASURED_CONVERSION=PASS\n";
