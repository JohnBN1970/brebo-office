<?php
declare(strict_types=1);
/**
 * Privileged, explicit Office-test Calc activation for issue #2338.
 * Operator must first install this file and OfficeCalcWorkbenchSchemaPlan.php
 * as root-owned, mode 0600 in /root/companycontrol-calc-activation.
 * Never execute root PHP straight from the deploy-writable release directory.
 */
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "CALC_ACTIVATION=ROOT_REQUIRED\n"); exit(2);
}
$mode = $argv[1] ?? '';
if (!in_array($mode, ['--plan', '--apply-schema', '--enable-flags'], true)
    || ($mode === '--plan' && count($argv) !== 2)
    || ($mode === '--apply-schema' && (count($argv) !== 5 || $argv[2] !== '--approved-office-test'))
    || ($mode === '--enable-flags' && (count($argv) !== 3 || $argv[2] !== '--approved-office-test'))) {
    fwrite(STDERR, "CALC_ACTIVATION=EXPLICIT_MODE_REQUIRED\n"); exit(2);
}
set_exception_handler(static function (Throwable $e): void {
    // Do not leak credentials, server paths or SQL in a public CI log.
    fwrite(STDERR, "CALC_ACTIVATION=BLOCKED\n"); exit(1);
});
function demand(bool $ok, string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function privateFile(string $path): string {
    clearstatcache(true, $path);
    demand(is_file($path) && !is_link($path) && fileowner($path) === 0
        && (fileperms($path) & 0077) === 0, 'ROOT_PRIVATE_FILE_REQUIRED');
    $raw = file_get_contents($path);
    demand(is_string($raw), 'PRIVATE_FILE_UNREADABLE');
    return $raw;
}
demand(realpath(__DIR__) === '/root/companycontrol-calc-activation', 'TRUSTED_COPY_REQUIRED');
privateFile(__FILE__);
privateFile(__DIR__.'/OfficeCalcWorkbenchSchemaPlan.php');
require_once __DIR__.'/OfficeCalcWorkbenchSchemaPlan.php';
$lock = fopen('/run/lock/companycontrol-calc-activation.lock', 'c');
demand(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'CONCURRENT_ACTIVATION');
$base = '/srv/brebo/office-test';
$release = realpath($base.'/current');
demand(is_string($release)
    && preg_match('~^/srv/brebo/office-test/releases/[a-f0-9]{40}$~D', $release) === 1
    && trim((string)@file_get_contents($release.'/.office-source-sha')) === basename($release),
    'EXACT_ISOLATED_RELEASE_REQUIRED');
$poolPath = '/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
$pool = privateFile($poolPath);
demand(preg_match('/^\[brebo-office-test\]\s*$/m', $pool) === 1
    && preg_match_all('/^\[[^\]]+\]\s*$/m', $pool) === 1, 'SINGLE_TEST_POOL_REQUIRED');
$flags = OfficeCalcWorkbenchSchemaPlan::flags($pool);
$env = [];
foreach (explode("\n", privateFile('/etc/brebo/office-test-db.env')) as $line) {
    if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $m)) continue;
    $value = trim($m[2]);
    if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'")
        && substr($value, -1) === $value[0]) $value = substr($value, 1, -1);
    $env[$m[1]] = $value;
}
demand(($env['OFFICE_TEST_DB_NAME'] ?? '') === 'brebo_office_test'
    && ($env['OFFICE_TEST_DB_USER'] ?? '') === 'brebo_office_test'
    && in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost', '127.0.0.1'], true)
    && isset($env['OFFICE_TEST_DB_PASSWORD']), 'EXACT_TEST_DB_REQUIRED');
$db = new PDO('mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
    $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
unset($env);
demand($db->query('SELECT DATABASE()')->fetchColumn() === 'brebo_office_test', 'DATABASE_IDENTITY');
$features = ['commercial', 'structure', 'ai_proposals'];
$plan = OfficeCalcWorkbenchSchemaPlan::plan($db, $release, $features);
foreach ($plan as $feature => $state) {
    echo 'CALC_SCHEMA_'.$feature.'='.$state['status']."\n";
    demand($state['status'] !== 'BLOCKED', 'SCHEMA_DRIFT_OR_MISSING_PREREQUISITE');
    $gates = $feature === 'commercial'
        ? ['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED']
        : ($feature === 'structure'
            ? ['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED', 'OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED']
            : ['OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED']);
    foreach ($gates as $gate) {
        demand($flags[$gate] !== 'enabled' || in_array($state['status'], ['READY', 'REGISTER_EXISTING'], true),
            'SCHEMA_FLAG_ENABLED_BEFORE_VERIFICATION');
    }
}
foreach (OfficeCalcWorkbenchSchemaPlan::FLAGS as $flag) {
    echo 'CALC_FLAG_'.$flag.'='.$flags[$flag]."\n";
}
echo 'CALC_ACTIVE_RELEASE='.basename($release)."\n";
if ($mode === '--plan') {
    echo "CALC_ACTIVATION=PLAN_ONLY_NO_WRITES\n"; exit(0);
}
$stillCurrent = static function () use ($base, $release): void {
    demand(realpath($base.'/current') === $release, 'RELEASE_CHANGED_DURING_ACTIVATION');
};
$stillCurrent();
if ($mode === '--apply-schema') {
    $backup = $argv[3]; $expected = strtolower($argv[4]);
    demand(preg_match('~^/root/brebo-backups/brebo_office_test_[A-Za-z0-9._-]+\.sql\.gz$~D', $backup) === 1
        && preg_match('/^[a-f0-9]{64}$/D', $expected) === 1
        && realpath($backup) === $backup && is_file($backup) && !is_link($backup)
        && fileowner($backup) === 0 && (fileperms($backup) & 0077) === 0
        && filesize($backup) > 0 && filemtime($backup) >= time() - 86400
        && hash_equals($expected, (string)hash_file('sha256', $backup)), 'RECENT_BACKUP_REQUIRED');
    $output = []; $result = 1;
    exec('/usr/bin/gzip -t -- '.escapeshellarg($backup).' >/dev/null 2>&1', $output, $result);
    demand($result === 0, 'BACKUP_CORRUPT');
    unset($backup, $expected);
    // Never give the application account DDL grants. A root-only operator uses
    // the existing local MariaDB socket and the reviewed migration sources.
    $socket = '/run/mysqld/mysqld.sock';
    demand(file_exists($socket) && !is_link($socket), 'LOCAL_DB_SOCKET_REQUIRED');
    $db = new PDO('mysql:unix_socket='.$socket.';dbname=brebo_office_test;charset=utf8mb4',
        'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false]);
    demand($db->query('SELECT DATABASE()')->fetchColumn() === 'brebo_office_test'
        && preg_match('/^root@localhost$/D', (string)$db->query('SELECT CURRENT_USER()')->fetchColumn()) === 1,
        'LOCAL_DBA_IDENTITY_REQUIRED');
    $adminPlan = OfficeCalcWorkbenchSchemaPlan::plan($db, $release, $features);
    foreach ($adminPlan as $state) demand($state['status'] !== 'BLOCKED', 'DBA_PLAN_BLOCKED');
    foreach ($features as $feature) {
        $stillCurrent();
        $state = OfficeCalcWorkbenchSchemaPlan::plan($db, $release, [$feature])[$feature];
        demand($state['status'] !== 'BLOCKED', 'SCHEMA_CHANGED_DURING_MIGRATION');
        $source = OfficeCalcWorkbenchSchemaPlan::source($release, $feature);
        if ($state['status'] === 'PENDING') {
            foreach ($source['statements'] as $sql) $db->exec($sql);
        }
        OfficeCalcWorkbenchSchemaPlan::verify($db, $feature);
        $statement = $db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
        $statement->execute([$source['id'], $source['checksum']]);
        demand(OfficeCalcWorkbenchSchemaPlan::plan($db, $release, [$feature])[$feature]['status'] === 'READY',
            'SCHEMA_OR_LEDGER_NOT_VERIFIED');
        echo 'CALC_MIGRATION_'.$feature."=VERIFIED\n";
    }
    echo "CALC_ACTIVATION=SCHEMAS_VERIFIED_FLAGS_UNCHANGED\n"; exit(0);
}
foreach ($features as $feature) {
    demand($plan[$feature]['status'] === 'READY', 'SCHEMA_MUST_BE_REGISTERED_BEFORE_FLAGS');
}
$new = $pool;
foreach (OfficeCalcWorkbenchSchemaPlan::FLAGS as $flag) {
    $pattern = '/^\s*env\['.preg_quote($flag,'/').'\]\s*=.*$/m';
    demand(preg_match_all($pattern, $new) <= 1, 'DUPLICATE_FLAG');
    if (preg_match($pattern, $new)) {
        $new = preg_replace($pattern, 'env['.$flag.'] = enabled', $new);
    } else {
        $new = rtrim($new)."\n".'env['.$flag.'] = enabled'."\n";
    }
}
if ($new === $pool) { echo "CALC_ACTIVATION=FLAGS_ALREADY_ENABLED\n"; exit(0); }
$stillCurrent();
$backupConfig = $poolPath.'.calc-backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));
demand(file_put_contents($backupConfig, $pool, LOCK_EX) !== false && chmod($backupConfig, 0600),
    'CONFIG_BACKUP_FAILED');
$temp = tempnam(dirname($poolPath), '.calc-');
demand(is_string($temp) && chmod($temp, 0600)
    && file_put_contents($temp, $new, LOCK_EX) !== false && rename($temp, $poolPath),
    'ATOMIC_CONFIG_WRITE_FAILED');
exec('/usr/sbin/php-fpm8.3 -t >/dev/null 2>&1', $output, $result);
if ($result !== 0) {
    copy($backupConfig, $poolPath); chmod($poolPath, 0600);
    throw new RuntimeException('FPM_CONFIG_TEST_FAILED_ROLLED_BACK');
}
exec('/usr/bin/systemctl reload php8.3-fpm >/dev/null 2>&1', $output, $result);
if ($result !== 0) {
    copy($backupConfig, $poolPath); chmod($poolPath, 0600);
    exec('/usr/bin/systemctl reload php8.3-fpm >/dev/null 2>&1');
    throw new RuntimeException('FPM_RELOAD_FAILED_ROLLED_BACK');
}
try {
    $active = OfficeCalcWorkbenchSchemaPlan::flags(privateFile($poolPath));
    foreach (OfficeCalcWorkbenchSchemaPlan::FLAGS as $flag) {
        demand($active[$flag] === 'enabled', 'FPM_CONFIRMATION_FAILED');
    }
} catch (Throwable $e) {
    copy($backupConfig, $poolPath);
    chmod($poolPath, 0600);
    exec('/usr/bin/systemctl reload php8.3-fpm >/dev/null 2>&1');
    throw $e;
}
echo "CALC_ACTIVATION=FLAGS_ENABLED_LIVE_ACCEPTANCE_REQUIRED\n";
