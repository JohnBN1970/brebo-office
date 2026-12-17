<?php
declare(strict_types=1);

use Brebo\Office\Integrations\TwelveBuild\TwelveBuildFactory;
use Brebo\Office\Integrations\TwelveBuild\TwelveBuildSyncStore;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() === 0
    || count($argv) !== 3 || $argv[1] !== 'OFFICE-TEST' || !in_array($argv[2], ['--check', '--sync'], true)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "TWELVEBUILD_TEST_NONROOT_REQUIRED\n");
    }
    exit(1);
}
ini_set('display_errors', '0');
ini_set('log_errors', '0');
ini_set('zend.exception_ignore_args', '1');
if (getenv('OFFICE_TEST_TWELVEBUILD_SYNC_ENABLED', true) !== 'enabled') {
    fwrite(STDERR, "TWELVEBUILD_SYNC_DISABLED\n");
    exit(1);
}
try {
    foreach (['Client', 'Authentication', 'HttpTransport', 'PrivateConfig', 'Invitations', 'Factory', 'InvitationMapping', 'SyncStore'] as $name) {
        require_once __DIR__ . '/../src/Integrations/TwelveBuild/TwelveBuild' . $name . '.php';
    }
    $dsn = getenv('TWELVEBUILD_SYNC_DB_DSN', true);
    $user = getenv('TWELVEBUILD_SYNC_DB_USER', true);
    $password = getenv('TWELVEBUILD_SYNC_DB_PASSWORD', true);
    if (!is_string($dsn) || !preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);(?:port=3306;)?dbname=brebo_office_test;charset=utf8mb4$/D', $dsn)
        || $user !== 'brebo_12build_sync' || !is_string($password) || $password === '') {
        throw new RuntimeException('Invalid Office-test sync configuration.');
    }
    $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $store = new TwelveBuildSyncStore($db);
    $store->generation();
    $db->query('SELECT external_id, collection, source_status, source_last_updated, project_name, contractor_name, contractor_coc, first_seen_at, last_seen_at, seen_generation FROM office_twelvebuild_invitations LIMIT 0');
    $api = TwelveBuildFactory::invitationsFromProcessEnvironment();
    if ($argv[2] === '--check') {
        echo "TWELVEBUILD_PREFLIGHT=PASS\n";
        exit(0);
    }
    $result = $store->synchronize($api);
    echo 'TWELVEBUILD_GENERATION=' . $result['generation'] . "\n";
    echo 'TWELVEBUILD_RECENT=' . $result['recent'] . "\n";
    echo 'TWELVEBUILD_ARCHIVE=' . $result['archive'] . "\n";
    echo 'TWELVEBUILD_UNIQUE=' . $result['unique'] . "\n";
    echo "TWELVEBUILD_SYNC=PASS\n";
} catch (Throwable) {
    // No exception data, request URLs, private source records or credentials.
    fwrite(STDERR, "TWELVEBUILD_SYNC_UNAVAILABLE\n");
    exit(1);
}
