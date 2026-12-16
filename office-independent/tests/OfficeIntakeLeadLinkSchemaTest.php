<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Crm/OfficeIntakeLeadLinkSchema.php';

use Brebo\Office\Crm\OfficeIntakeLeadLinkSchema;

$statements = OfficeIntakeLeadLinkSchema::statements();
if (count($statements) !== 1) {
    throw new RuntimeException('unexpected_link_schema_count');
}
$sql = $statements[0];
foreach ([
    'office_intake_lead_links',
    'intake_id BIGINT UNSIGNED NOT NULL PRIMARY KEY',
    'lead_id BIGINT UNSIGNED NOT NULL',
    'verified_by VARCHAR(128) NOT NULL',
    'REFERENCES office_intake_requests(id)',
    'REFERENCES office_crm_leads(id)',
] as $required) {
    if (!str_contains($sql, $required)) {
        throw new RuntimeException('missing_verified_link_contract: ' . $required);
    }
}
foreach (['DROP TABLE', 'ALTER TABLE', 'INSERT INTO', 'UPDATE '] as $forbidden) {
    if (str_contains(strtoupper($sql), $forbidden)) {
        throw new RuntimeException('non_additive_link_schema');
    }
}
echo "OfficeIntakeLeadLinkSchemaTest OK\n";
