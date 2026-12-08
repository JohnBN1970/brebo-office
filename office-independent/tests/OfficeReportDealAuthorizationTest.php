<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportDealAuthorization;

require_once __DIR__.'/../src/Documents/OfficeReportDealAuthorization.php';

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);

$db->exec("CREATE TABLE office_operator_accounts (
id INTEGER PRIMARY KEY, active INTEGER, can_edit_crm INTEGER)");

$db->exec("CREATE TABLE office_crm_opportunities (
id INTEGER PRIMARY KEY, stage TEXT, status TEXT)");

$db->exec("INSERT INTO office_operator_accounts VALUES
(7,1,1),(8,1,0),(9,0,1)");

$db->exec("INSERT INTO office_crm_opportunities VALUES
(1,'proposal','open'),(2,'won','closed'),(3,'lost','closed')");

putenv('OFFICE_TEST_CRM_ENABLED=enabled');
putenv('OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_AUTH_MODE=session_only');

$auth = new OfficeReportDealAuthorization($db);

foreach ([
['7','1','read',true],
['7','1','edit',true],
['8','1','read',true],
['8','1','edit',false],
['9','1','read',false],
['9','1','edit',false],
['7','2','read',true],
['7','2','edit',false],
['7','3','read',true],
['7','3','edit',false],
['7','999','read',false],
['999','1','edit',false],
['7','1','export',false]
] as [$actor,$id,$action,$expected]) {
    if ($auth($actor,'deal',$id,$action)!==$expected) {
        throw new RuntimeException("Authorization failed");
    }
    echo "$actor/$id/$action PASS\n";
}

putenv('OFFICE_TEST_CRM_ENABLED=disabled');

if ($auth('7','deal','1','read')) {
    throw new RuntimeException('Feature flag bypass');
}

echo "FEATURE_FLAG_PROTECTION PASS\n";
echo "REPORT_DEAL_AUTHORIZATION=PASS\n";
