<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportProjectTransfer;

require_once __DIR__
    .'/../src/Documents/OfficeReportProjectTransfer.php';

$db = new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root',
    '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !== 'brebo_report_studio_dev_20261207') {
    throw new RuntimeException('Unsafe database');
}

function check(bool $ok,string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$transfer = new OfficeReportProjectTransfer($db);
$deal = random_int(100000000,499999999);
$project = random_int(500000000,999999999);
$report = 'transfer_'.bin2hex(random_bytes(8));

$db->beginTransaction();

try {
    $insert = $db->prepare(
        "INSERT INTO office_report_draft_revisions
         (context_type,context_id,report_id,revision,
          actor_id,draft_json,created_at)
         VALUES ('deal',?,?,?,?,?,?)"
    );

    for ($i=1;$i<=3;$i++) {
        $insert->execute([
            (string)$deal,$report,$i,(string)(7+$i),
            json_encode([
                'schema_version'=>1,
                'status'=>'draft',
                'chapters'=>[],
                'test_revision'=>$i
            ],JSON_THROW_ON_ERROR),
            '2026-12-07 10:00:00'
        ]);
    }

    check(
        $transfer->transfer($deal,$project) === 3,
        'TRANSFER_ALL_REVISIONS'
    );

    check(
        $transfer->transfer($deal,$project) === 0,
        'IDEMPOTENT_TRANSFER'
    );

    $read = $db->prepare(
        "SELECT report_id,revision,actor_id,draft_json,created_at
         FROM office_report_draft_revisions
         WHERE context_type=? AND context_id=?
         AND report_id=? ORDER BY revision"
    );

    $read->execute(['deal',(string)$deal,$report]);
    $original = $read->fetchAll(PDO::FETCH_ASSOC);

    $read->execute(['project',(string)$project,$report]);
    $copied = $read->fetchAll(PDO::FETCH_ASSOC);

    check(count($original) === 3,'SOURCE_PRESERVED');
    check($original === $copied,'EXACT_HISTORY_PRESERVED');

    $update = $db->prepare(
        "UPDATE office_report_draft_revisions
         SET actor_id='999'
         WHERE context_type='project'
         AND context_id=? AND report_id=? AND revision=1"
    );

    $update->execute([(string)$project,$report]);

    $blocked = false;

    try {
        $transfer->transfer($deal,$project);
    } catch (DomainException $e) {
        $blocked = $e->getMessage()
            === 'report_transfer_conflict';
    }

    check($blocked,'CONFLICT_BLOCKED');

} finally {
    $db->rollBack();
}

$blocked = false;

try {
    $transfer->transfer($deal,$project);
} catch (DomainException $e) {
    $blocked = true;
}

check($blocked,'TRANSACTION_REQUIRED');

$read->execute(['project',(string)$project,$report]);

check(
    $read->fetchAll(PDO::FETCH_ASSOC) === [],
    'ROLLBACK_VERIFIED'
);

echo "REPORT_PROJECT_TRANSFER=PASS\n";
