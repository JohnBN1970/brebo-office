<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/src/Crm/OfficeIntakeLeadAttribution.php');
if (!is_string($source)) {
    throw new RuntimeException('crm_attribution_source_missing');
}
foreach ([
    'office_intake_attribution',
    'WHERE request_id = ?',
    'invalid_intake_id',
    'campaign_source_code',
    'first_touch_channel',
] as $required) {
    if (!str_contains($source, $required)) {
        throw new RuntimeException('crm_attribution_contract_missing: ' . $required);
    }
}
foreach (['INSERT INTO office_crm_leads', 'UPDATE office_crm_leads', 'INSERT INTO office_crm_opportunities'] as $forbidden) {
    if (str_contains($source, $forbidden)) {
        throw new RuntimeException('crm_attribution_must_be_read_only');
    }
}
echo "OfficeIntakeLeadAttributionContractTest OK\n";
