<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Calculation/OfficeCalcExecutionSnapshot.php';
use Brebo\Office\Calculation\{OfficeCalcExecutionSnapshot,OfficeCalcLineRules,OfficeCalcBuildingRecipe};

$expect=static function(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);};
$reject=static function(callable $fn,string $label):void {try{$fn();}catch(DomainException){return;}throw new RuntimeException($label);};
$make=static fn(int $id,array $extra=[]):array=>array_replace(['id'=>$id,'code'=>'M:line'.$id,'description'=>'Regel '.$id,'quantity'=>'1.2345','unit'=>'m',
    'labour_unit_cost'=>'0.0000','material_unit_cost'=>'2.0000','equipment_unit_cost'=>'0.0000','subcontracting_unit_cost'=>'0.0000','other_unit_cost'=>'0.0000'], $extra);
$catalog=['contract'=>'office-material-price-v1','supplier_article_id'=>37,'price_id'=>93,'import_id'=>12,'article_code'=>'ABC-1','supplier'=>'Fictieve leverancier','unit'=>'m','net_price'=>'2.0000','currency'=>'EUR','private_unrelated_note'=>'Do not copy'];
$rows=[
    $make(101,['source_details'=>json_encode($catalog),'price_source_type'=>'article','source_supplier'=>'Fictieve leverancier','source_unit_price'=>'2.0000','source_reference'=>'sales:price:93','source_price_date'=>'2026-12-10']),
    $make(102,['code'=>'L:norm','quantity'=>'8.0000','unit'=>'st','labour_unit_cost'=>'62.5000','material_unit_cost'=>'2.0000',
        'equipment_unit_cost'=>'3.0000','subcontracting_unit_cost'=>'4.0000','other_unit_cost'=>'5.0000',
        'calc_labor_norm'=>'1.2500','calc_labor_hours'=>'10.0000','calc_labor_hourly_rate'=>'50.0000','calc_labor_driver'=>'norm','calc_labor_rate_code'=>'MONTAGE',
        'source_details'=>json_encode([OfficeCalcLineRules::KEY=>['type'=>'adjustable','actual_quantity'=>'6']])]),
    $make(103,['code'=>'L:unknown','labour_unit_cost'=>'1','material_unit_cost'=>'0']),
    $make(104,['code'=>'L:free','quantity'=>'2','labour_unit_cost'=>'0','material_unit_cost'=>'0','calc_labor_hours'=>'3','calc_labor_norm'=>'1.5','calc_labor_hourly_rate'=>'0']),
    $make(105,['code'=>'L:actualzero','quantity'=>'4','labour_unit_cost'=>'1','material_unit_cost'=>'0','calc_labor_hours'=>'6','calc_labor_norm'=>'1.5',
        'source_details'=>json_encode([OfficeCalcLineRules::KEY=>['type'=>'adjustable','actual_quantity'=>'0']])]),
    $make(106,['code'=>'L:option','labour_unit_cost'=>'100','calc_labor_hours'=>'500','source_details'=>json_encode([OfficeCalcLineRules::KEY=>['type'=>'option']])]),
    $make(107,['unit'=>null,'source_details'=>json_encode([OfficeCalcLineRules::KEY=>['type'=>'note']])]),
    $make(110,['code'=>'M:free-material','quantity'=>'2.5000','material_unit_cost'=>'0.0000']),
];
$source=['id'=>9,'building_id'=>8,'revision'=>2,'housing_type_id'=>null,'quantity'=>'16','unit'=>'st','description'=>'Fictieve kozijnen'];
$input=['recipe_instance_id'=>'blocks','recipe_name'=>'Kozijnen','lines'=>[
    ['key'=>'screws','description'=>'Schroeven','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'12','unit_cost'=>'10','loss_pct'=>'10','package_size'=>'100','price_basis'=>'package'],
]];
$projection=OfficeCalcBuildingRecipe::calculate($input,$source);
$recipe=['instance_id'=>'blocks','name'=>'Kozijnen','source'=>$source,'input'=>$projection['input'],'price_snapshots'=>[],'rate_snapshots'=>[]];
$recipe['snapshot_hash']=hash('sha256',json_encode($recipe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$rows[]=$make(108,['code'=>'M:rcp-blocks-screws','description'=>'Schroeven','quantity'=>'3.0000','unit'=>'verpakking','material_unit_cost'=>'10.0000','source_details'=>json_encode([OfficeCalcBuildingRecipe::METADATA_KEY=>$recipe])]);
$hash=hash('sha256','immutable source fixture');$snapshot=OfficeCalcExecutionSnapshot::build($rows,$hash);
$byId=OfficeCalcExecutionSnapshot::rowsById($snapshot);
$expect(count($snapshot['rows'])===9&&count($snapshot['financial_line_sources'])===8,'Physical rows remain separate from component financial lines');
$expect($byId[101]['physical_quantity']==='1.2345'&&$byId[101]['unit']==='m','All four physical decimals retained');
$expect($byId[101]['price_source']['identity_key']==='sales:supplier-article:37'&&$byId[101]['price_source']['price_id']==='93','Canonical supplier article and price identity retained');
$expect(!str_contains(json_encode($snapshot),'Do not copy'),'Unrelated source details are not copied');
$expect($byId[102]['labor']['hours']==='7.5000'&&$byId[102]['labor']['norm']==='1.2500','Actual quantity scales existing hours exactly once');
$expect($byId[104]['labor']['hours']==='3.0000'&&!isset($snapshot['financial_line_sources']['104-labor']),'Zero-priced labor still has physical hours without fictional financial line');
$expect($byId[110]['cost_types']===['material']&&$byId[110]['physical_quantity']==='2.5000'&&!isset($snapshot['financial_line_sources']['110-material']),'Zero-priced material still has physical quantity and type without fictional financial line');
$expect($byId[105]['effective_quantity']==='0.0000'&&$byId[105]['labor']['hours']==='0.0000','Explicit actual zero retained');
$expect(!$byId[106]['included']&&$byId[106]['labor']['hours']==='0.0000'&&$byId[107]['physical_quantity']===null,'Options excluded and missing unit remains unknown');
$expect($snapshot['labor_summary']===['hours'=>'10.5000','labor_lines'=>4,'unknown_lines'=>1,'complete'=>false],'Unknown hours do not become zero or double count mixed components');
$expect($byId[108]['effective_quantity']==='3.0000'&&$byId[108]['canonical_unit']==='verpakking'
    &&$byId[108]['physical_quantity']==='300.0000'&&$byId[108]['unit']==='st','Package financial basis and physical units remain separate');
$expect($byId[108]['recipe']['required_quantity']==='211.2000'&&$byId[108]['recipe']['purchase_quantity']==='300.0000','Consumption and purchase retained independently');
$expect(OfficeCalcExecutionSnapshot::build($rows,$hash)===$snapshot,'Build is deterministic without live catalogue/time');
$financial=[];
foreach($rows as $raw){$p=OfficeCalcLineRules::project($raw);if(!$p['included']||bccomp($p['effective_quantity'],'0',4)===0)continue;foreach($p['unit_costs'] as$type=>$cost)if(bccomp($cost,'0',4)!==0)$financial[]=['line_id'=>$raw['id'].'-'.$type,'quantity_decimal'=>$p['effective_quantity'],'cost_type'=>$type,'unit_cost_decimal'=>$cost,'description'=>$raw['description']];}
$expect(OfficeCalcExecutionSnapshot::validate($snapshot,$financial,$hash)===$snapshot,'Exact references validate');
$bad=$snapshot;$bad['financial_line_sources']['102-material']='101';$reject(fn()=>OfficeCalcExecutionSnapshot::validate($bad,$financial,$hash),'Cross-row reference rejected');
$bad=$snapshot;$bad['rows'][1]['labor']['hours']='10.0000';$reject(fn()=>OfficeCalcExecutionSnapshot::validate($bad,$financial,$hash),'Wrong effective labor total rejected');
$bad=$rows;$bad[8]['quantity']='4.0000';$different=OfficeCalcExecutionSnapshot::build($bad,$hash)['rows'][8];
$expect(!$different['recipe']['formula_matches']&&$different['recipe']['required_quantity']===null&&$different['physical_quantity']==='400.0000','Changed canonical quantity never replaced by stale recipe consumption');
$fractionalInput=$input;$fractionalInput['lines'][0]=array_replace($fractionalInput['lines'][0],['unit'=>'kg','factor'=>'0.01','package_size'=>'0.3333','loss_pct'=>'0']);
$fractionalProjection=OfficeCalcBuildingRecipe::calculate($fractionalInput,$source);
$fractionalRecipe=array_replace($recipe,['input'=>$fractionalProjection['input']]);unset($fractionalRecipe['snapshot_hash']);
$fractionalRecipe['snapshot_hash']=hash('sha256',json_encode($fractionalRecipe,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$fractionalRow=$make(109,['code'=>'M:rcp-blocks-screws','quantity'=>'1.0000','unit'=>'verpakking','source_details'=>json_encode([
    OfficeCalcBuildingRecipe::METADATA_KEY=>$fractionalRecipe,OfficeCalcLineRules::KEY=>['type'=>'adjustable','actual_quantity'=>'1.2345']])]);
$fractional=OfficeCalcExecutionSnapshot::build([$fractionalRow],$hash)['rows'][0];
$expect($fractional['effective_quantity']==='1.2345'&&$fractional['unit']==='kg'&&$fractional['physical_quantity']===null
    &&$fractional['physical_quantity_reason']==='package_quantity_precision'&&$fractional['recipe']['purchase_quantity']===null,
    'Eight-decimal package product is never silently truncated to physical four-decimal quantity');
$reject(fn()=>OfficeCalcExecutionSnapshot::validate($snapshot,$financial,str_repeat('a',64)),'Source hash mismatch rejected');
// Optional frozen source: rectangular document-backed recipe geometry, not a cut approval.
$rectSource=array_replace($source,['quantity'=>'16.0000','source_reference'=>'office-doc:1:'.str_repeat('a',64).':takeoff:'.str_repeat('b',32).':row:0']);
$rectInput=['recipe_instance_id'=>'rectangle','recipe_name'=>'Omtrekprofiel','width_m'=>'1.2','height_m'=>'1.5','lines'=>[
    ['key'=>'profile','description'=>'Profiel','cost_type'=>'material','unit'=>'m','basis'=>'perimeter_m','factor'=>'1','unit_cost'=>'2','loss_pct'=>'10'],
]];
$rectProjection=OfficeCalcBuildingRecipe::calculate($rectInput,$rectSource);
$rectMeta=['instance_id'=>'rectangle','name'=>'Omtrekprofiel','source'=>$rectSource,'input'=>$rectProjection['input'],'price_snapshots'=>[],'rate_snapshots'=>[]];
$rectMeta['snapshot_hash']=hash('sha256',json_encode($rectMeta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$rect=$make(111,['code'=>'M:rcp-rectangle-profile','description'=>'Profiel','quantity'=>$rectProjection['lines'][0]['canonical_quantity'],
    'source_details'=>json_encode($catalog+[OfficeCalcBuildingRecipe::METADATA_KEY=>$rectMeta]),
    'price_source_type'=>'article','source_reference'=>'sales:price:93']);
$rectSnapshot=OfficeCalcExecutionSnapshot::build([$rect],$hash);$basis=$rectSnapshot['rows'][0]['cutting_basis'];
$expect($basis['width_mm']===1200&&$basis['height_mm']===1500&&$basis['element_count']===16
    &&$basis['net_perimeter_mm']===86400&&$basis['approved_for_execution']===false&&$basis['measurement_verified_for_cutting']===false
    &&$basis['source_reference']===$rectSource['source_reference'],'Exact source geometry frozen without pretending to approve cutting');
$rectFinancial=[['line_id'=>'111-material','quantity_decimal'=>$rect['quantity'],'cost_type'=>'material','description'=>'Profiel','unit_cost_decimal'=>'2.0000']];
$expect(OfficeCalcExecutionSnapshot::validate($rectSnapshot,$rectFinancial,$hash)===$rectSnapshot,'Frozen cutting basis validates with financial source');
$bad=$rectSnapshot;$bad['rows'][0]['cutting_basis']['width_mm']=1201;
$reject(fn()=>OfficeCalcExecutionSnapshot::validate($bad,$rectFinancial,$hash),'Incorrect net geometry rejected');
$bad=$rectSnapshot;$bad['rows'][0]['cutting_basis']['approved_for_execution']=true;
$reject(fn()=>OfficeCalcExecutionSnapshot::validate($bad,$rectFinancial,$hash),'Accepted estimate cannot become approved cut instruction');
$legacyRect=$rectSnapshot;unset($legacyRect['rows'][0]['cutting_basis']);
$expect(OfficeCalcExecutionSnapshot::validate($legacyRect,$rectFinancial,$hash)===$legacyRect,'Old immutable snapshots remain valid without technical basis');
$rectMeta['input']['recipe_quantity']='16.0000';unset($rectMeta['snapshot_hash']);
$rectMeta['snapshot_hash']=hash('sha256',json_encode($rectMeta,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$override=array_replace($rect,['source_details'=>json_encode($catalog+[OfficeCalcBuildingRecipe::METADATA_KEY=>$rectMeta])]);
$expect(!isset(OfficeCalcExecutionSnapshot::build([$override],$hash)['rows'][0]['cutting_basis']),'Explicit quantity override must not become full building cutting basis');
$expect(!isset(OfficeCalcExecutionSnapshot::build([array_replace($rect,['quantity'=>'99.0000'])],$hash)['rows'][0]['cutting_basis']),'Stale formula excluded');
echo "OFFICE_CALC_ACCEPTED_CUTTING_BASIS=PASS\n";
echo "OFFICE_CALC_EXECUTION_SNAPSHOT=PASS\n";
