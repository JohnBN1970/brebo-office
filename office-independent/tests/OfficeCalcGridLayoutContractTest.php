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
if(substr_count($source,"echo '<!doctype")!==3)throw new RuntimeException('List, editable draft and confirmed external views must exist');
foreach(['Gezamenlijke calculaties','Bevestigde WpCalc-calculatie (alleen lezen)','Financiële calculatieregels','OfficeCalcExternalHistoryStore::confirmedWorkbench','EXTERNAL_READ_ONLY'] as $required)
    if(!str_contains($source,$required))throw new RuntimeException('Calc view contract missing: '.$required);
$externalStart=strpos($source,'$external=\\Brebo\\Office\\Calculation\\OfficeCalcExternalHistoryStore::confirmedWorkbench');
$externalEnd=strpos($source,'$lines=$repo->list',$externalStart===false?0:$externalStart);
if($externalStart===false||$externalEnd===false||$externalEnd<=$externalStart)throw new RuntimeException('External view must be dispatched before editable draft');
$externalView=substr($source,$externalStart,$externalEnd-$externalStart);
// Confirmed financial source stays immutable. Only the dedicated, guarded
// revision promotion command may create a new native revision.
$promotionGuard="if((\$_POST['action']??null)!=='promote_external_revision')\$deny(409,'EXTERNAL_READ_ONLY')";
foreach([$promotionGuard,"if(\$collaboration===null)\$deny(403,'COLLABORATION_REQUIRED')",
    "hash_equals(\$externalCsrf,\$_POST['csrf'])","if(!is_int(\$selectedVersion)||!is_string(\$expected))",
    "if(!empty(\$source['can_promote'])&&\$collaboration!==null)",
    'OfficeCalcExternalRevisionPromoter','->promote($draft,$actor,$selectedVersion,$expected,$rights,$uploads)',
    'name="source_version_id"','name="expected_revision"','name="csrf"',
    'name="action" value="promote_external_revision"','Omzetten naar bewerkbare revisie'] as $required){
    if(!str_contains($externalView,$required))throw new RuntimeException('External promotion guard missing: '.$required);
}
if(substr_count($externalView,'<form')!==1||substr_count($externalView,'name="action"')!==1
    ||str_contains($externalView,'name="quantity"')||str_contains($externalView,'name="unit_cost"')
    ||strpos($externalView,$promotionGuard)>strpos($externalView,'->promote('))
    throw new RuntimeException('Confirmed financial source must not expose edit controls; only guarded promotion is allowed');
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalDisplayNumber.php';
foreach([
    ['quantity','1.0000','1'],['quantity','44.0000','44'],['quantity','1.2345','1,2345'],
    ['quantity','1000.0100','1.000,01'],['quantity',null,'—'],['quantity','0.0000','0'],
    ['money','448.0000','448,00'],['money','14914.00000000','14.914,00'],
    ['money','21661.49','21.661,49'],['money','0.0000','0,00'],
    ['money','9.995','10,00'],['money','-0.005','-0,01'],['money',null,'—']
] as [$method,$raw,$expected]){
    if(\Brebo\Office\Calculation\OfficeCalcExternalDisplayNumber::$method($raw)!==$expected)
        throw new RuntimeException('External Calc number display regression: '.$method);
}
require_once dirname(__DIR__).'/src/Calculation/OfficeCalcExternalTailView.php';
$tailHtml=\Brebo\Office\Calculation\OfficeCalcExternalTailView::render([
    ['itemtype'=>'32','volgnr'=>'0','loon'=>'4.48e2','materiaal'=>'__OFFICE_NULL_REVIEW__','totaal'=>'448.0000'],
    ['itemtype'=>'1','volgnr'=>'1','percentage'=>'1e-1','subtotaal'=>'44.8'],
    ['itemtype'=>'8','percentage'=>'0.02','bedrag'=>'492.80','subtotaal'=>'9.856'],
    ['itemtype'=>'64','totaal'=>'502.656'],
]);
foreach(['Staartblad · originele bron','448,00','10%','2%','492,80','9,86','502,66','—'] as $required)
    if(!str_contains($tailHtml,$required))throw new RuntimeException('Source tail display missing: '.$required);
if(str_contains($tailHtml,'<form')||str_contains($tailHtml,'__OFFICE_NULL_REVIEW__'))throw new RuntimeException('Source tail must be read-only and hide null sentinel');
foreach(['OfficeCalcExternalTailView::render','calc_labor_hourly_rate','hours_complete'] as $required)
    if(!str_contains($externalView,$required))throw new RuntimeException('Source tail/hours view wiring missing: '.$required);
if(!str_contains($source,'OfficeCalcProjectLaborTotal::byHeading'))throw new RuntimeException('Native heading hours wiring missing');
foreach(['$money($summary[','$quantity($external[','$quantity($value)','$money($value)','$money(bcmul('] as $contract)
    if(!str_contains($externalView,$contract))throw new RuntimeException('External Calc number display wiring missing: '.$contract);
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
$recipePanel=file_get_contents(dirname(__DIR__).'/public/office-calc-crm-recipe-panel.php');
$standardCatalog=file_get_contents(dirname(__DIR__).'/src/Calculation/OfficeCalcStandardRecipeCatalog.php');
if(!is_string($repositorySource)||!str_contains($repositorySource,"'cost_components'=>["))throw new RuntimeException('Canonical cost component read model missing');
foreach(['OfficeCalcStandardRecipeCatalog::all()','template_code','Nog niet gekoppeld · later parametrisch koppelen','Standaardrecept aan calculatie toevoegen','recipesAvailable()'] as $contract){
 if(!str_contains($recipePanel.$repositorySource,$contract))throw new RuntimeException('Standalone standard recipe contract missing: '.$contract);
}
if(!is_string($standardCatalog)||!str_contains($standardCatalog,"'kozijn-vervangen'")||!str_contains($standardCatalog,"'gevel-na-isoleren'"))
 throw new RuntimeException('Packaged standard recipe templates missing');
if(str_contains($recipePanel,'Koppel eerst een gebouw met bouwdelen aan deze Deal'))
 throw new RuntimeException('A building must not be required to add a standard recipe');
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


require_once dirname(__DIR__).'/src/Calculation/OfficeCalcDwellingPriceSummary.php';
use Brebo\Office\Calculation\OfficeCalcDwellingPriceSummary as DwellingPrices;
$makeRecipe=static function(string $name,int $type,int $element,array $weights,string $cost):array{
    $quantity='0.0000';$objects=[];$current=[];
    foreach($weights as $id=>$q){
        $quantity=bcadd($quantity,$q,4);$revision=hash('sha256','home'.$id);
        $objects[$id]=['dwelling_id'=>$id,'dwelling_code'=>'W'.$id,'dwelling_revision'=>$revision];
        $current[]=['id'=>$id,'code'=>'W'.$id,'revision'=>$revision];
    }
    $line=['line_id'=>'rcp-'.$name.'-work','included'=>true,'rule_type'=>'normal','actual_quantity'=>null,
        'direct_total'=>$cost,'effective_quantity'=>$quantity,'source_building_id'=>4,'building_element_id'=>$element,'building_element_revision'=>1];
    $hash=hash('sha256','element'.$element);
    $recipe=['instance_id'=>$name,'source'=>['id'=>$element,'revision'=>1,'building_id'=>4,'housing_type_id'=>$type],
        'dwelling_application'=>['mode'=>'selection','building_id'=>4,'housing_type_id'=>$type,'element_id'=>$element,'element_revision'=>1,'source_hash'=>$hash,'objects'=>$objects],
        'requires_recalculation'=>false,'dwelling_breakdown'=>['required_quantities'=>['work'=>$weights]],
        'lines'=>[['key'=>'work','formula_canonical_quantity'=>$quantity,'required_quantity'=>$quantity,'requires_recalculation'=>false]],
        'canonical_lines'=>[$line],'direct_cost'=>$cost];
    return [$recipe,$line,['building_id'=>4,'housing_type_id'=>$type,'element_revision'=>1,'source_hash'=>$hash,'dwellings'=>$current]];
};
[$ra,$la,$ca]=$makeRecipe('a',1,11,[101=>'1.0000',102=>'3.0000'],'400.00000000');
[$rb,$lb,$cb]=$makeRecipe('b',2,12,[103=>'1.0000'],'300.00000000');
[$rc,$lc,$cc]=$makeRecipe('c',1,13,[101=>'1.0000'],'100.00000000');
$shared=['line_id'=>'shared','included'=>true,'rule_type'=>'distributed','direct_total'=>'200.00000000'];
$option=['line_id'=>'option','included'=>false,'direct_total'=>'0.00000000','option_total'=>'500.00000000'];
$source=['buildings'=>[['building_id'=>4,'name'=>'Blok 4','count_status'=>'verified','concrete_dwelling_count'=>4,
    'dwellings'=>[['id'=>101],['id'=>102],['id'=>103],['id'=>104]],
    'housing_types'=>[['id'=>1,'code'=>'A','name'=>'Type A'],['id'=>2,'code'=>'B','name'=>'Type B']]]]];
$commercial=['direct_decimal'=>'1000.00000000','totals'=>['direct_cents'=>100000,'sale_cents'=>125000,'commercial_adjustment_cents'=>5000],
    'recipes'=>[
        'a'=>['direct_decimal'=>'400.00000000','direct_cents'=>40000,'sale_cents'=>48000,'line_ids'=>[1]],
        'b'=>['direct_decimal'=>'300.00000000','direct_cents'=>30000,'sale_cents'=>36000,'line_ids'=>[2]],
        'c'=>['direct_decimal'=>'100.00000000','direct_cents'=>10000,'sale_cents'=>12000,'line_ids'=>[3]]],
    'non_recipe_lines'=>[['direct_cents'=>20000,'sale_cents'=>24000]]];
$choices=static fn(int $id):array=>[11=>$ca,12=>$cb,13=>$cc][$id];
$prices=DwellingPrices::build([$la,$lb,$lc,$shared,$option],[$ra,$rb,$rc],$source,$commercial,'1000.00000000',$choices);
if($prices['registered_count']!==4||$prices['selected_count']!==3||$prices['basis']!=='register'
    ||DwellingPrices::average($prices['sale_cents'],$prices['basis_count'])!=='31250'
    ||$prices['homes'][101]['direct_cents']!=='20000'||$prices['homes'][102]['direct_cents']!=='30000'
    ||$prices['homes'][101]['sale_cents']!=='24000'||$prices['homes'][102]['sale_cents']!=='36000'
    ||$prices['types']['4:1']['count']!==2||$prices['types']['4:1']['sale_cents']!=='60000'
    ||$prices['unassigned_direct_cents']!=='20000'||$prices['unassigned_sale_cents']!=='29000')
    throw new RuntimeException('Dwelling prices must reconcile costs, selected home deviations, repeated identities and unallocated balance');
$complete=DwellingPrices::build([$la,$lb,$lc,$option],[$ra,$rb,$rc],$source,null,'800',$choices);
if(!$complete['complete']||$complete['basis']!=='selected'||$complete['basis_count']!==3||$complete['sale_cents']!==null
    ||$complete['unassigned_direct_cents']!=='0'||DwellingPrices::average($complete['direct_cents'],3)!=='26667')
    throw new RuntimeException('Complete selected scope must use unique homes, never the full register');
$stale=DwellingPrices::build([$la,$lb,$lc,$shared,$option],[$ra,$rb,$rc],$source,$commercial,'1000',
    static fn(int $id):array=>$id===11?array_replace($ca,['source_hash'=>str_repeat('f',64)]):$choices($id));
if($stale['unassigned_recipes']!==1||isset($stale['homes'][102])||$stale['unassigned_direct_cents']!=='60000')throw new RuntimeException('Stale recipe cannot attribute prices');
$denied=$source;$denied['buildings'][0]['count_status']='not_authorized';$denied['buildings'][0]['dwellings']=[];
$unknown=DwellingPrices::build([$shared],[],$denied,null,'200',$choices);
if($unknown['basis_count']!==null||DwellingPrices::average($unknown['direct_cents'],$unknown['basis_count'])!==null)throw new RuntimeException('Unauthorized count must remain unknown');
[$tiny,$tinyLine,$tinyChoices]=$makeRecipe('tiny',1,15,[101=>'1',102=>'1'],'0.01000000');
$small=DwellingPrices::build([$tinyLine],[$tiny],$source,null,'0.01',static fn(int $id):array=>$tinyChoices);
if($small['homes'][101]['direct_cents']!=='1'||$small['homes'][102]['direct_cents']!=='0')throw new RuntimeException('Exact deterministic cent balance');
if(!str_contains(DwellingPrices::render($prices),'data-dwelling-price-home="101"')||!str_contains(DwellingPrices::metrics($prices),'€ 312,50'))throw new RuntimeException('Visible dwelling KPI and address breakdown missing');
echo "OFFICE_CALC_DWELLING_PRICE_SUMMARY=PASS\n";


/* A disabled recipe feature must render a useful status, not an empty tab. */
(function (): void {
    $repo = new class {
        public static function recipesAvailable(): bool { return false; }
        public static function linkedRecipesAvailable(): bool { return false; }
    };
    $draft=1;$actor=1;$rights=static fn()=>false;
    $h=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
    $csrf='fixture';$expectedRevision='fixture';$workbenchUrl='/office-test/calculatie/samenwerken';
    ob_start();
    require dirname(__DIR__).'/public/office-calc-crm-recipe-panel.php';
    $html=ob_get_clean();
    if(!str_contains($html,'id="calc-recipes"')||!str_contains($html,'role="status"')
        ||!str_contains($html,'De calculatiesamenwerking is nog niet vrijgegeven')||str_contains($html,'<form'))
        throw new RuntimeException('Disabled recipes must show a status without write controls');
    $comparison=null;
    ob_start();
    require dirname(__DIR__).'/public/office-calc-approved-recipe-library-panel.php';
    $html=ob_get_clean();
    if(!str_contains($html,'id="calc-recipe-library"')||!str_contains($html,'role="status"')||str_contains($html,'<form'))
        throw new RuntimeException('Unavailable reference library must show a status without controls');
    $repo = new class {
        public static function recipesAvailable(): bool { return true; }
        public static function linkedRecipesAvailable(): bool { return true; }
    };
    $buildingElements=[];$recipeGroups=[];
    $oldGet=$_GET;$oldPost=$_POST;$_GET=[];$_POST=[];
    $comparison=null;
    try {
        ob_start();
        require dirname(__DIR__).'/public/office-calc-crm-recipe-panel.php';
        $html=ob_get_clean();
    } finally { $_GET=$oldGet;$_POST=$oldPost; }
    if(!str_contains($html,'class="calc-section calc-recipe-panel" open')||!str_contains($html,'Nog geen receptinstanties in deze calculatie')
        ||!str_contains($html,'Standaardrecept kiezen')||!str_contains($html,'id="calc-recipe-library"'))
        throw new RuntimeException('Enabled empty recipe workspace must open and show next actions');
})();
echo "OFFICE_CALC_RECIPE_EMPTY_STATE=PASS\n";


(function (): void {
    require_once dirname(__DIR__).'/src/Calculation/OfficeCalcHistoricalRecipeProposals.php';
    $class = \Brebo\Office\Calculation\OfficeCalcHistoricalRecipeProposals::class;
    $id = 'hist-calc-'.str_repeat('a',64);
    $item = [
        'schema'=>'historical_calc_recipe_proposal_v1','recipe_proposal_id'=>$id,'revision'=>1,
        'name_proposed'=>'Fictieve gevelafwerking', 'discipline_proposed'=>'gevel_metselwerk', 'proposed_unit'=>'m2',
        'review_status'=>'requires_human_review','approved'=>false,'executable'=>false,'canonical_import_allowed'=>false,
        'lines'=>[],'source_refs'=>[['source_id'=>'private-fixture']],
    ];
    $raw = json_encode($item, JSON_THROW_ON_ERROR);
    $proposals = $class::parse($raw."\n");
    $instance = $proposals[$id]['instance'];
    $batch = ['sha256'=>hash('sha256',$raw),'proposals'=>$proposals];
    $request = ['proposal_id'=>$id,'batch_sha256'=>$batch['sha256'],'confirmed'=>'1'];
    $lines = [['norm_source'=>'Gecontroleerde proefnorm']];
    $origin = $class::verifyApplication($batch,$request,$instance,['unit'=>'m2'],$lines);
    if ($origin['proposal_id'] !== $id || strlen($instance) !== 32 || isset($proposals[$id]['source_refs'])
        || $class::forDraft(1,1,null) !== null) {
        throw new RuntimeException('Historical proposal must have a stable identity and private origin.');
    }
    $reject = static function (callable $call): void {
        try {$call();} catch (DomainException) {return;}
        throw new RuntimeException('Unsafe historical recipe proposal was accepted.');
    };
    $reject(static fn()=>$class::parse($raw."\n".$raw));
    $reject(static fn()=>$class::parse(json_encode(array_replace($item,['approved'=>true]),JSON_THROW_ON_ERROR)));
    $reject(static fn()=>$class::verifyApplication(null,$request,$instance,['unit'=>'m2'],$lines));
    $reject(static fn()=>$class::verifyApplication($batch,array_replace($request,['batch_sha256'=>str_repeat('0',64)]),$instance,['unit'=>'m2'],$lines));
    $reject(static fn()=>$class::verifyApplication($batch,$request,$instance,['unit'=>'st'],$lines));
    $reject(static fn()=>$class::verifyApplication($batch,$request,$instance,['unit'=>'m2'],[['norm_source'=>'']]));
})();
echo "OFFICE_CALC_HISTORICAL_RECIPE_PROPOSALS=PASS\n";
