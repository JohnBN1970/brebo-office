<?php
declare(strict_types=1);
$root=dirname(__DIR__);
$route=file_get_contents($root.'/public/index.php');
$form=file_get_contents($root.'/public/office-crm-intake-lead-link.php');
if (!is_string($route) || !is_string($form)) throw new RuntimeException('crm_intake_link_route_missing');
foreach ([
    "'/office-test/crm/aanvragen/intake-koppelen' => 'office-crm-intake-lead-link.php'"
] as $required) if (!str_contains($route,$required)) throw new RuntimeException('route_not_registered');
foreach ([
    'OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED', 'OFFICE_CRM_LEADS_WRITE_ENABLED',
    'OFFICE_CRM_AUTH_MODE', 'OFFICE_PUBLIC_HOST', 'WebsiteOfficeCrmCookieSessionProvider',
    'currentOperator()', 'requireCrmEdit()', 'intake_lead_link_csrf',
    'hash_equals', 'identity_verified', 'OfficeAuthorizedIntakeLeadLink',
    'Gecontroleerd koppelen', '303'
] as $required) if (!str_contains($form,$required)) throw new RuntimeException('link_form_missing: '.$required);
foreach (['INSERT INTO office_crm_leads','UPDATE office_crm_leads','INSERT INTO office_crm_opportunities'] as $forbidden) {
    if (str_contains($form,$forbidden)) throw new RuntimeException('link_form_mutates_crm');
}
echo "OfficeCrmIntakeLeadLinkRouteContractTest OK\n";
