<?php
declare(strict_types=1);

$runner = file_get_contents(dirname(__DIR__,2).'/scripts/deployment/office_test_migrate.php');
if (!is_string($runner)) throw new RuntimeException('Office-test migration runner unavailable');
$expected = [
    '20261201_deal_accepted_quotation_basis.sql' => 'office_deal_accepted_quotation_basis',
    '20261202_issued_quotation_documents.sql' => 'office_issued_quotation_documents',
    '20261202_issued_quotation_deliveries.sql' => 'office_issued_quotation_deliveries',
    '20261202_mail_quotation_attachment_evidence.sql' => 'office_mail_quotation_attachment_evidence',
];
foreach ($expected as $file => $table) {
    if (!str_contains($runner, "'".$file."'") || !str_contains($runner, "'".$table."'")) {
        throw new RuntimeException('Quotation migration is not wired: '.$file);
    }
}
foreach ([
    "if (($argv[1]??'') !== 'OFFICE-TEST')",
    "str_starts_with($candidate,$base.'/release-ci-')",
    'QUOTATION_MIGRATION_PARENT_MISSING',
    'QUOTATION_MIGRATION_CHECKSUM_CHANGED',
    'QUOTATION_MIGRATION_SCOPE_INVALID',
    "SELECT 1 FROM `'.$targetTable.'` LIMIT 0",
] as $contract) {
    if (!str_contains($runner, $contract)) throw new RuntimeException('Missing migration safety contract: '.$contract);
}
echo "OFFICE_TEST_ISSUED_QUOTATION_MIGRATION_RUNNER=PASS\n";
