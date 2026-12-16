<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingMapCards.php';
use Brebo\Office\Buildings\OfficeBuildingMapCards;
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$url=OfficeBuildingMapCards::mapUrl('52.08','4.31');
check(is_string($url) && parse_url($url, PHP_URL_HOST)==='service.pdok.nl', 'PDOK host');
parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
check($q['width']==='512' && $q['height']==='512' && $q['layers']==='Actueel_orthoHR', 'Square image');
$box=array_map('floatval',explode(',',$q['bbox']));
check(abs(($box[2]-$box[0])-($box[3]-$box[1]))<0.001, 'Square map bounds');
foreach ([[null,4],[0,0],[90,4],[52,'bad'],[INF,4]] as [$lat,$lon]) check(OfficeBuildingMapCards::mapUrl($lat,$lon)===null,'Invalid location');
$html=OfficeBuildingMapCards::render([
 ['id'=>7,'building_name'=>'<Test>','street_address'=>'A & B','postal_code'=>'1234 AB','city'=>'Teststad','latitude'=>52.08,'longitude'=>4.31,'project_count'=>2,'active_zone_count'=>0],
 ['id'=>8,'building_name'=>'Geen locatie','project_count'=>0,'active_zone_count'=>null],
]);
foreach (['&lt;Test&gt;','A &amp; B','/office-test/gebouwen?id=7','/office-test/gebouwen?id=8','Projecten: 2','Actieve zones: 0','Geen kaartlocatie beschikbaar','Niet beschikbaar','loading="lazy"','referrerpolicy="no-referrer"'] as $term) check(str_contains($html,$term),'Missing '.$term);
check(substr_count($html,'class="office-building-card"')===2 && substr_count($html,'<img ')===1,'Card and fallback counts');
$css=file_get_contents(dirname(__DIR__).'/resources/office-buildings.css');
foreach (['aspect-ratio:1/1','opacity:.72',':hover .office-building-card-image',':focus-visible .office-building-card-image','opacity:1','prefers-reduced-motion'] as $term) check(str_contains($css,$term),'CSS '.$term);
$source=file_get_contents(dirname(__DIR__).'/public/office-buildings.php');
check(str_contains($source,'SELECT id, latitude, longitude FROM office_buildings WHERE id IN ($placeholders)') && str_contains($source,'OfficeBuildingMapCards::render($buildings)'), 'Authorized list integration');
$be=OfficeBuildingMapCards::mapUrl(51.4,4.5,OfficeBuildingMapCards::sourceForPostalCode('2920'));
check(is_string($be) && parse_url($be,PHP_URL_HOST)==='geo.api.vlaanderen.be','Flemish postcode selects Flemish imagery');
parse_str((string)parse_url($be,PHP_URL_QUERY),$beQuery);
check($beQuery['layers']==='Ortho' && $beQuery['crs']==='EPSG:3857','Flemish stored coordinate map');
check(OfficeBuildingMapCards::sourceForPostalCode('1234 AB')==='nl','Dutch postcode unchanged');
check(OfficeBuildingMapCards::mapUrl(52.08,4.31,'be')===null,'Outside Flemish coverage bounds');
$beHtml=OfficeBuildingMapCards::render([['id'=>9,'building_name'=>'Belgian fixture','street_address'=>'Testlaan 10','postal_code'=>'2920','city'=>'Teststad','latitude'=>51.4,'longitude'=>4.5,'project_count'=>0,'active_zone_count'=>0]]);
check(str_contains($beHtml,'Digitaal Vlaanderen') && str_contains($beHtml,'geo.api.vlaanderen.be'),'Stored Belgian building card');
echo "OFFICE_BUILDING_MAP_CARDS_OK\n";
