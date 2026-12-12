<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingAddressSearch.php';

use Brebo\Office\Buildings\OfficeBuildingAddressSearch as Search;

$ok = static function (bool $valid, string $reason): void {
    if (!$valid) throw new RuntimeException($reason);
};

$ok(Search::source('Rodeweg 37 2920 Kalmthout België') === 'be', 'Belgian country detected');
$ok(Search::source('Rodeweg 37 2920 Kalmthout Belgie', 'nl') === 'be', 'Explicit Belgium cannot use Dutch BAG');
$ok(Search::source('Rodeweg 37 2920 Kalmthout') === 'be', 'Four-digit Belgian postcode');
$ok(Search::source('Rodeweg 37 2920 Kalmthout', 'nl') === 'nl', 'Operator can select Dutch BAG for incomplete query');
$ok(Search::source('Keizersgracht 10 1015 CJ Amsterdam') === 'nl', 'Dutch BAG default');
$ok(Search::source('Kerkstraat 12, Rotterdam', 'be') === 'be', 'Explicit country selector');
$ok(Search::source('Belgique 1000 Bruxelles') === 'be', 'French Belgium country detected');

$doc = [
    'ID' => 10001, 'Municipality' => 'Kalmthout', 'Zipcode' => '2920',
    'Thoroughfarename' => 'Rodeweg', 'Housenumber' => '37',
    'FormattedAddress' => 'Rodeweg 37, 2920 Kalmthout',
    'LocationType' => 'basisregisters_huisnummer_afgeleidVanObject',
    'Location' => [
        'Lat_WGS84' => 51.4001, 'Lon_WGS84' => 4.5002,
        'X_Lambert72' => 160000.5, 'Y_Lambert72' => 225000.25,
    ],
];
$fixture = static fn(array $docs): string => json_encode(
    ['LocationResult' => $docs],
    JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
$urls = [];
$rows = Search::flemishResults(
    'Rodeweg 37 2920 Kalmthout België',
    static function (string $url) use ($fixture, $doc, &$urls): string {
        $urls[] = $url;
        return $fixture([$doc]);
    }
);
$ok(count($rows) === 1, 'Official Belgian address accepted');
$ok($rows[0]['label'] === $doc['FormattedAddress'] && $rows[0]['source'] === 'be' && $rows[0]['bag_id'] === '', 'Belgian address has no BAG identity');
$ok($rows[0]['lat'] === 51.4001 && $rows[0]['lon'] === 4.5002, 'Belgian lat/lon kept');
$ok(count($urls) === 1 && str_starts_with($urls[0], 'https://geo.api.vlaanderen.be/geolocation/v4/Location?'), 'Only official Flemish endpoint called');
parse_str((string)parse_url($urls[0], PHP_URL_QUERY), $params);
$ok($params['q'] === 'Rodeweg 37 2920 Kalmthout' && $params['type'] === 'Housenumber' && $params['c'] === '5', 'Safe house-number query');

$map = Search::flemishMapUrl($rows[0]);
$ok(str_starts_with($map, 'https://geo.api.vlaanderen.be/OMWRGBMRVL/wms?'), 'Official orthophoto service');
parse_str((string)parse_url($map, PHP_URL_QUERY), $wms);
$ok($wms['layers'] === 'Ortho' && $wms['crs'] === 'EPSG:31370', 'Belgian WMS uses Lambert72');
$ok($wms['bbox'] === '159910.5,224948.25,160090.5,225052.25', 'Preview has correct bounding box');

$variants = [
    ['Thoroughfarename'=>'Anderstraat'],
    ['Housenumber'=>'38'],
    ['Zipcode'=>'2910'],
    ['Municipality'=>'Brasschaat'],
    ['LocationType'=>'basisregisters_straat'],
    ['Location'=>['Lat_WGS84'=>53.3,'Lon_WGS84'=>6.5,'X_Lambert72'=>160000,'Y_Lambert72'=>225000]],
    ['Location'=>['Lat_WGS84'=>51.4,'Lon_WGS84'=>4.5,'X_Lambert72'=>'bad','Y_Lambert72'=>225000]],
];
foreach ($variants as $variant) {
    $candidate = array_replace($doc, $variant);
    $found = Search::flemishResults('Rodeweg 37 2920 Kalmthout',
        static fn(string $url): string => $fixture([$candidate]));
    $ok($found === [], 'Fuzzy or invalid location rejected: '.implode(',', array_keys($variant)));
}
$badResponse = static function (string $raw): void {
    try {
        Search::flemishResults('Rodeweg 37 2920 Kalmthout', static fn($url) => $raw);
    } catch (RuntimeException | JsonException $e) { return; }
    throw new RuntimeException('Malformed geolocation response was accepted');
};
$badResponse('{}');
$badResponse('{broken');
try {
    Search::flemishMapUrl(['x'=>-1,'y'=>225000]);
    throw new RuntimeException('Invalid map coordinates accepted');
} catch (DomainException $e) {}

$source = file_get_contents(dirname(__DIR__).'/public/office-buildings.php');
$ok(str_contains($source, "OfficeBuildingAddressSearch::source("), 'Location handler routes by country');
$ok(str_contains($source, "OfficeBuildingAddressSearch::flemishResults("), 'Flemish geolocation wired');
$ok(str_contains($source, "OfficeBuildingAddressSearch::flemishMapUrl("), 'Flemish photo wired');
$ok(str_contains($source, "if (!is_int(\$selectedIndex) || !array_key_exists(\$selectedIndex, \$pdokResults)) \$selectedIndex = null;"), 'No first-result auto-selection');
$ok(str_contains($source, "'address_country' => \$addressRequestedCountry"), 'Country selection retained');
$ok(str_contains($source, "(\$location['source']??'')==='nl' && \$selectedIndex !== null"), 'BAG link is NL-only');
$ok(str_contains($source, "img-src https://service.pdok.nl https://geo.api.vlaanderen.be"), 'CSP permits Flemish orthophoto');
$ok(!str_contains($source, '$selectedIndex = 0;'), 'No implicit first map match');

$key=Search::flemishSelectionKey($rows[0]);
$ok(Search::verifyFlemishSelection('Rodeweg 37 2920 Kalmthout', $key, static fn($url)=>$fixture([$doc]))===$rows[0], 'Exact selected address reverified');
$expectFailure=static function(callable $fn):void {
    try { $fn(); } catch (RuntimeException | DomainException $e) { return; }
    throw new LogicException('Expected location write rejection');
};
$expectFailure(static fn()=>Search::verifyFlemishSelection('Rodeweg 37 2920 Kalmthout',str_repeat('0',64),static fn($url)=>$fixture([$doc])));
$expectFailure(static fn()=>Search::verifyFlemishSelection('Rodeweg 37 2920 Kalmthout',$key,static fn($url)=>$fixture([$doc,$doc])));
$changed=$doc;
$changed['Location']['Lat_WGS84']=51.4002;
$expectFailure(static fn()=>Search::verifyFlemishSelection('Rodeweg 37 2920 Kalmthout',$key,static fn($url)=>$fixture([$changed])));
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingPdokLocationRepository.php';
require_once dirname(__DIR__).'/src/Buildings/OfficeBuildingUpdateService.php';
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_buildings(id INTEGER PRIMARY KEY,active INTEGER,building_name TEXT,street_address TEXT,address_line TEXT,postal_code TEXT,city TEXT,latitude REAL,longitude REAL,bag_id TEXT UNIQUE,bag_verified_at TEXT)');
$db->exec('CREATE TABLE office_operator_accounts(id INTEGER PRIMARY KEY,active INTEGER,can_edit_crm INTEGER)');
$db->exec('CREATE TABLE office_building_register_grants(building_id INTEGER,operator_id INTEGER)');
$db->exec('CREATE TABLE office_project_buildings(building_id INTEGER,project_id INTEGER)');
$db->exec('CREATE TABLE office_project_memberships(project_id INTEGER,operator_id INTEGER,permission TEXT)');
$db->exec('CREATE TABLE office_building_audit_events(building_id INTEGER,operator_id INTEGER,event_type TEXT,context_type TEXT,context_id INTEGER,before_json TEXT,after_json TEXT)');
$db->exec("INSERT INTO office_buildings VALUES(1,1,'Fixture','Old address','Old address','1234 AB','Old town',52.1,4.2,'1234567890123456','2026-01-01'),(2,1,'Other','Other address','Other address','1000','Other town',NULL,NULL,NULL,NULL)");
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1,1),(2,1,1),(3,1,0),(4,0,1),(5,1,1)");
$db->exec("INSERT INTO office_building_register_grants VALUES(1,1),(1,3),(1,4)");
$db->exec("INSERT INTO office_project_buildings VALUES(1,10)");
$db->exec("INSERT INTO office_project_memberships VALUES(10,2,'read'),(10,5,'manage')");
putenv('OFFICE_BUILDING_BAG_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED=enabled');
$repo=new \Brebo\Office\Buildings\OfficeBuildingPdokLocationRepository($db);
$snapshot=static fn()=> $db->query('SELECT building_name,street_address,address_line,postal_code,city,latitude,longitude,bag_id,bag_verified_at FROM office_buildings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$initial=$snapshot();
$revision=$repo::revision($initial);
$write=static fn(int $actor,string $rev,?string $selection=null)=>$repo->linkFlemishVerified($actor,1,'Rodeweg 37 2920 Kalmthout',$selection??$key,$rev,static fn($url)=>$fixture([$doc]));
foreach ([2,3,4] as $actor) $expectFailure(static fn()=>$write($actor,$revision));
$expectFailure(static fn()=>$write(1,str_repeat('0',64)));
$expectFailure(static fn()=>$write(1,$revision,str_repeat('0',64)));
$ok($snapshot()===$initial,'Rejected writes leave canonical address untouched');
$db->exec("UPDATE office_buildings SET street_address='Rodeweg 37',postal_code='2920' WHERE id=2");
$expectFailure(static fn()=>$write(1,$revision));
$db->exec("UPDATE office_buildings SET street_address='Other address',postal_code='1000' WHERE id=2");
$db->exec("CREATE TRIGGER reject_audit BEFORE INSERT ON office_building_audit_events BEGIN SELECT RAISE(ABORT,'audit unavailable'); END");
$expectFailure(static fn()=>$write(1,$revision));
$ok($snapshot()===$initial,'Audit failure rolls back address change');
$db->exec('DROP TRIGGER reject_audit');
$write(1,$revision);
$saved=$snapshot();
$ok($saved['street_address']==='Rodeweg 37' && $saved['address_line']==='Rodeweg 37' && $saved['postal_code']==='2920' && $saved['city']==='Kalmthout','Canonical address persisted');
$ok(abs((float)$saved['latitude']-51.4001)<0.00000001 && abs((float)$saved['longitude']-4.5002)<0.00000001,'Coordinates persisted');
$ok($saved['bag_id']===null && $saved['bag_verified_at']===null,'Dutch BAG cleared rather than misused');
$audit=json_decode($db->query('SELECT after_json FROM office_building_audit_events')->fetchColumn(),true,32,JSON_THROW_ON_ERROR);
$ok($audit['address_verification']['source']==='digitaal_vlaanderen' && $audit['address_verification']['external_id']==='10001','Provider provenance audited');
$expectFailure(static fn()=>$write(1,$revision));
$write(5,$repo::revision($saved));
$ok((int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===2,'Project manage allowed and audited');
$update=new \Brebo\Office\Buildings\OfficeBuildingUpdateService($db);
$update->update(1,1,['building_name'=>'Fixture','street_address'=>'New manual address','postal_code'=>'2920','city'=>'Kalmthout'],$update::revision($saved));
$ok($snapshot()['latitude']===null && $snapshot()['longitude']===null,'Manual address edit invalidates stored coordinates');
foreach (['link_flemish_address','flemish_selection','Adreslocatie opslaan','Opgeslagen adreslocatie:','linkFlemishVerified','hash_equals(\'https://\'.$host'] as $term) $ok(str_contains($source,$term),'Location POST and reload contract: '.$term);
echo "OfficeBuildingAddressSearchTest OK\n";
