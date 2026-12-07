<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/src/Crm/OfficeVerifiedIntakeLeadLink.php');
if (!is_string($source)) {
    throw new RuntimeException('verified_link_source_missing');
}
foreach ([
    'identityVerified',
    'verified_intake_lead_link_required',
    'intake_not_found',
    'active_lead_not_found',
    'intake_lead_relation_conflict',
    'intake_already_linked_to_different_lead',
    'FOR UPDATE',
    'beginTransaction()',
    'rollBack()',
    'office_intake_lead_links',
] as $required) {
    if (!str_contains($source, $required)) {
        throw new RuntimeException('verified_link_contract_missing: ' . $required);
    }
}
foreach (['INSERT INTO office_crm_leads', 'INSERT INTO office_crm_opportunities'] as $forbidden) {
    if (str_contains($source, $forbidden)) {
        throw new RuntimeException('verified_link_creates_crm_record');
    }
}
echo "OfficeVerifiedIntakeLeadLinkContractTest OK\n";
