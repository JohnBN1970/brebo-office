<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Buildings/OfficeBuildingModel.php';
use Brebo\Office\Buildings\OfficeBuildingModel;
$elements=[7=>['revision'=>2]];
$position=['position'=>'K01-01','element_id'=>7,'element_revision'=>2,'x'=>0,'y'=>0,'z'=>500,'width'=>1200,'depth'=>80,'height'=>1300,'measure'=>null,'placement_source'=>'manual','source_label'=>''];
$model=['unit'=>'mm','envelope'=>['width'=>10000,'depth'=>5000,'height'=>3000],'positions'=>[$position]];
if (OfficeBuildingModel::normalize($model,$elements)!==$model) throw new RuntimeException('Geometry changed');
$reject=static function(array $input)use($elements):void{
    try{OfficeBuildingModel::normalize($input,$elements);}catch(DomainException){return;}
    throw new RuntimeException('Invalid geometry accepted');
};
foreach(['element_id'=>77,'element_revision'=>1,'height'=>3000,'x'=>-1,'width'=>0,'y'=>0.5] as $k=>$v) $reject(array_replace($model,['positions'=>[array_replace($position,[$k=>$v])]]));
$reject(array_replace($model,['positions'=>[$position,array_replace($position,['position'=>'k01-01'])]]));
$front=['face'=>'front','source_label'=>'front.png','image_width_px'=>320,'image_height_px'=>240,'reference_axis'=>'horizontal','reference_mm'=>2000,'reference'=>[20,15,80,15],'bounds'=>[10,30,310,120]];
$side=['face'=>'right','source_label'=>'right.png','image_width_px'=>320,'image_height_px'=>240,'reference_axis'=>'vertical','reference_mm'=>2000,'reference'=>[10,40,10,120],'bounds'=>[20,40,220,160]];
$source=['method'=>'orthogonal_image_reference','width_view'=>$front,'depth_view'=>$side];
$sourced=$model+['envelope_source'=>$source];
if(OfficeBuildingModel::normalize($sourced,$elements)!==$sourced)throw new RuntimeException('Envelope evidence lost');
$reject(array_replace($sourced,['envelope'=>array_replace($model['envelope'],['width'=>10001])]));
$reject(array_replace($sourced,['envelope_source'=>null]));
foreach ([['reference'=>[20,15,80,23]],['reference'=>[20,15,25,15]],['bounds'=>[310,30,10,120]],['bounds'=>[10,30,321,120]],['reference_mm'=>0],['reference_mm'=>2000.5],['image_width_px'=>1000000],['source_label'=>''],['reference_axis'=>'diagonal'],['face'=>'left']] as $bad) {
    $changed=$source;$changed['width_view']=array_replace($front,$bad);
    $reject(array_replace($sourced,['envelope_source'=>$changed]));
}
$changed=$source;$changed['depth_view']['bounds']=[20,40,220,170];
$reject(array_replace($sourced,['envelope_source'=>$changed]));
$changed['depth_view']['bounds']=[20,40,220,162];
$rounded=array_replace($sourced,['envelope'=>array_replace($model['envelope'],['height'=>3025]),'envelope_source'=>$changed]);
if(OfficeBuildingModel::normalize($rounded,$elements)!==$rounded)throw new RuntimeException('Envelope height rounding mismatch');

$imagePosition=array_replace($position,['placement_source'=>'image_proposal','source_label'=>'FICTIEVE GEVEL.png']);
$imageModel=array_replace($model,['positions'=>[$imagePosition]]);
if(OfficeBuildingModel::normalize($imageModel,$elements)!==$imageModel)throw new RuntimeException('Image proposal source lost');
foreach(['front','back','left','right'] as $face) {
    $facade=array_replace($imageModel,['positions'=>[array_replace($imagePosition,['source_face'=>$face])]]);
    if(OfficeBuildingModel::normalize($facade,$elements)!==$facade)throw new RuntimeException('Source face lost');
}
foreach(['top','constructor',null,7,[]] as $face) $reject(array_replace($imageModel,['positions'=>[array_replace($imagePosition,['source_face'=>$face])]]));
$reject(array_replace($model,['positions'=>[array_replace($position,['source_face'=>'front'])]]));
$reject(array_replace($imageModel,['positions'=>[array_replace($imagePosition,['source_label'=>''])]]));
$reject(array_replace($imageModel,['positions'=>[array_replace($imagePosition,['placement_source'=>'unknown'])]]));
$observations=[];
foreach(['opening.width.middle'=>1200.4,'opening.height.middle'=>1300.7] as $k=>$v) $observations[]=['key'=>$k,'provenance'=>'measured','method'=>'manual_tape','value'=>['value'=>$v,'unit'=>'mm'],'confidence'=>0.8,'uncertaintyMm'=>3.0];
$measured=array_replace($model,['positions'=>[array_replace($position,['measure'=>$observations])]]);
if(OfficeBuildingModel::normalize($measured,$elements)!==$measured)throw new RuntimeException('Measure evidence lost');
$observations[0]['value']['unit']='m';
$reject(array_replace($model,['positions'=>[array_replace($position,['measure'=>$observations])]]));

$paneA=['code'=>'GL-A','parent'=>'K01-01','face'=>'front','u'=>80,'v'=>100,'width'=>450,'height'=>1000];
$paneB=['code'=>'GL-B','parent'=>'K01-01','face'=>'front','u'=>600,'v'=>100,'width'=>450,'height'=>1000];
$glassModel=$model+['glass_panes'=>[$paneA,$paneB]];
if(OfficeBuildingModel::normalize($glassModel,$elements)!==$glassModel)throw new RuntimeException('Glass pane geometry lost');
foreach ([['code'=>'gl-a'],['code'=>'K01-01'],['u'=>300],['v'=>500],['width'=>0],['u'=>-1],['parent'=>'UNKNOWN'],['face'=>'back']] as $bad)
    $reject(array_replace($glassModel,['glass_panes'=>[$paneA,array_replace($paneB,$bad)]]));
$reject(array_replace($glassModel,['positions'=>[array_replace($position,['y'=>10])]]));
$reject(array_replace($glassModel,['positions'=>[]]));
$reject(array_replace($glassModel,['glass_panes'=>NULL]));
require_once dirname(__DIR__,2).'/web/modules/custom/brebo_glass/src/Service/GlassBuildingModelContext.php';
$context=['schema'=>'brebo.building_model.glass_context.v1','building_id'=>5,'model_revision'=>8,'unit'=>'mm',
    'envelope'=>$model['envelope'],'parent'=>array_intersect_key($position,array_flip(['position','element_id','element_revision','x','y','z','width','depth','height'])),
    'pane'=>$paneA,'geometry'=>['x'=>80,'y'=>0,'z'=>600,'width'=>450,'depth'=>0,'height'=>1000],
    'status'=>'concept_geometry_only','measurement_verified'=>false,'engineering_status'=>'requires_expert_review'];
$mapping=['native_building_id'=>5,'native_model_revision'=>8,'native_element_id'=>7,'native_element_revision'=>2,'native_parent_position'=>'K01-01','pane_code'=>'GL-A',
    'legacy_building_nid'=>77,'legacy_project_nid'=>88,'legacy_position_id'=>99,'mapping_reference'=>'FICTIEVE MAPPING'];
$row=['id'=>99,'building_nid'=>77,'project_nid'=>88,'position_code'=>'GL-A','width_mm'=>440,'height_mm'=>990,'technical_status'=>'approved'];
$preview=Drupal\brebo_glass\Service\GlassBuildingModelContext::compare(json_encode($context,JSON_THROW_ON_ERROR),$mapping,$row);
if($preview['approval_allowed']!==false||$preview['measurement_verified']!==false||$preview['recommended_composition']!==null||
    $preview['model_width_mm']!==450||$preview['registered_order_width_mm']!==440||count($preview['required_assessments'])!==5)
    throw new RuntimeException('Concept context incorrectly promoted or geometry lost');
$checkContext=static function(array $c,array $m,array $r):void{
    try{Drupal\brebo_glass\Service\GlassBuildingModelContext::compare(json_encode($c,JSON_THROW_ON_ERROR),$m,$r);}catch(DomainException){return;}
    throw new RuntimeException('Invalid glass-model mapping accepted');
};
$checkContext($context,array_replace($mapping,['native_model_revision'=>9]),$row);
$checkContext($context,array_replace($mapping,['legacy_building_nid'=>5]),$row);
$checkContext($context,$mapping,array_replace($row,['position_code'=>'OTHER']));
$checkContext(array_replace($context,['measurement_verified'=>true]),$mapping,$row);
$checkContext(array_replace($context,['geometry'=>array_replace($context['geometry'],['z'=>601])]),$mapping,$row);
$checkContext(array_replace($context,['pane'=>array_replace($paneA,['width'=>1200])]),$mapping,$row);
echo "BUILDING_MODEL_GEOMETRY=PASS\n";
