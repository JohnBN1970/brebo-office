#!/usr/bin/env php
<?php
declare(strict_types=1);

/** Read-only Office-test readiness audit. No secrets printed, no DDL. */
if (PHP_SAPI !== 'cli') { exit(1); }
$required = [
    'OFFICE_BASE_PATH' => '/office-test',
    'OFFICE_VPS_TEST_ROUTER_ENABLED' => 'enabled',
    'OFFICE_INTAKE_RECEIVER_ENABLED' => 'enabled',
    'OFFICE_KOZIJNKLAAR_INTAKE_ENABLED' => 'enabled',
    'OFFICE_PUBLIC_HOST' => 'office-test.brebobv.nl',
];
$failed = false;
foreach ($required as $key => $value) {
    $ok = getenv($key) === $value;
    echo $key . '=' . ($ok ? 'PASS' : 'FAIL') . PHP_EOL;
    $failed = $failed || !$ok;
}
$secret = getenv('OFFICE_INTAKE_SECRET_KOZIJNKLAAR');
$secretOk = is_string($secret) && strlen($secret) >= 32;
echo 'OFFICE_INTAKE_SECRET_KOZIJNKLAAR=' . ($secretOk ? 'PASS' : 'FAIL') . PHP_EOL;
$failed = $failed || !$secretOk;
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
$user = getenv('OFFICE_INTAKE_DB_USER');
$password = getenv('OFFICE_INTAKE_DB_PASSWORD');
$scopeOk = is_string($dsn)
    && preg_match('/^mysql:host=(?:localhost|127\\.0\\.0\\.1);dbname=brebo_office_test;charset=utf8mb4$/D', $dsn) === 1
    && $user === 'brebo_office_test'
    && is_string($password) && $password !== '';
echo 'NATIVE_TEST_DB_SCOPE=' . ($scopeOk ? 'PASS' : 'FAIL') . PHP_EOL;
if (!$scopeOk) { exit(2); }
try {
    $db = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        throw new RuntimeException('wrong_database');
    }
    $stmt = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?');
    foreach (['office_intake_requests', 'office_intake_signed_nonces', 'office_intake_kozijnklaar_details'] as $table) {
        $stmt->execute(['brebo_office_test', $table]);
        $ok = $stmt->fetchColumn() === 'InnoDB';
        echo $table . '=' . ($ok ? 'PASS' : 'FAIL') . PHP_EOL;
        $failed = $failed || !$ok;
    }
    $fk = $db->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?');
    $fk->execute(['brebo_office_test', 'office_intake_kozijnklaar_details', 'request_id', 'office_intake_requests', 'id']);
    $ok = (int) $fk->fetchColumn() === 1;
    echo 'KOZIJNKLAAR_FOREIGN_KEY=' . ($ok ? 'PASS' : 'FAIL') . PHP_EOL;
    $failed = $failed || !$ok;
} catch (Throwable $e) {
    fwrite(STDERR, "TEST_DATABASE_READ_FAILED\n");
    exit(2);
}
echo $failed ? "OFFICE_TEST_NOT_READY\n" : "OFFICE_TEST_READY_FOR_FICTITIOUS_INTAKE\n";
exit($failed ? 2 : 0);
