<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Marketing/OfficeCampaignAttribution.php';

use Brebo\Office\Marketing\OfficeCampaignAttribution;

$actual = OfficeCampaignAttribution::fromEnvelope([
    'campaign_id' => 42,
    'campaign_source_code' => 'winter_2026-A',
    'first_touch_channel' => 'website',
]);
if ($actual !== [
    'campaign_id' => 42,
    'campaign_source_code' => 'winter_2026-A',
    'first_touch_channel' => 'website',
]) {
    throw new RuntimeException('attribution_mapping_failed');
}
if (OfficeCampaignAttribution::fromEnvelope([]) !== [
    'campaign_id' => null,
    'campaign_source_code' => null,
    'first_touch_channel' => null,
]) {
    throw new RuntimeException('missing_attribution_must_remain_null');
}
foreach ([
    ['campaign_id' => '42'],
    ['campaign_id' => 0],
    ['campaign_id' => -1],
    ['campaign_source_code' => 'bad code'],
    ['campaign_source_code' => ''],
    ['campaign_source_code' => str_repeat('a', 65)],
    ['first_touch_channel' => 'Website'],
    ['first_touch_channel' => 'social media'],
] as $invalid) {
    $rejected = false;
    try {
        OfficeCampaignAttribution::fromEnvelope($invalid);
    } catch (InvalidArgumentException $expected) {
        $rejected = true;
    }
    if (!$rejected) {
        throw new RuntimeException('invalid_attribution_accepted');
    }
}
echo "OfficeCampaignAttributionTest OK\n";
