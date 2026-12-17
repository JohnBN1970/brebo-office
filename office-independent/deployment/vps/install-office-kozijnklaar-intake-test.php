<?php
declare(strict_types=1);

/** Explicit, CLI-only, additive Kozijn Klaar detail table installer. */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (getenv('OFFICE_BASE_PATH') !== '/office-test'
    || getenv('OFFICE_VPS_TEST_ROUTER_ENABLED') !== 'enabled'
    || getenv('OFFICE_KOZIJNKLAAR_INTAKE_SCHEMA_INSTALL') !== 'explicit') {
    fwrite(STDERR, "ABORT: explicit isolated Office-test approval required\n");
    exit(2);
}
$dsn = getenv('OFFICE_INTAKE_PDO_DSN');
$user = getenv('OFFICE_INTAKE_DB_USER');
$password = getenv('OFFICE_INTAKE_DB_PASSWORD');
if (!is_string($dsn)
    || !preg_match('/^mysql:host=(?:localhost|127\\.0\\.0\\.1);dbname=brebo_office_test;charset=utf8mb4$/D', $dsn)
    || $user !== 'brebo_office_test'
    || !is_string($password) || $password === '') {
    fwrite(STDERR, "ABORT: native Office-test database scope mismatch\n");
    exit(2);
}
require_once dirname(__DIR__, 2) . '/src/Intake/OfficeKozijnKlaarIntakeSchema.php';
try {
    $db = new PDO($dsn, $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        throw new RuntimeException('database_not_office_test');
    }
    $tables = ['office_intake_requests', 'office_intake_signed_nonces'];
    $tableCheck = $db->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    foreach ($tables as $table) {
        $tableCheck->execute(['brebo_office_test', $table]);
        if ($tableCheck->fetchColumn() !== 'InnoDB') {
            throw new RuntimeException('canonical_or_nonce_schema_missing');
        }
    }
    $target = 'office_intake_kozijnklaar_details';
    $tableCheck->execute(['brebo_office_test', $target]);
    if ($tableCheck->fetchColumn() !== false) {
        throw new RuntimeException('kozijnklaar_table_already_present_reinspect_first');
    }
    $parent = $db->prepare(
        "SELECT COLUMN_TYPE, COLUMN_KEY, IS_NULLABLE FROM information_schema.COLUMNS "
        . "WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'office_intake_requests' AND COLUMN_NAME = 'id'"
    );
    $parent->execute(['brebo_office_test']);
    $row = $parent->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !preg_match('/^bigint(?:\\([0-9]+\\))? unsigned$/D', strtolower((string) $row['COLUMN_TYPE']))
        || $row['COLUMN_KEY'] !== 'PRI' || $row['IS_NULLABLE'] !== 'NO') {
        throw new RuntimeException('canonical_fk_target_unverified');
    }
    echo "OFFICE_TEST_KOZIJNKLAAR_SCHEMA_PREFLIGHT_OK\n";
    foreach (\Brebo\Office\Intake\OfficeKozijnKlaarIntakeSchema::statements() as $statement) {
        $db->exec($statement);
    }
    $verify = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $verify->execute(['brebo_office_test', $target]);
    if ((int) $verify->fetchColumn() !== 4) {
        throw new RuntimeException('kozijnklaar_schema_verification_failed');
    }
    $fk = $db->prepare(
        'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? '
        . 'AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME = ? AND REFERENCED_COLUMN_NAME = ?'
    );
    $fk->execute(['brebo_office_test', $target, 'request_id', 'office_intake_requests', 'id']);
    if ((int) $fk->fetchColumn() !== 1) {
        throw new RuntimeException('kozijnklaar_schema_fk_verification_failed');
    }
    echo "OFFICE_TEST_KOZIJNKLAAR_SCHEMA_INSTALL_COMPLETE\n";
} catch (Throwable $exception) {
    // MySQL DDL auto-commits. A partial installation must be inspected manually.
    fwrite(STDERR, "ABORT: schema install failed; inspect partial state before retry\n");
    exit(1);
}
