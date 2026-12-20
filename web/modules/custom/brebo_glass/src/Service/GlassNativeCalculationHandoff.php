<?php
declare(strict_types=1);

namespace Drupal\brebo_glass\Service;

use Drupal\brebo_calculation\Service\CalculationNormLibrary;

/**
 * Export from the actual approved glass register, for a reviewed native Office-test handoff.
 * No public route, remote database lookup, user identity mapping or native runtime dependency.
 */
final class GlassNativeCalculationHandoff {
  public function __construct(
    private readonly GlassPositionRepository $positions,
    private readonly CalculationNormLibrary $norms,
    private readonly GlassPriceResolver $prices,
  ) {}

  /** Trusted source operator supplies explicit, reviewed source-to-target identities and scope. */
  public function export(int $actor, int $draft, array $links): string {
    if ($actor < 1 || $draft < 1 || !array_is_list($links) || count($links) < 1 || count($links) > 200)
      throw new \DomainException('Ongeldige overdracht.');
    $date = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
    if ($date !== date('Y-m-d')) throw new \DomainException('Prijspeildatum wijkt af tussen de systemen.');
    $positions = [];
    foreach ($links as $link) {
      if (!is_array($link)) throw new \DomainException('Glaskoppeling ontbreekt.');
      foreach (['position_id','legacy_project_id','legacy_building_id','target_building_id','target_element_id','target_element_revision'] as $key)
        if (!is_int($link[$key] ?? NULL) || $link[$key] < 1) throw new \DomainException('Expliciete bron- en doelidentiteiten zijn verplicht.');
      $id = $link['position_id'];
      $scope = $link['scope'] ?? NULL;
      if (isset($positions[$id]) || !in_array($scope,['supply','install','supply_install'],TRUE))
        throw new \DomainException('Dubbele positie of onbekende opdrachtscope.');
      $p = $this->positions->find($id);
      if (!$p || ($p['technical_status'] ?? NULL) !== 'approved' || (int)$p['approved_at'] < 1 || (int)$p['approved_by'] < 1
        || ($p['technical_check_state']??NULL)!=='passed' || (int)($p['measurement_verified']??0)!==1 || (int)($p['wind_verified']??0)!==1
        || trim((string)$p['approval_reference']) === '' || (int)$p['project_nid'] !== $link['legacy_project_id']
        || (int)$p['building_nid'] !== $link['legacy_building_id'])
        throw new \DomainException('Positie niet technisch vrijgegeven of behoort niet tot de gekozen bron.');
      $approved = [];
      foreach (['position_code','application_type','composition','width_mm','height_mm','quantity','design_wind_pressure_kpa',
        'glass_wind_resistance_kpa','wind_utilization','wind_standard_ref','wind_calculation_ref','recommended_glass_ref'] as $key) {
        if (!array_key_exists($key,$p)) throw new \DomainException('Onvolledige technische vrijgave.');
        $approved[$key] = $p[$key];
      }
      if (!hash_equals((string)$p['approval_checksum'],hash('sha256',json_encode($approved,JSON_THROW_ON_ERROR))))
        throw new \DomainException('Technische vrijgave wijkt af van de actuele glaspositie.');
      $w = filter_var($p['width_mm'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]);
      $h = filter_var($p['height_mm'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>100000]]);
      $count = filter_var($p['quantity'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>999999]]);
      if ($w === FALSE || $h === FALSE || $count === FALSE) throw new \DomainException('Ongeldige opnamematen.');
      $areaEach = bcmul(bcdiv((string)$w,'1000',4),bcdiv((string)$h,'1000',4),8);
      $total = bcmul($areaEach,(string)$count,8);
      $recorded = self::decimal($p['area_m2']);
      if (bccomp($recorded,bcadd($total,'0.0005',3),4)!==0) throw new \DomainException('Oppervlakte komt niet overeen met de opname.');
      $product = trim(explode('—',(string)$p['recommended_glass_ref'],2)[0]);
      if ($product === '') throw new \DomainException('Exacte goedgekeurde glasproductcode ontbreekt.');
      $context=['application_type'=>(string)$p['application_type'],'glass_type'=>(string)($p['glass_type']??''),
        'composition'=>(string)$p['composition'],'width_mm'=>$w,'height_mm'=>$h,'area_m2'=>(float)$areaEach,
        'quantity'=>$count,'wind_utilization'=>(float)$p['wind_utilization']];
      $keys=[];
      if ($scope!=='install') $keys[]='material_waste_factor';
      if ($scope!=='supply') array_push($keys,'installation_hours_per_m2','handling_hours_per_piece');
      $norms=[];
      foreach ($keys as $key) {
        $norm=$this->norms->activeMatch('glass',$key,$context);
        if (!$norm || (int)($norm['id']??0)<1) throw new \DomainException('Geen actieve bronmodule-norm: '.$key);
        $value=self::decimal($norm['value']);
        if(bccomp($value,$key==='material_waste_factor'?'1':'0',4)<0||bccomp($value,'0',4)===0)
          throw new \DomainException('Ongeldige glasnorm: '.$key);
        $norms[$key]=['id'=>(int)$norm['id'],'value'=>$value];
      }
      $price=NULL;
      if ($scope!=='install') {
        $resolved=$this->prices->resolve(['recommended_glass_ref'=>$p['recommended_glass_ref'],
          'material_quantity_m2'=>(float)bcmul(bcadd($total,'0',4),$norms['material_waste_factor']['value'],4),'context'=>$context])['material'];
        if (empty($resolved['priced']) || ($resolved['article_code']??NULL)!==$product)
          throw new \DomainException('Geen passende actuele materiaalprijs in de glasmodule.');
        $price=['source_price_id'=>(int)$resolved['price_id'],'source_import_id'=>(int)$resolved['catalog_import_id'],
          'currency'=>'EUR','unit'=>$resolved['unit'],'article_code'=>$product,'supplier'=>$resolved['supplier_name'],
          'supplier_article_no'=>$resolved['supplier_article_no'],'net_price'=>self::decimal($resolved['unit_cost_decimal'])];
      }
      $positions[$id]=array_intersect_key($link,array_flip(['position_id','legacy_project_id','legacy_building_id','target_building_id','target_element_id','target_element_revision','scope']))+
        ['width_mm'=>$w,'height_mm'=>$h,'quantity'=>$count,'approved_at'=>(int)$p['approved_at'],'technical_status'=>'approved',
          'approval_reference'=>(string)$p['approval_reference'],'approval_checksum'=>(string)$p['approval_checksum'],
          'position_code'=>(string)$p['position_code'],'composition'=>(string)$p['composition'],'product_code'=>$product,
          'recorded_total_m2'=>$recorded,'norms'=>$norms,'price'=>$price];
    }
    return json_encode(['schema'=>'brebo_glass_native_calc_v1','actor'=>$actor,'draft'=>$draft,
      'price_date'=>$date,'positions'=>array_values($positions)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  }

  private static function decimal(mixed $value): string {
    $value=(string)$value;
    if (!preg_match('/^(?:0|[1-9][0-9]{0,8})(?:\.[0-9]{1,4}0*)?$/D',$value))
      throw new \DomainException('Bronwaarde kan niet exact op vier decimalen worden verwerkt.');
    return bcadd($value,'0',4);
  }
}
