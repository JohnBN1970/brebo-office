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
$zones=[['id'=>9,'revision'=>3,'zone_name'=>'<Werk>','latitude'=>52.08,'longitude'=>4.31,'radius_metres'=>25]];
$html=OfficeBuildingHeaderMap::render(7,$p,$zones,'token');
foreach (['id="gebouwkaart"','data-map-overlay','data-zone-lat','cx="400"','cy="250"','&lt;Werk&gt;','data-zone-preview','create_map_zone','id=7','Zone opslaan'] as $s) check(str_contains($html,$s),$s);
check(str_contains($html,'data-zone-preview visibility="hidden"'),'draft hidden on initial render');
check(str_contains($html,'type="reset">Annuleren'),'cancel available');
check(!str_contains(OfficeBuildingHeaderMap::render(7,$p,$zones,''),'data-zone-preview'),'read-only has no draft');
check(!str_contains(OfficeBuildingHeaderMap::render(7,$p,$zones,''),'create_map_zone'),'read only');
$js=file_get_contents(dirname(__DIR__).'/resources/office-building-header-map.js');
foreach (['let drafting = false','form && draft && drafting',"addEventListener('reset'",'drafting = true; redraw();'] as $term) check(str_contains($js,$term),'Draft lifecycle '.$term);
check(str_contains(OfficeBuildingHeaderMap::render(7,null,null,''),'Koppel eerst het adres'),'fallback');
$source=file_get_contents(dirname(__DIR__).'/public/office-buildings.php');
foreach (['OFFICE_TEST_ZONE_WRITE_ENABLED','OFFICE_TEST_PROJECT_MAP_COORDINATES_VERIFIED','building-zone-create:','hash_equals($headerZoneToken','OfficeBuildingHeaderMap::render'] as $s) {
    check(str_contains($source,$s),$s);
}
check(strpos($source,"==='create_map_zone'") < strpos($source,"// PDOK persistence readiness"),'POST before render');
$css=file_get_contents(dirname(__DIR__).'/resources/office-buildings.css');
check(str_contains($source,'class="office-building-dossier"')&&str_contains($source,'class="office-building-dossier-grid'),'Dossier layout');
check(str_contains($css,'main.office-building-dossier{width:100%;max-width:none')&&str_contains($css,'grid-template-columns:repeat(2,minmax(0,1fr))'),'Full width and two columns');
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingDossierTabs.php';
$tabs=['overzicht'=>'Overzicht','woningen'=>'Woningen','opnames'=>'Opnames','locatie'=>'Locatie'];
foreach ([[[],'overzicht'],[['tab'=>'woningen'],'woningen'],[['tab'=>'historie'],'overzicht'],[['tab'=>['woningen']],'overzicht'],[['opname_id'=>'1'],'opnames'],[['pdok_q'=>'test'],'locatie']] as [$query,$expected]) {
    check(\Brebo\Office\Buildings\OfficeBuildingDossierTabs::select($tabs,$query)===$expected,'Tab selection');
}
foreach (["\$activeTab==='woningen'","\$activeTab==='opnames'","\$activeTab==='locatie'",'&tab=woningen#woning-','aria-current="page"'] as $term) check(str_contains($source,$term),'Tab integration '.$term);
$edit=OfficeBuildingHeaderMap::render(7,$p,$zones,'token','9');
foreach (['data-zone-edit','update_map_zone','remove_map_zone','zone_revision','Zone aanpassen','Zone definitief deactiveren'] as $term) check(str_contains($edit,$term),'Edit/remove '.$term);
check(!str_contains($edit,'class="office-building-map-zone"'),'selected saved circle not duplicated during edit');
check(!str_contains(OfficeBuildingHeaderMap::render(7,$p,$zones,'','9'),'remove_map_zone'),'read-only no mutation');
check(!str_contains(OfficeBuildingHeaderMap::render(7,$p,$zones,'token','99'),'data-zone-edit'),'foreign edit ignored');
$be=OfficeBuildingHeaderMap::location(51.4,4.5,'be');
check(is_array($be)&&parse_url(OfficeBuildingHeaderMap::mapUrl($be),PHP_URL_HOST)==='geo.api.vlaanderen.be','Flemish dossier image');
$beHtml=OfficeBuildingHeaderMap::render(9,$be,[],'token');
foreach (['data-country="be"','Bron: Digitaal Vlaanderen','min="50.55"','min="2.45"','Zone opslaan'] as $term) check(str_contains($beHtml,$term),'Flemish map: '.$term);
check(str_contains($js,"map.dataset.country === 'be'"),'Flemish zone map bounds selected');
echo "OFFICE_BUILDING_HEADER_MAP_OK\n";
