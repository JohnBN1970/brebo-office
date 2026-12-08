<?php
declare(strict_types=1);

// Contract test for the Office-test-only Engineering migration entry point.
// No DB connection or schema writes are performed by this test.
$path = __DIR__.'/../deployment/vps/engineering-migrate.php';
$source = file_get_contents($path);
if (!is_string($source)) throw new RuntimeException('Engineering migration missing');
$required = [
    "'--plan'", "'--apply'", 'CONFIRM-OFFICE-TEST-ENGINEERING',
    'posix_geteuid', '/srv/brebo/office-test/current',
    '/etc/brebo/office-test-db.env', 'brebo_office_test',
    'RELEASE_IDENTITY', 'PRIVATE_CONFIG_REQUIRED', 'DATABASE_IDENTITY_MISMATCH',
    'PLAN_ONLY_NO_WRITES', 'PARTIAL_OWNERSHIP_SCHEMA_MANUAL_REVIEW',
    'POST_INSTALL_OWNERSHIP_INDEX_MISSING',
    'office_engineering_memos', 'office_engineering_questions', 'office_engineering_events',
    '20261208_engineering_memos.sql', '20261208_engineering_building_ownership.sql',
];
foreach ($required as $needle) {
    if (!str_contains($source, $needle)) throw new RuntimeException('Missing migration guard: '.$needle);
}
if (!str_contains($source, "if ($"."mode === '--plan')")) {
    throw new RuntimeException('Read-only plan branch missing');
}
echo "Engineering Office-test migration contract PASS\n";
