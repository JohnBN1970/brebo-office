<?php
declare(strict_types=1);

namespace Brebo\Office\Marketing;

/** Validates optional attribution from an already trusted intake envelope. No persistence. */
final class OfficeCampaignAttribution
{
    public static function fromEnvelope(array $envelope): array
    {
        $id = $envelope['campaign_id'] ?? null;
        if ($id !== null && (!is_int($id) || $id < 1)) {
            throw new \InvalidArgumentException('invalid_campaign_id');
        }
        $source = $envelope['campaign_source_code'] ?? null;
        if ($source !== null && (!is_string($source) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/D', $source))) {
            throw new \InvalidArgumentException('invalid_campaign_source_code');
        }
        $channel = $envelope['first_touch_channel'] ?? null;
        if ($channel !== null && (!is_string($channel) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $channel))) {
            throw new \InvalidArgumentException('invalid_first_touch_channel');
        }
        return ['campaign_id' => $id, 'campaign_source_code' => $source, 'first_touch_channel' => $channel];
    }
}
