<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Buildings/OfficeBagBlockLookup.php';
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDwellingRepository.php';
use Brebo\Office\Buildings\OfficeBagBlockLookup;
use Brebo\Office\Buildings\OfficeBuildingDwellingRepository;
function check(bool $ok,string $why):void {if (!$ok) throw new RuntimeException($why);}
$pid='0518100000000001';$other='0518100000000002';$uuid='11111111-2222-3333-4444-555555555555';
$pand=['id'=>$uuid,'properties'=>['identificatie'=>$pid,'aantal_verblijfsobjecten'=>2,'bouwjaar'=>1980,'status'=>'Pand in gebruik'],'geometry'=>['type'=>'Polygon','coordinates'=>[[[4.30,52.07],[4.3001,52.07],[4.3001,52.0701],[4.30,52.07]]]]];
$vbo=static fn($id,$use,$member)=>['properties'=>['identificatie'=>$id,'pand'=>[['href'=>'https://api.pdok.nl/kadaster/bag/ogc/v2/collections/pand/items/'.$member]],'gebruiksdoel'=>$use,'hoofdadres_identificatie'=>'0518200000000001','openbare_ruimte_naam'=>'Voorbeeldstraat','huisnummer'=>91,'huisletter'=>'A','toevoeging'=>'2','postcode'=>'1234AB','woonplaats_naam'=>'Test','oppervlakte'=>75,'status'=>'Verblijfsobject in gebruik']];
$features=static fn($rows)=>json_encode(['type'=>'FeatureCollection','features'=>$rows,'numberReturned'=>count($rows),'numberMatched'=>count($rows)],JSON_THROW_ON_ERROR);
$lookup=new OfficeBagBlockLookup(static function($url) use($features,$pand,$vbo,$uuid,$other) {
    check(str_starts_with($url,'https://api.pdok.nl/kadaster/bag/ogc/v2/collections/'),'Fixed provider');
    return $features(str_contains($url,'/pand/items?')?[$pand]:[$vbo('0518010000000001','woonfunctie',$uuid),$vbo('0518010000000002','winkelfunctie',$uuid),$vbo('0518010000000003','woonfunctie',$other)]);
});
$pands=$lookup->buildings(52.07,4.30);
check(isset($pands[$pid])&&$pands[$pid]['year']===1980,'Pand identity and year');
$rows=$lookup->dwellings(52.07,4.30,[$pid],$pands);
check(count($rows)===1&&$rows['0518010000000001']['number']==='91A-2'&&$rows['0518010000000001']['area']===75,'Only exact linked residential objects');
check(count(OfficeBagBlockLookup::paths($pands[$pid],OfficeBagBlockLookup::bounds(52.07,4.30)))===1,'Actual contour');
try {$lookup->dwellings(52.07,4.30,[$other],$pands);throw new LogicException('Outside selection accepted');} catch (DomainException) {}
$pands[$pid]['count']=3;
try {$lookup->dwellings(52.07,4.30,[$pid],$pands);throw new LogicException('Incomplete count accepted');} catch (RuntimeException) {}
$row=['id'=>1,'dwelling_code'=>'W1','house_number'=>'91','floor_label'=>null,'housing_type_id'=>null,'active'=>1,'entrance_label'=>null];
$rev=OfficeBuildingDwellingRepository::classificationRevision($row);
$row['entrance_label']='P1';check($rev!==OfficeBuildingDwellingRepository::classificationRevision($row),'Portiek revision');
$source=file_get_contents(dirname(__DIR__).'/public/office-buildings.php');
foreach (['import_bag_dwellings','classify_dwellings','bag_search','bagReady()','hash_equals($dwellingToken'] as $term) check(str_contains($source,$term),'Integration '.$term);
echo "OFFICE_BAG_BLOCK_LOOKUP_OK\n";
