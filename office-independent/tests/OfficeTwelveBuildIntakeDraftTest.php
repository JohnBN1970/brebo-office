<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Integrations/TwelveBuild/OfficeTwelveBuildIntakeDraft.php';
foreach (['OfficeDisciplineCatalog.php', 'OfficeProcessBlueprint.php', 'OfficeIntakeProcessPlan.php', 'OfficeCanonicalIntakeAdapter.php'] as $file) {
    require_once dirname(__DIR__).'/src/Intake/'.$file;
}

use Brebo\Office\Integrations\TwelveBuild\OfficeTwelveBuildIntakeDraft;
use Brebo\Office\Intake\OfficeCanonicalIntakeAdapter;

$expect = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$reject = static function (callable $call, string $message): void {
    try { $call(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
};
$invitation = [
    'external_id' => '000A', 'title' => 'Fictieve aanbesteding <script>tekst</script>',
    'source' => 'website', 'request_id' => 'spoofed', 'status' => 'imported',
    'relation_id' => 71, 'building_id' => '82', 'lead_id' => 93, 'disciplines' => ['bouw'],
    'campaign_id' => 44, 'campaign_source_code' => 'not-inferred', 'first_touch_channel' => 'search',
    'credentials' => 'do-not-copy-fixture', 'raw_payload' => ['private' => 'not-copied'],
];
$draft = OfficeTwelveBuildIntakeDraft::fromMappedInvitation($invitation);
$expect($draft['provider'] === '12build' && $draft['source'] === 'twelvebuild', 'Canonical source/provider mismatch.');
$expect($draft['external_id'] === '000A' && $draft['source_key'] === '12build:000A', 'Exact upstream identity was not preserved.');
$expect($draft['request_id'] === 'twelvebuild:c6bdd4c0fa96c52f47666c684f22215b55b18d952bb8bff8156e35a140fde6b5', 'Version-one durable identity changed.');
$expect(strlen($draft['request_id']) <= 80, 'Request identity exceeds the canonical intake contract.');
$expect($draft['status'] === 'review_required' && $draft['discipline_review_required'] === true && $draft['identity_review_required'] === true, 'Draft bypasses required manual review.');
$expect($draft['envelope'] === null && $draft['manual_disciplines'] === [], 'Remote discipline reached canonical intake without manual classification.');
$expect($draft['title'] === $invitation['title'], 'Mapper silently changed source title.');
$expect(!str_contains(json_encode($draft, JSON_THROW_ON_ERROR), 'do-not-copy-fixture')
    && array_intersect(['lead_id', 'building_id', 'relation_id', 'raw_payload'], array_keys($draft)) === [], 'Unapproved remote fields leaked into the draft.');

$classified = OfficeTwelveBuildIntakeDraft::fromMappedInvitation($invitation, ['levering + montage', 'expertise', 'expertise']);
$expect($classified['discipline_review_required'] === false && $classified['manual_disciplines'] === ['levering_montage', 'expertise'], 'Explicit classification did not use the canonical discipline catalog.');
$expect($classified['status'] === 'review_required' && $classified['identity_review_required'] === true, 'Classification became an identity approval/import.');
$mapped = OfficeCanonicalIntakeAdapter::map($classified['envelope']);
$expect($mapped['source'] === 'twelvebuild' && $mapped['request']['request_id'] === $draft['request_id'], 'Draft envelope does not fit the real canonical adapter.');
$expect($mapped['relation_id'] === null && $mapped['request']['building_id'] === null, 'Remote IDs became verified local identities.');
$expect($mapped['marketing_attribution'] === ['campaign_id' => null, 'campaign_source_code' => null, 'first_touch_channel' => null], 'Remote source text became campaign attribution.');

$renamed = $invitation;
$renamed['title'] = 'Gewijzigde titel';
$expect(OfficeTwelveBuildIntakeDraft::fromMappedInvitation($renamed, ['advies'])['request_id'] === $draft['request_id'], 'Retry identity depends on title or manual classification.');
foreach (['000a', '00A', 'A', str_repeat('A', 128)] as $id) {
    $other = OfficeTwelveBuildIntakeDraft::fromMappedInvitation(['external_id' => $id, 'title' => 'Fictieve aanvraag']);
    $expect($other['external_id'] === $id && $other['request_id'] !== $draft['request_id'] && strlen($other['request_id']) === 76, 'Distinct valid external identity was normalized/collapsed.');
}
$zero = OfficeTwelveBuildIntakeDraft::fromMappedInvitation(['external_id' => '0', 'title' => '0']);
$expect($zero['external_id'] === '0' && $zero['title'] === '0', 'Valid string zero was treated as missing.');
foreach ([null, 123, '', ' A', 'A ', 'A/B', '../id', 'a:b', "A\n", 'é', str_repeat('a', 129)] as $id) {
    $reject(static fn() => OfficeTwelveBuildIntakeDraft::fromMappedInvitation(['external_id' => $id, 'title' => 'Fictief']), 'Unsafe or ambiguous upstream identity accepted.');
}
foreach ([null, 42, '', '  ', "x\x00", "x\n", "\xc3\x28", str_repeat('a', 256)] as $title) {
    $reject(static fn() => OfficeTwelveBuildIntakeDraft::fromMappedInvitation(['external_id' => 'valid', 'title' => $title]), 'Invalid normalized title accepted.');
}
foreach ([['mjop'], ['marketing'], ['finance'], [42], ['unknown']] as $disciplines) {
    $reject(static fn() => OfficeTwelveBuildIntakeDraft::fromMappedInvitation($invitation, $disciplines), 'Unsupported/inactive discipline accepted.');
}
$reject(static fn() => OfficeCanonicalIntakeAdapter::map([
    'source' => '12build', 'request_id' => 'original-id', 'disciplines' => ['bouw'],
]), 'Canonical source validation was widened for the numeric legacy alias.');
echo 'office_twelvebuild_intake_draft=PASS'.PHP_EOL;
