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

// Workbenches are an overview card, not a local dossier tab. Exercise the real read ACL and schema gate.
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingWorkbenches.php';
$workbenchClass=\Brebo\Office\Buildings\OfficeBuildingWorkbenches::class;
$navStart=strpos($source,'echo \'<nav class="office-dossier-nav office-building-tabs"');
$navEnd=strpos($source,"echo '</nav>';", $navStart);
check($navStart!==false&&$navEnd!==false&&!str_contains(substr($source,$navStart,$navEnd-$navStart),'/office-test/onderhoud'),'No specialist launch in building tabs');
$projectCard=strpos($source,'<section id="projecten">');
$workbenchCard=strpos($source,'OfficeBuildingWorkbenches::render($workbenches)');
check($projectCard!==false&&$workbenchCard!==false&&$workbenchCard>$projectCard,'Workbench card follows project card');
check(str_contains($source,"if (\$activeTab==='overzicht') {\n    require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingWorkbenches.php';"),'Workbench card only on overview');
check(\Brebo\Office\Buildings\OfficeBuildingDossierTabs::select($tabs,['tab'=>'werkbanken'])==='overzicht','Workbench is not a dossier tab');
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,active INTEGER)');
$db->exec('CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_projects(id INTEGER PRIMARY KEY)');
$db->exec('CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER)');
$db->exec('CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)');
$db->exec('CREATE TABLE office_building_register_grants(building_id INTEGER,operator_id INTEGER)');
$db->exec("INSERT INTO office_buildings VALUES(7,'CI gebouw','','','',1),(8,'CI ander gebouw','','','',1),(9,'CI inactief','','','',0)");
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,0),(3,0,1),(4,1,0)");
$db->exec('INSERT INTO office_projects VALUES(10),(20)');
$db->exec('INSERT INTO office_project_buildings VALUES(10,7),(20,8),(10,9)');
$db->exec("INSERT INTO office_project_memberships VALUES(10,1,'manage'),(10,2,'read'),(10,3,'manage')");
$db->exec('INSERT INTO office_building_register_grants VALUES(7,4)');
$flags=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'=>'enabled'];
foreach($flags as $key=>$value)putenv($key.'='.$value);
check($workbenchClass::forBuilding($db,1,7)===[],'Unready maintenance schema cannot advertise a launch');
foreach(\Brebo\Office\Maintenance\OfficeMaintenanceSchema::statements('sqlite') as $sql)$db->exec($sql);
foreach([1,2,4] as $actor){
    $workbenches=$workbenchClass::forBuilding($db,$actor,7);
    check(count($workbenches)===1&&$workbenches[0]['url']==='/office-test/onderhoud?building_id=7','Real authorized building launch');
    $card=$workbenchClass::render($workbenches);
    foreach(['<section id="werkbanken"','Werkbanken bij dit gebouw','MJOP','href="/office-test/onderhoud?building_id=7"','target="_blank" rel="noopener"'] as $term)check(str_contains($card,$term),'Workbench block '.$term);
    check(substr_count($card,'href=')===1&&!str_contains($card,'<nav'),'Single launch in block, not tabs');
}
foreach([[1,8],[1,9],[3,7],[0,7],[1,0]] as [$actor,$building])check($workbenchClass::forBuilding($db,$actor,$building)===[],'No launch for inaccessible or invalid building');
check(!str_contains($workbenchClass::render([]),'href=')&&str_contains($workbenchClass::render(null),'tijdelijk niet beschikbaar'),'Safe empty and unavailable states');
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED=disabled');
check($workbenchClass::forBuilding($db,4,7)===[],'Register-only ACL gate retained');
putenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED=disabled');
check($workbenchClass::forBuilding($db,1,7)===[],'Native schema flag gate retained');
putenv('OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_BASE_PATH=/');
check($workbenchClass::forBuilding($db,1,7)===[],'Office-test boundary retained');
echo "OFFICE_BUILDING_WORKBENCH_BLOCK_OK\n";

echo "OFFICE_BUILDING_HEADER_MAP_OK\n";
