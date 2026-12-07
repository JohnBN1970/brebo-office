<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportNumberRegistry;

require_once __DIR__.'/../src/Documents/OfficeReportNumberRegistry.php';

function check(string $label,bool $ok):void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$db=new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root',
    '',
    [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]
);

check(
    'ISOLATED_DATABASE',
    $db->query('SELECT DATABASE()')->fetchColumn()
    ==='brebo_report_studio_dev_20261207'
);

$registry=new OfficeReportNumberRegistry($db);

$admin='TEST_'.strtoupper(bin2hex(random_bytes(6)));

try {
    $registry->reserve($admin,'12','REPORT1',1,'7',2026);
    throw new LogicException('TRANSACTION_NOT_ENFORCED');
} catch (RuntimeException $error) {
    check(
        'TRANSACTION_REQUIRED',
        $error->getMessage()==='number_transaction_required'
    );
}

$db->beginTransaction();

try {
    $first=$registry->reserve(
        $admin,'12','REPORT1',1,'7',2026
    );

    check('FIRST_NUMBER',$first==='R2026-000001');

    $retry=$registry->reserve(
        $admin,'12','REPORT1',1,'7',2026
    );

    check('IDEMPOTENT_RETRY',$retry===$first);

    $second=$registry->reserve(
        $admin,'12','REPORT2',1,'7',2026
    );

    check('SECOND_NUMBER',$second==='R2026-000002');

    $revision=$registry->reserve(
        $admin,'12','REPORT1',2,'7',2026
    );

    check('NEW_REVISION_NUMBER',
        $revision==='R2026-000003'
    );

    $otherProject=$registry->reserve(
        $admin,'13','REPORT1',1,'7',2026
    );

    check('PROJECT_ISOLATION',
        $otherProject==='R2026-000004'
    );

    $newYear=$registry->reserve(
        $admin,'12','REPORT3',1,'7',2027
    );

    check('YEARLY_RESET',
        $newYear==='R2027-000001'
    );

    $oldRetry=$registry->reserve(
        $admin,'12','REPORT1',1,'7',2027
    );

    check('EXISTING_NUMBER_PRESERVED',
        $oldRetry===$first
    );

    $otherAdmin=$registry->reserve(
        $admin.'_B','12','REPORT1',1,'7',2026
    );

    check('ADMINISTRATION_ISOLATION',
        $otherAdmin==='R2026-000001'
    );

    check('OUTER_TRANSACTION_PRESERVED',
        $db->inTransaction()
    );

} finally {
    $db->rollBack();
}

foreach ([
    'office_report_number_sequences',
    'office_report_number_receipts'
] as $table) {
    $query=$db->prepare(
        'SELECT COUNT(*) FROM '.$table.
        ' WHERE administration_code IN (?,?)'
    );

    $query->execute([$admin,$admin.'_B']);

    check(
        strtoupper($table).'_ROLLBACK',
        (int)$query->fetchColumn()===0
    );
}

echo "REPORT_NUMBER_REGISTRY=PASS\n";
