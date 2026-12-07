<?php
declare(strict_types=1);

require_once __DIR__.'/OfficeReportTestDatabase.php';
require_once __DIR__.'/../src/Documents/OfficeDocumentRegistry.php';

$db=OfficeReportTestDatabase::connect();

$files=[
    '20261207_report_draft_revisions.sql',
    '20261207_report_approvals.sql',
    '20261207_report_approval_manifests.sql',
    '20261207_report_numbering.sql',
    '20261207_report_issuances.sql'
];

foreach ($files as $file) {
    $sql=file_get_contents(__DIR__.'/../sql/'.$file);

    if ($sql===false) {
        throw new RuntimeException(
            'MISSING_TEST_MIGRATION: '.$file
        );
    }

    foreach (explode(';',$sql) as $statement) {
        if (trim($statement)!=='') {
            $db->exec($statement);
        }
    }

    echo "TEST_MIGRATION_READY=".$file."\n";
}

foreach (
    \Brebo\Office\Documents\OfficeDocumentRegistry::schema()
    as $statement
) {
    $db->exec($statement);
}

echo "REPORT_TEST_SCHEMA=PASS\n";
