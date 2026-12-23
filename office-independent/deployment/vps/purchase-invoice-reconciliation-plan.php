<?php
declare(strict_types=1);

use Brebo\Office\WorkingBudget\PurchaseInvoiceMigration;

require_once dirname(__DIR__,2).
    '/src/WorkingBudget/PurchaseInvoiceMigration.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

if (($argv[1] ?? '') !== '--plan' ||
    count($argv) !== 2) {
    fwrite(
        STDERR,
        "Only --plan is supported. No migration execution.\n"
    );

    exit(1);
}

$dsn = getenv('OFFICE_RECONCILIATION_PLAN_DSN');
$user = getenv('OFFICE_RECONCILIATION_PLAN_USER');
$password = getenv('OFFICE_RECONCILIATION_PLAN_PASSWORD');

if (!$dsn || !$user || $password === false) {
    fwrite(
        STDERR,
        "Explicit read-only database configuration required.\n"
    );

    exit(1);
}

try {
    $db = new PDO(
        $dsn,
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );

    $result = PurchaseInvoiceMigration::plan($db);

    echo json_encode(
        $result,
        JSON_PRETTY_PRINT |
        JSON_UNESCAPED_SLASHES |
        JSON_THROW_ON_ERROR
    ).PHP_EOL;

    exit(
        $result['state'] === 'blocked' ? 2 : 0
    );

} catch (Throwable $error) {
    fwrite(
        STDERR,
        "Migration plan unavailable: ".
        $error::class.PHP_EOL
    );

    exit(1);
}
