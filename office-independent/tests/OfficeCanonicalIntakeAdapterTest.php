<?php
declare(strict_types=1);

foreach ([
    'OfficeDisciplineCatalog.php',
    'OfficeProcessBlueprint.php',
    'OfficeIntakeProcessPlan.php',
    'OfficeCanonicalIntakeAdapter.php',
] as $file) {
    require_once dirname(__DIR__) . '/src/Intake/' . $file;
}

use Brebo\Office\Intake\OfficeCanonicalIntakeAdapter;

$mapped = OfficeCanonicalIntakeAdapter::map([
    'source' => 'website',
    'request_id' => '123e4567-e89b-12d3-a456-426614174000',
    'disciplines' => ['levering + montage', 'expertise', 'expertise'],
    'building_id' => '42',
    'relation_id' => 7,
]);
if ($mapped['source'] !== 'website'
    || $mapped['request']['request_id'] !== '123e4567-e89b-12d3-a456-426614174000'
    || $mapped['request']['disciplines'] !== ['levering_montage', 'expertise']
    || $mapped['request']['building_id'] !== '42'
    || $mapped['relation_id'] !== 7) {
    throw new RuntimeException('trusted_handoff_mapping_failed');
}
$attributed = OfficeCanonicalIntakeAdapter::map([
    'source' => 'website',
    'request_id' => 'campaign-1',
    'disciplines' => ['bouw'],
    'campaign_id' => 12,
    'campaign_source_code' => 'winter_2026',
    'first_touch_channel' => 'email',
]);
if ($attributed['marketing_attribution'] !== [
    'campaign_id' => 12,
    'campaign_source_code' => 'winter_2026',
    'first_touch_channel' => 'email',
]) {
    throw new RuntimeException('campaign_attribution_mapping_failed');
}
$unresolved = OfficeCanonicalIntakeAdapter::map([
    'source' => 'email',
    'request_id' => 'mail-2026-1',
    'disciplines' => ['advies'],
]);
if ($unresolved['request']['building_id'] !== null || $unresolved['relation_id'] !== null || $unresolved['marketing_attribution']['campaign_id'] !== null) {
    throw new RuntimeException('unverified_identity_was_inferred');
}
foreach ([
    ['source' => 'website', 'request_id' => 'bad id', 'disciplines' => ['bouw']],
    ['source' => 'website', 'request_id' => 'good-1', 'disciplines' => ['mjop']],
    ['source' => 'website', 'request_id' => 'good-1', 'disciplines' => ['bouw'], 'building_id' => 42],
    ['source' => 'website', 'request_id' => 'good-1', 'disciplines' => ['bouw'], 'relation_id' => '7'],
    ['source' => 'web site', 'request_id' => 'good-1', 'disciplines' => ['bouw']],
    ['source' => 'website', 'request_id' => 'good-1', 'disciplines' => ['bouw'], 'campaign_id' => -1],
] as $bad) {
    try {
        OfficeCanonicalIntakeAdapter::map($bad);
        throw new RuntimeException('invalid_handoff_accepted');
    } catch (InvalidArgumentException $expected) {
    }
}
require_once __DIR__ . '/fixtures/OfficeKozijnKlaarIntakeFixture.php';
$kk = officeKozijnKlaarFixture();
$envelope = ['source'=>'kozijnklaar','request_id'=>'KK-CI-1','disciplines'=>['levering_montage'],'kozijnklaar_details'=>$kk];
$brand = OfficeCanonicalIntakeAdapter::map($envelope);
if ($brand['request']['building_id'] !== null || $brand['relation_id'] !== null
    || $brand['kozijnklaar_details'] !== $kk || $brand['request']['disciplines'] !== ['levering_montage']) {
    throw new RuntimeException('kozijnklaar_mapping_failed');
}
$stored = \Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::storageJson($kk);
$decoded = json_decode($stored, true, 32, JSON_THROW_ON_ERROR);
if ($decoded['server_totals'] !== ['design_count'=>2,'quantity'=>3,'indicative_area_mm2'=>15840000]
    || $decoded['benefit_review'] !== 'not_assessed' || $decoded['benefit']['answers']['combined'] !== null) {
    throw new RuntimeException('kozijnklaar_server_total_or_answers_failed');
}
$reordered = array_reverse($kk, true);
$reordered['designs'][0] = array_reverse($kk['designs'][0], true);
$reordered['benefit']['answers'] = array_reverse($kk['benefit']['answers'], true);
if (\Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::storageJson($reordered) !== $stored) {
    throw new RuntimeException('kozijnklaar_key_order_not_canonical');
}
$max = $kk;
$max['designs'] = [];
for ($i=1; $i<=30; $i++) {
    $design = $kk['designs'][0];
    $design['id']=$i; $design['width_mm']=6000; $design['height_mm']=3500;
    $design['quantity']=100; $design['location']=str_repeat('🪟', 60);
    $max['designs'][]=$design;
}
$max['notes']=str_repeat('🪟',500);
$maxJson=\Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::storageJson($max);
$maxDecoded=json_decode($maxJson,true,32,JSON_THROW_ON_ERROR);
if ($maxDecoded['server_totals'] !== ['design_count'=>30,'quantity'=>3000,'indicative_area_mm2'=>63000000000]
    || strlen($maxJson) > \Brebo\Office\Intake\OfficeKozijnKlaarIntakeDetails::MAX_DETAIL_BYTES) {
    throw new RuntimeException('kozijnklaar_max_payload_failed');
}
$rejects = [];
foreach ([
    ['width_mm',399],['height_mm',3501],['quantity','2'],['quantity',101],
    ['layout','panel'],['color','other'],['material','other'],['location',str_repeat('x',61)],
    ['location',"a\0b"],['unit_price',1],['area',6.82],['discount_percent',5]
] as [$key,$value]) {
    $bad=$envelope; $bad['kozijnklaar_details']['designs'][0][$key]=$value; $rejects[]=$bad;
}
$bad=$envelope; $bad['kozijnklaar_details']['designs'][1]['id']=1; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['designs']=[]; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']=$max; $bad['kozijnklaar_details']['designs'][]=$kk['designs'][0]; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['benefit']['answers']['clear']='always'; $rejects[]=$bad;
$bad=$envelope; unset($bad['kozijnklaar_details']['benefit']['answers']['clear']); $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['benefit']['discount_percent']=99; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['version']='unknown'; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['benefit']['version']='unknown'; $rejects[]=$bad;
$bad=$envelope; $bad['kozijnklaar_details']['notes']=str_repeat('x',501); $rejects[]=$bad;
$bad=$envelope; $bad['source']='website'; $rejects[]=$bad;
$bad=$envelope; $bad['relation_id']=7; $rejects[]=$bad;
$bad=$envelope; $bad['building_id']='42'; $rejects[]=$bad;
$bad=$envelope; $bad['disciplines']=['bouw']; $rejects[]=$bad;
$bad=$envelope; unset($bad['kozijnklaar_details']); $rejects[]=$bad;
foreach ($rejects as $bad) {
    try {
        OfficeCanonicalIntakeAdapter::map($bad);
        throw new RuntimeException('unsafe_kozijnklaar_envelope_accepted');
    } catch (InvalidArgumentException $expected) {
    }
}
echo "OfficeKozijnKlaarIntakeDetails OK (".count($rejects)." rejected payloads; 30 designs and exact totals)\n";
echo "OfficeCanonicalIntakeAdapterTest OK\n";
