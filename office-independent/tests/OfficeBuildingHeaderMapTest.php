<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingMapCards.php';
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingHeaderMap.php';
use Brebo\Office\Buildings\OfficeBuildingHeaderMap;
function check(bool $ok,string $why):void {if (!$ok) throw new RuntimeException($why);}
$p=OfficeBuildingHeaderMap::location(52.08,4.31);
check(is_array($p),'valid location');
check(OfficeBuildingHeaderMap::location(null,4)===null,'missing location');
parse_str((string)parse_url(OfficeBuildingHeaderMap::mapUrl($p),PHP_URL_QUERY),$q);
check($q['width']==='800'&&$q['height']==='500','image aspect');
$zones=[['zone_name'=>'<Werk>','latitude'=>52.08,'longitude'=>4.31,'radius_metres'=>25]];
$html=OfficeBuildingHeaderMap::render(7,$p,$zones,'token');
foreach (['id="gebouwkaart"','data-map-overlay','data-zone-lat','cx="400"','cy="250"','&lt;Werk&gt;','data-zone-preview','create_map_zone','id=7','Zone opslaan'] as $s) check(str_contains($html,$s),$s);
check(!str_contains(OfficeBuildingHeaderMap::render(7,$p,$zones,''),'create_map_zone'),'read only');
check(str_contains(OfficeBuildingHeaderMap::render(7,null,null,''),'Koppel eerst het BAG-adres'),'fallback');
$source=file_get_contents(dirname(__DIR__).'/public/office-buildings.php');
foreach (['OFFICE_TEST_ZONE_WRITE_ENABLED','OFFICE_TEST_PROJECT_MAP_COORDINATES_VERIFIED','building-zone-create:','hash_equals($headerZoneToken','OfficeBuildingHeaderMap::render'] as $s) {
    check(str_contains($source,$s),$s);
}
check(strpos($source,"==='create_map_zone'") < strpos($source,"// PDOK persistence readiness"),'POST before render');
$css=file_get_contents(dirname(__DIR__).'/resources/office-buildings.css');
check(str_contains($source,'class="office-building-dossier"')&&str_contains($source,'class="office-building-dossier-grid"'),'Dossier layout');
check(str_contains($css,'main.office-building-dossier{width:100%;max-width:none')&&str_contains($css,'grid-template-columns:repeat(2,minmax(0,1fr))'),'Full width and two columns');
echo "OFFICE_BUILDING_HEADER_MAP_OK\n";
