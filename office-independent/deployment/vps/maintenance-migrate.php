<?php
declare(strict_types=1);

/** Execute as the existing VPS administrator after reviewing --plan. No permission changes. */
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "ROOT_CLI_REQUIRED\n"); exit(10);
}
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
if (!in_array($mode, ['--plan','--apply'], true)
    || !preg_match('/^[a-f0-9]{40}$/D', $expectedSha)
    || ($mode === '--apply' && ($argv[3] ?? '') !== 'CONFIRM-OFFICE-TEST-MAINTENANCE')) {
    fwrite(STDERR, "USAGE: --plan EXPECTED_SHA | --apply EXPECTED_SHA CONFIRM-OFFICE-TEST-MAINTENANCE\n"); exit(11);
}
$release = realpath(dirname(__DIR__, 2));
$active = realpath('/srv/brebo/office-test/current');
if (!is_string($release) || $release !== $active
    || !preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D', $release, $match)
    || $match[1] !== $expectedSha || trim((string)@file_get_contents($release . '/.office-source-sha')) !== $expectedSha) {
    fwrite(STDERR, "ACTIVE_TEST_RELEASE_REQUIRED\n"); exit(12);
}
$file = '/etc/brebo/office-test-db.env';
if (!is_file($file) || is_link($file) || fileowner($file) !== 0 || (fileperms($file) & 0077) !== 0) {
    fwrite(STDERR, "TEST_DB_ENV_INVALID\n"); exit(13);
}
$env = [];
foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $m)) continue;
    $value = trim($m[2]);
    if (strlen($value) > 1 && (($value[0] === '"' && substr($value,-1) === '"') || ($value[0] === "'" && substr($value,-1) === "'"))) $value = substr($value,1,-1);
    $env[$m[1]] = $value;
}
if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
    || !in_array($env['OFFICE_TEST_DB_HOST'] ?? 'localhost', ['localhost','127.0.0.1'], true)
    || !isset($env['OFFICE_TEST_DB_USER'],$env['OFFICE_TEST_DB_PASSWORD'])) throw new RuntimeException('DATABASE_SCOPE_REJECTED');
$db = new PDO('mysql:host=' . ($env['OFFICE_TEST_DB_HOST'] ?? 'localhost') . ';dbname=brebo_office_test;charset=utf8mb4', $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') throw new RuntimeException('DATABASE_SCOPE_REJECTED');
require_once $release . '/src/Maintenance/OfficeMaintenanceSchema.php';
$tables = array_keys(\Brebo\Office\Maintenance\OfficeMaintenanceSchema::COLUMNS);
$types = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_buildings' AND COLUMN_NAME='id'")->fetchColumn();
if (!preg_match('/^bigint(?:\([0-9]+\))? unsigned$/Di', (string)$types)) throw new RuntimeException('BUILDING_PARENT_TYPE_UNVERIFIED');
echo 'MAINTENANCE_RELEASE=' . $match[1] . PHP_EOL;
foreach (\Brebo\Office\Maintenance\OfficeMaintenanceSchema::statements() as $i => $sql) {
    echo 'REVIEW_TABLE=' . $tables[$i] . ' SHA256=' . hash('sha256', $sql) . PHP_EOL;
}
if ($mode === '--plan') {
    echo 'MAINTENANCE_SCHEMA_READY=' . (\Brebo\Office\Maintenance\OfficeMaintenanceSchema::ready($db) ? 'YES' : 'NO') . PHP_EOL;
    echo "PLAN_ONLY=YES NO_DATA_CHANGED=YES\n"; exit;
}
\Brebo\Office\Maintenance\OfficeMaintenanceSchema::migrate($db);
if (!\Brebo\Office\Maintenance\OfficeMaintenanceSchema::ready($db)) throw new RuntimeException('MAINTENANCE_SCHEMA_NOT_READY');
echo "MAINTENANCE_SCHEMA_VERIFIED=YES\nMAINTENANCE_USER_ACCEPTANCE=STILL_REQUIRED\n";
