<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Marketing/OfficeMarketingAvailability.php';
require_once dirname(__DIR__).'/src/Intake/OfficeNavigation.php';
use Brebo\Office\Marketing\OfficeMarketingAvailability as Marketing;
use Brebo\Office\Intake\OfficeNavigation;

$base = [
    'OFFICE_BASE_PATH' => '/office-test',
    'OFFICE_PUBLIC_HOST' => 'office-test.brebobv.nl',
    'OFFICE_VPS_TEST_ROUTER_ENABLED' => 'enabled',
    'OFFICE_TEST_CRM_ENABLED' => 'enabled',
    'OFFICE_CRM_AUTH_MODE' => 'session_only',
    'OFFICE_CRM_SESSION_MODE' => 'enabled',
    'OFFICE_LOGIN_ENABLED' => 'enabled',
    'OFFICE_CRM_LEADS_SCHEMA_VERIFIED' => 'enabled',
];
$reset = static function () use ($base): void {
    foreach ($base as $key => $value) putenv($key.'='.$value);
    putenv('OFFICE_TEST_MARKETING_ENABLED');
    putenv('OFFICE_CRM_LEADS_WRITE_ENABLED=disabled');
    putenv('OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED=disabled');
    putenv('OFFICE_INTAKE_RECEIVER_ENABLED=disabled');
};
$assert = static function (bool $result, string $reason): void {
    if (!$result) throw new RuntimeException($reason);
};
$reset();
$assert(!Marketing::enabled() && !OfficeNavigation::marketingVisible(), 'Activation must be explicit in the trusted router');
Marketing::activateForVpsTestRouter();
$assert(Marketing::enabled() && OfficeNavigation::marketingVisible(), 'Reviewed read-only release activation');
$assert(getenv('OFFICE_CRM_LEADS_WRITE_ENABLED') === 'disabled'
    && getenv('OFFICE_INTAKE_RECEIVER_ENABLED') === 'disabled'
    && !Marketing::intakeAttributionReady(), 'Read activation must not activate writes or intake');
foreach ([
    'OFFICE_BASE_PATH' => '/office',
    'OFFICE_PUBLIC_HOST' => 'office.brebobv.nl',
    'OFFICE_VPS_TEST_ROUTER_ENABLED' => 'disabled',
    'OFFICE_TEST_CRM_ENABLED' => 'disabled',
    'OFFICE_CRM_AUTH_MODE' => 'token',
    'OFFICE_CRM_SESSION_MODE' => 'disabled',
    'OFFICE_LOGIN_ENABLED' => 'disabled',
    'OFFICE_CRM_LEADS_SCHEMA_VERIFIED' => 'disabled',
    'OFFICE_TEST_MARKETING_ENABLED' => 'disabled',
] as $key => $value) {
    $reset();
    putenv($key.'='.$value);
    Marketing::activateForVpsTestRouter();
    $assert(!Marketing::enabled(), 'Activation ignored boundary '.$key);
    $assert(!OfficeNavigation::marketingVisible(), 'Navigation ignored boundary '.$key);
}
$reset();
putenv('OFFICE_TEST_MARKETING_ENABLED=disabled');
Marketing::activateForVpsTestRouter();
$assert(getenv('OFFICE_TEST_MARKETING_ENABLED') === 'disabled', 'Explicit operator disable must survive release');
$reset();
putenv('OFFICE_TEST_MARKETING_ENABLED=enabled');
putenv('OFFICE_INTAKE_LEAD_LINK_SCHEMA_VERIFIED=enabled');
$assert(Marketing::intakeAttributionReady() && !Marketing::intakeLinkReady(), 'Read-only attribution permission');
putenv('OFFICE_CRM_LEADS_WRITE_ENABLED=enabled');
$assert(Marketing::intakeLinkReady(), 'Existing write flag retained');
echo "OfficeMarketingAvailabilityTest PASS\n";
