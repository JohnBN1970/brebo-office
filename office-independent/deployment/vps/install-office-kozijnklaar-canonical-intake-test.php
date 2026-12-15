<?php
declare(strict_types=1);

/**
 * Explicit CLI-only additive installer for the native Office-test VPS.
 * Reads the existing isolated PHP-FPM pool; never prints credentials.
 * MySQL DDL auto-commits: stop and inspect on any partial failure.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (getenv('OFFICE_KOZIJNKLAAR_INTAKE_SCHEMA_INSTALL') !== 'explicit') {
    fwrite(STDERR, "ABORT: explicit schema-install approval required\n");
    exit(2);
}
$poolPath = '/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
if (!is_file($poolPath) || !is_readable($poolPath)) {
    fwrite(STDERR, "ABORT: isolated PHP-FPM pool unavailable\n");
    exit(2);
}
$pool = file_get_contents($poolPath);
if (!is_string($pool) || preg_match('/^\\[brebo-office-test\\]\\s*$/m', $pool) !== 1) {
    fwrite(STDERR, "ABORT: expected isolated FPM pool missing\n");
    exit(2);
}
$readEnv = static function (string $name) use ($pool): ?string {
    if (!preg_match('/^env\\[' . preg_quote($name, '/') . '\\]\\s*=\\s*(.*?)\\s*$/m', $pool, $match)) {
        return null;
    }
    $value = trim($match[1]);
    if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")
        && substr($value, -1) === $value[0]) {
        $value = substr($value, 1, -1);
    }
    if ($value === '' || str_contains($value, '$') || str_contains($value, '\\\\')) {
        return null;
    }
    return $value;
};
$basePath = $readEnv('OFFICE_BASE_PATH');
$router = $readEnv('OFFICE_VPS_TEST_ROUTER_ENABLED');
$dsn = $readEnv('OFFICE_INTAKE_PDO_DSN');
$user = $readEnv('OFFICE_INTAKE_DB_USER');
$password = $readEnv('OFFICE_INTAKE_DB_PASSWORD');
if ($basePath !== '/office-test' || $router !== 'enabled'
    || $dsn !== 'mysql:host=localhost;dbname=brebo_office_test;charset=utf8mb4'
    || $user !== 'brebo_office_test' || $password === null) {
    fwrite(STDERR, "ABORT: isolated Office-test database scope/configuration mismatch\n");
    exit(2);
}
$src = dirname(__DIR__, 2) . '/src';
foreach ([
    '/Intake/OfficeCanonicalIntakeSchema.php',
    '/Intake/OfficeIntakeReplayGuard.php',
    '/Intake/OfficeKozijnKlaarIntakeSchema.php',
] as $file) {
    if (!is_file($src . $file)) {
        fwrite(STDERR, "ABORT: required schema source missing\n");
        exit(2);
    }
    require_once $src . $file;
}
use Brebo\\Office\\Intake\\OfficeCanonicalIntakeSchema;
use Brebo\\Office\\Intake\\OfficeIntakeReplayGuard;
use Brebo\\Office\\Intake\\OfficeKozijnKlaarIntakeSchema;
$expectedTables = [
    'office_intake_requests',
    'office_intake_request_disciplines',
    'office_intake_attribution',
    'office_intake_events',
    'office_intake_signed_nonces',
    'office_intake_kozijnklaar_details',
];
try {
    $db = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        throw new RuntimeException('database_scope_mismatch');
    }
    $table = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=? AND TABLE_NAME=?');
    foreach (['office_buildings', 'office_crm_relations'] as $parent) {
        $table->execute(['brebo_office_test', $parent]);
        if ($table->fetchColumn() !== 'InnoDB') {
            throw new RuntimeException('foreign_key_parent_missing_or_not_innodb');
        }
    }
    $column = $db->prepare(
        'SELECT COLUMN_TYPE,COLUMN_KEY,IS_NULLABLE FROM information_schema.COLUMNS '
        . 'WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=?'
    );
    foreach (['office_buildings', 'office_crm_relations'] as $parent) {
        $column->execute(['brebo_office_test', $parent, 'id']);
        $row = $column->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || strtolower((string)$row['COLUMN_TYPE']) !== 'bigint unsigned'
            || $row['COLUMN_KEY'] !== 'PRI' || $row['IS_NULLABLE'] !== 'NO') {
            throw new RuntimeException('foreign_key_parent_id_incompatible');
        }
    }
    foreach ($expectedTables as $name) {
        $table->execute(['brebo_office_test', $name]);
        if ($table->fetchColumn() !== false) {
            throw new RuntimeException('target_table_exists_reinspect_before_install');
        }
    }
    echo "OFFICE_TEST_KOZIJNKLAAR_SCHEMA_PREFLIGHT_OK\n";
    foreach (OfficeCanonicalIntakeSchema::statements() as $sql) {
        $db->exec($sql);
    }
    $db->exec(OfficeIntakeReplayGuard::schema());
    foreach (OfficeKozijnKlaarIntakeSchema::statements() as $sql) {
        $db->exec($sql);
    }
    foreach ($expectedTables as $name) {
        $table->execute(['brebo_office_test', $name]);
        if ($table->fetchColumn() !== 'InnoDB') {
            throw new RuntimeException('created_table_missing_or_not_innodb');
        }
    }
    $fk = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=? '
        . 'AND TABLE_NAME=? AND COLUMN_NAME=? AND REFERENCED_TABLE_NAME=? AND REFERENCED_COLUMN_NAME=?'
    );
    $foreignKeys = [
        ['office_intake_requests', 'relation_id', 'office_crm_relations', 'id'],
        ['office_intake_requests', 'building_id', 'office_buildings', 'id'],
        ['office_intake_request_disciplines', 'request_id', 'office_intake_requests', 'id'],
        ['office_intake_attribution', 'request_id', 'office_intake_requests', 'id'],
        ['office_intake_events', 'request_id', 'office_intake_requests', 'id'],
        ['office_intake_kozijnklaar_details', 'request_id', 'office_intake_requests', 'id'],
    ];
    foreach ($foreignKeys as [$child, $childColumn, $parent, $parentColumn]) {
        $fk->execute(['brebo_office_test', $child, $childColumn, $parent, $parentColumn]);
        if ((int)$fk->fetchColumn() !== 1) {
            throw new RuntimeException('foreign_key_verification_failed');
        }
    }
    echo "OFFICE_TEST_CANONICAL_INTAKE_TABLES=6/6\n";
    echo "OFFICE_TEST_KOZIJNKLAAR_SCHEMA_INSTALL_COMPLETE\n";
} catch (Throwable $error) {
    fwrite(STDERR, "ABORT: schema install failed; inspect partial MySQL DDL state before any retry\n");
    exit(1);
}
