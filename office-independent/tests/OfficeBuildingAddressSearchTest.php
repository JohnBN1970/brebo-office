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
$ok($rows[0]['label'] === $doc['FormattedAddress'] && $rows[0]['source'] === 'be' && $rows[0]['bag_id'] === '', 'Belgian address is preview only');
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

echo "OfficeBuildingAddressSearchTest OK\n";
