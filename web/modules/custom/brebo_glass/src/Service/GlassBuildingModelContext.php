<?php
declare(strict_types=1);

namespace Drupal\brebo_glass\Service;

use DomainException;

/**
 * Read-only model-to-existing-glass preflight. The caller must be an authorized
 * source operator; a browser JSON document is never a verified measurement,
 * trusted identity mapping, engineering result or permission to write.
 */
final class GlassBuildingModelContext {
  public function __construct(private readonly GlassPositionRepository $positions) {}

  public function preview(string $json, array $mapping): array {
    $id = $mapping['legacy_position_id'] ?? NULL;
    if (!is_int($id) || $id < 1) throw new DomainException('Expliciete bestaande glaspositie vereist.');
    $row = $this->positions->find($id);
    if (!$row) throw new DomainException('Glaspositie ontbreekt.');
    return self::compare($json, $mapping, $row);
  }

  public static function compare(string $json, array $mapping, array $row): array {
    if (strlen($json)>20000) throw new DomainException('Modelcontext te groot.');
    $context=json_decode($json,TRUE,16,JSON_THROW_ON_ERROR);
    if (!is_array($context)||($context['schema']??NULL)!=='brebo.building_model.glass_context.v1'
      ||($context['unit']??NULL)!=='mm'||($context['status']??NULL)!=='concept_geometry_only'
      ||($context['measurement_verified']??NULL)!==FALSE||($context['engineering_status']??NULL)!=='requires_expert_review')
      throw new DomainException('Alleen niet-vrijgegeven conceptgeometrie is toegestaan.');
    foreach(['native_building_id','native_model_revision','native_element_id','native_element_revision','legacy_building_nid','legacy_project_nid','legacy_position_id'] as $key)
      if(!is_int($mapping[$key]??NULL)||$mapping[$key]<1)throw new DomainException('Expliciete bron- en doelidentiteiten zijn verplicht.');
    $reference=$mapping['mapping_reference']??NULL;
    if(!is_string($reference)||trim($reference)===''||strlen($reference)>255)throw new DomainException('Gecontroleerde koppelingbron ontbreekt.');
    $parent=$context['parent']??NULL;$pane=$context['pane']??NULL;
    if(!is_array($parent)||!is_array($pane))throw new DomainException('Glasvak en bouwdeel ontbreken.');
    foreach(['position'=>$parent['position']??NULL,'pane'=>$pane['code']??NULL] as $code)
      if(!is_string($code)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$code))throw new DomainException('Ongeldige positiecode.');
    if(($context['building_id']??NULL)!==$mapping['native_building_id']||($context['model_revision']??NULL)!==$mapping['native_model_revision']
      ||($parent['element_id']??NULL)!==$mapping['native_element_id']||($parent['element_revision']??NULL)!==$mapping['native_element_revision']
      ||($mapping['native_parent_position']??NULL)!==$parent['position']||($pane['parent']??NULL)!==$parent['position']
      ||($mapping['pane_code']??NULL)!==$pane['code']||strtolower($pane['code'])===strtolower($parent['position'])
      ||(int)($row['id']??0)!==$mapping['legacy_position_id']||(int)($row['building_nid']??0)!==$mapping['legacy_building_nid']
      ||(int)($row['project_nid']??0)!==$mapping['legacy_project_nid']||($row['position_code']??NULL)!==$pane['code'])
      throw new DomainException('Modelcontext en expliciete bestaande glaspositie komen niet overeen.');
    $env=self::dimensions($context['envelope']??NULL,['width','depth','height']);
    $p=self::dimensions($parent,['x','y','z','width','depth','height']);
    foreach(['x'=>'width','y'=>'depth','z'=>'height'] as $axis=>$size)
      if($p[$axis]+$p[$size]>$env[$size])throw new DomainException('Bouwdeel valt buiten de omhulling.');
    $g=self::dimensions($pane,['u','v','width','height']);
    $face=$pane['face']??NULL;
    $touches=match($face){
      'front'=>$p['y']===0,'back'=>$p['y']+$p['depth']===$env['depth'],
      'left'=>$p['x']===0,'right'=>$p['x']+$p['width']===$env['width'],default=>FALSE
    };
    $span=in_array($face,['left','right'],TRUE)?$p['depth']:$p['width'];
    if(!$touches||$g['u']+$g['width']>$span||$g['v']+$g['height']>$p['height'])throw new DomainException('Glasvak valt buiten het gekoppelde gevelvlak.');
    $u=$g['u'];$w=$g['width'];$z=$p['z']+$g['v'];$h=$g['height'];
    $geometry=match($face){
      'front'=>['x'=>$p['x']+$u,'y'=>0,'z'=>$z,'width'=>$w,'depth'=>0,'height'=>$h],
      'back'=>['x'=>$p['x']+$p['width']-$u-$w,'y'=>$env['depth'],'z'=>$z,'width'=>$w,'depth'=>0,'height'=>$h],
      'right'=>['x'=>$env['width'],'y'=>$p['y']+$u,'z'=>$z,'width'=>0,'depth'=>$w,'height'=>$h],
      'left'=>['x'=>0,'y'=>$p['y']+$p['depth']-$u-$w,'z'=>$z,'width'=>0,'depth'=>$w,'height'=>$h],
    };
    $given=$context['geometry']??NULL;
    if(!is_array($given))throw new DomainException('Geometrie ontbreekt.');
    foreach($geometry as $k=>$v)if(($given[$k]??NULL)!==$v)throw new DomainException('Geometrie komt niet overeen met het glasvak.');
    return [
      'status'=>'requires_expert_review','approval_allowed'=>FALSE,'measurement_verified'=>FALSE,
      'native_building_id'=>$mapping['native_building_id'],'model_revision'=>$mapping['native_model_revision'],
      'native_element_id'=>$mapping['native_element_id'],'native_element_revision'=>$mapping['native_element_revision'],
      'legacy_position_id'=>$mapping['legacy_position_id'],'pane_code'=>$pane['code'],'parent_position'=>$parent['position'],
      'face'=>$face,'mapping_reference'=>$reference,'model_geometry'=>$geometry,'envelope'=>$env,
      'model_width_mm'=>$w,'model_height_mm'=>$h,
      'registered_order_width_mm'=>self::orderDimension($row['width_mm']??NULL),
      'registered_order_height_mm'=>self::orderDimension($row['height_mm']??NULL),
      'required_assessments'=>[
        'wind'=>['state'=>'requires_review','inputs'=>'Gebouwlocatie, terreincategorie, oriëntatie, windzones, druk/zuiging, normversie, oplegging'],
        'impact'=>['state'=>'requires_review','inputs'=>'Toepassing, bereikbare zijden, afgewerkte vloerhoogte, veiligheidsklasse en productbewijs'],
        'fall_protection'=>['state'=>'requires_review','inputs'=>'Valhoogte, vloerpeilen, balustradefunctie, bevestiging en restdraagvermogen'],
        'fire_spread'=>['state'=>'requires_review','inputs'=>'Compartimenten, openingen, overstekken, perceelcontext en onderbouwd glas-kozijnsysteem'],
        'composition'=>['state'=>'requires_review','inputs'=>'Afzonderlijke binnen- en buitenruit, tussenlagen, maatvoering en geverifieerde prestatieverklaring'],
      ],
      'recommended_composition'=>NULL,
    ];
  }

  private static function dimensions(mixed $raw,array $keys): array {
    if(!is_array($raw))throw new DomainException('Geometrie ontbreekt.');
    $out=[];
    foreach($keys as $k) {
      $v=$raw[$k]??NULL;
      if(!is_int($v)||$v<(in_array($k,['width','depth','height'],TRUE)?1:0)||$v>10000000)throw new DomainException('Ongeldige conceptmaat.');
      $out[$k]=$v;
    }
    return $out;
  }

  private static function orderDimension(mixed $raw): ?int {
    $n=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100000]]);
    return $n===FALSE?NULL:$n;
  }
}
