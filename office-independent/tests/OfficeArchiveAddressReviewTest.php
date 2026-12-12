<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeArchiveAddressReview.php';
use Brebo\Office\Documents\OfficeArchiveAddressReview as Review;
use Brebo\Office\Buildings\OfficePdokAddressLookup;
$checks=0;
function check(bool $ok,string $label): void {global $checks;++$checks;if(!$ok)throw new RuntimeException($label);}
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER);
CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,building_name TEXT,street_address TEXT,postal_code TEXT,city TEXT,bag_id TEXT,active INTEGER);
CREATE TABLE office_projects(id INTEGER PRIMARY KEY);
CREATE TABLE office_project_buildings(project_id INTEGER,building_id INTEGER);
CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT);
CREATE TABLE office_building_register_grants(building_id INTEGER,operator_id INTEGER);
INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1),(9,0,1);
INSERT INTO office_buildings VALUES
(1,'Zichtbaar','Teststraat 10','1234 AB','Teststad','0123456789012345',1),
(2,'Onbevoegd','Teststraat 10','1234 AB','Teststad','0123456789012345',1),
(3,'Projectlid','Teststraat 10','1234 AB','Teststad',NULL,1),
(4,'Afwijking','Andere straat 2','1234 AB','Teststad','0123456789012345',1),
(5,'Belgisch','Voorbeeldstraat 37','2920','Testgemeente',NULL,1),
(6,'Inactief','Teststraat 10','1234 AB','Teststad','0123456789012345',0);
INSERT INTO office_building_register_grants VALUES(1,7),(2,8),(4,7),(5,7),(6,7);
INSERT INTO office_projects VALUES(10);
INSERT INTO office_project_buildings VALUES(10,3);
INSERT INTO office_project_memberships VALUES(10,7,'read');");
putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED=enabled');
$doc=['bron'=>'BAG','type'=>'adres','nummeraanduiding_id'=>'0123456789012345','straatnaam'=>'Teststraat',
    'huis_nlt'=>'10','postcode'=>'1234AB','woonplaatsnaam'=>'Teststad','centroide_ll'=>'POINT(4.5 52.1)'];
$requests=[];
$lookup=new OfficePdokAddressLookup(static function($url)use(&$requests,$doc){
    $requests[]=$url;
    check(str_starts_with($url,'https://api.pdok.nl/'),'fixed official host');
    return json_encode(['response'=>['numFound'=>1,'docs'=>[$doc]]]);
});
$review=new Review($db,$lookup);
$r=$review->review(7,['value'=>'Teststraat 10 / 1234 AB Teststad']);
check($r['state']==='official_address_verified','exact verified address');
check(count($requests)===2,'search and verify');
check(array_column($r['matches'],'id')===['1','3','4'],'only visible active matches');
check(array_column($r['matches'],'basis')===['same_bag_address','same_address_components','address_conflict'],'distinguish identity conflict');
check($r['building_identity_confirmed']===false&&$r['canonical_records_created']===false,'no creation or confirmation');
check($review->review(8,['value'=>'Teststraat 10, 1234 AB Teststad'])['matches'][0]['id']==='2','scope isolation');
$before=count($requests);
foreach (['Teststraat','Teststraat 1-10, 1234 AB Teststad','https://bad.example/test','Teststraat 10 1234 AB Teststad / Anderelaan 2','Teststraat 10 1234 AB Teststad België','Teststraat 10 1234 Teststad Nederland'] as $bad)
    check($review->review(7,['value'=>$bad])['state']==='manual_address_review','reject incomplete/ambiguous '.$bad);
check(count($requests)===$before,'no external request for rejected source');
try {$review->review(9,['value'=>'Teststraat 10 1234 AB Teststad']);throw new LogicException('inactive accepted');}
catch (DomainException $e){check($e->getMessage()==='address_review_forbidden','inactive denied');}
$fuzzy=array_replace($doc,['huis_nlt'=>'11']);
$r=(new Review($db,new OfficePdokAddressLookup(static fn($url)=>json_encode(['response'=>['numFound'=>1,'docs'=>[$fuzzy]]]))))->review(7,['value'=>'Teststraat 10 1234 AB Teststad']);
check($r['state']==='official_address_not_unique','fuzzy result rejected');
$changedRequests=0;
$changed=new OfficePdokAddressLookup(static function($url)use($doc,$fuzzy,&$changedRequests){return json_encode(['response'=>['numFound'=>1,'docs'=>[++$changedRequests===1?$doc:$fuzzy]]]);});
check((new Review($db,$changed))->review(7,['value'=>'Teststraat 10 1234 AB Teststad'])['state']==='official_address_changed','changed detail rejected');
$be=['ID'=>10001,'Municipality'=>'Testgemeente','Zipcode'=>'2920','Thoroughfarename'=>'Voorbeeldstraat','Housenumber'=>'37',
    'FormattedAddress'=>'Voorbeeldstraat 37, 2920 Testgemeente','LocationType'=>'basisregisters_huisnummer_afgeleidVanObject',
    'Location'=>['Lat_WGS84'=>51.4,'Lon_WGS84'=>4.5,'X_Lambert72'=>160000,'Y_Lambert72'=>225000]];
$beCalls=0;
$r=(new Review($db,$lookup,static function($url)use($be,&$beCalls){++$beCalls;check(str_starts_with($url,'https://geo.api.vlaanderen.be/'),'fixed Flemish host');return json_encode(['LocationResult'=>[$be]]);}))->review(7,['value'=>'Voorbeeldstraat 37 / 2920 Testgemeente België']);
check($r['state']==='official_address_verified'&&$r['address']['source']==='be'&&$r['address']['bag_id']===null,'Flemish address no BAG');
check($beCalls===2&&array_column($r['matches'],'id')===['5'],'Flemish exact visible match');
check((int)$db->query('SELECT COUNT(*) FROM office_buildings')->fetchColumn()===6,'read only');
$r=$review->review(7,['value'=>'Teststraat 10 1234 AB Teststad']);
$fingerprint=Review::fingerprint($r);
$existing=Review::decision('existing_candidate','1','Zelfde werkgebouw',$fingerprint,$r);
check($existing['building_id']==='1'&&$existing['match_basis']==='same_bag_address','explicit existing candidate');
$reject=static function(callable $fn,string $code):void {
    try {$fn();}catch(DomainException $e){check($e->getMessage()===$code,$code);return;}
    throw new RuntimeException('Expected '.$code);
};
$reject(fn()=>Review::decision('existing_candidate','2','',$fingerprint,$r),'address_decision_candidate_unavailable');
$reject(fn()=>Review::decision('existing_candidate','4','',$fingerprint,$r),'address_decision_conflict');
$reject(fn()=>Review::decision('new_candidate',null,'Nieuwe locatie',$fingerprint,$r),'address_decision_existing_or_unresolved');
$reject(fn()=>Review::decision('existing_candidate','1','',str_repeat('0',64),$r),'address_decision_reverify_required');
$reject(fn()=>Review::decision('manual_review',null,'',null,null),'address_decision_invalid');
check(Review::decision('manual_review',null,'Nader onderzoeken',null,null)['official_address']===null,'manual does not need external lookup');
$db->exec('DELETE FROM office_building_register_grants WHERE operator_id=7; DELETE FROM office_project_memberships WHERE operator_id=7;');
$empty=$review->review(7,['value'=>'Teststraat 10 1234 AB Teststad']);
check($empty['matches']===[],'revoked access means no visible matches');
$reject(fn()=>Review::decision('existing_candidate','1','',$fingerprint,$empty),'address_decision_reverify_required');
$new=Review::decision('new_candidate',null,'Nog geen toegankelijke match',Review::fingerprint($empty),$empty);
check($new['building_id']===null&&$new['official_address']['bag_id']===$doc['nummeraanduiding_id'],'new proposal, not creation');
check((int)$db->query('SELECT COUNT(*) FROM office_buildings')->fetchColumn()===6,'decision does not change canonical data');
echo "OFFICE_ARCHIVE_ADDRESS_REVIEW_PASS checks=$checks\n";
