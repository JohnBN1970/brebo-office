<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeSchema.php';

use Brebo\Office\Intake\OfficeCanonicalIntakeSchema;

$statements = OfficeCanonicalIntakeSchema::statements();
$schema = implode("\n", $statements);
foreach ([
    'CREATE TABLE IF NOT EXISTS office_intake_attribution',
    'request_id BIGINT UNSIGNED NOT NULL PRIMARY KEY',
    'campaign_id BIGINT UNSIGNED NULL',
    'campaign_source_code VARCHAR(64) NULL',
    'first_touch_channel VARCHAR(32) NULL',
    'fk_intake_attribution_request',
] as $required) {
    if (!str_contains($schema, $required)) {
        throw new RuntimeException('missing_attribution_schema_contract: ' . $required);
    }
}
$adapter = file_get_contents(dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeAdapter.php');
$repository = file_get_contents(dirname(__DIR__) . '/src/Intake/OfficeCanonicalIntakeRepository.php');
if ($adapter === false || $repository === false) {
    throw new RuntimeException('intake_source_unavailable');
}
if (!str_contains($adapter, "\$mapped['marketing_attribution']")
    || !str_contains($repository, 'intake_retry_attribution_conflict')
    || !str_contains($repository, 'FROM office_intake_attribution WHERE request_id = ? FOR UPDATE')
    || !str_contains($repository, 'ON DUPLICATE KEY UPDATE request_id = request_id')) {
    throw new RuntimeException('attribution_persistence_contract_incomplete');
}
echo "OfficeCanonicalIntakeAttributionContractTest OK\n";
