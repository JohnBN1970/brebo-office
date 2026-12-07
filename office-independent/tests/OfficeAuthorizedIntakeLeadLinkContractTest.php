<?php
declare(strict_types=1);

$source = file_get_contents(dirname(__DIR__) . '/src/Crm/OfficeAuthorizedIntakeLeadLink.php');
if (!is_string($source)) throw new RuntimeException('authorized_link_source_missing');
foreach ([
    'WebsiteCrmOperatorContext', 'requireCrmEdit()', 'ctype_digit',
    'office_operator_accounts', 'a.active = 1', 'a.can_edit_crm = 1',
    'intake_lead_link_permission_denied', 'OfficeVerifiedIntakeLeadLink',
    '$operator->operatorId'
] as $required) {
    if (!str_contains($source, $required)) {
        throw new RuntimeException('authorized_link_contract_missing: ' . $required);
    }
}
foreach (['$_POST', '$_GET', '$_COOKIE', '$_SERVER'] as $forbidden) {
    if (str_contains($source, $forbidden)) {
        throw new RuntimeException('authorized_link_trusts_request_data');
    }
}
echo "OfficeAuthorizedIntakeLeadLinkContractTest OK\n";
