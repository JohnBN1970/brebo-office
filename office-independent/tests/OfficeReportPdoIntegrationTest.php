<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficePdoReportDraftStore;
use Brebo\Office\Documents\OfficeReportDraftService;
use Brebo\Office\Documents\OfficeReportContextGate;

foreach ([
    'OfficeReportDraftStore',
    'OfficePdoReportDraftStore',
    'OfficeReportContextGate',
    'OfficeReportDraftService'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

$db = new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root',
    '',
    [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false
    ]
);

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !== 'brebo_report_studio_dev_20261207') {
    throw new RuntimeException('Unsafe database');
}

$store = new OfficePdoReportDraftStore($db);

$gate = new OfficeReportContextGate(
    static fn($actor,$type,$id,$action) =>
        $actor === '7'
        && $type === 'project'
        && $id === '12'
);

$service = new OfficeReportDraftService($gate,$store);

$report = 'test_'.bin2hex(random_bytes(8));

$draft = [
    'schema_version' => 1,
    'status' => 'draft',
    'chapters' => []
];

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$db->beginTransaction();

try {
    check(
        $service->read('7','project','12',$report) === null,
        'EMPTY_REPORT'
    );

    check(
        $service->save('7','project','12',$report,0,$draft) === 1,
        'FIRST_REVISION'
    );

    $saved = $service->read('7','project','12',$report);

    check($saved['revision'] === 1,'READ_REVISION');
    check($saved['draft'] === $draft,'READ_CONTENT');

    check(
        $service->save('7','project','12',$report,1,$draft) === 2,
        'SECOND_REVISION'
    );

    $conflict = false;

    try {
        $service->save('7','project','12',$report,1,$draft);
    } catch (RuntimeException $e) {
        $conflict = $e->getMessage() === 'report_revision_conflict';
    }

    check($conflict,'STALE_REVISION_BLOCKED');

    $denied = false;

    try {
        $service->read('8','project','12',$report);
    } catch (RuntimeException $e) {
        $denied = $e->getMessage() === 'report_context_access_denied';
    }

    check($denied,'UNAUTHORIZED_ACCESS_BLOCKED');

    check(
        $store->read('project','13',$report) === null,
        'PROJECT_ISOLATION'
    );

    check(
        $store->read('deal','12',$report) === null,
        'DEAL_ISOLATION'
    );

    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM office_report_draft_revisions
         WHERE context_type=? AND context_id=? AND report_id=?'
    );

    $stmt->execute(['project','12',$report]);

    check((int)$stmt->fetchColumn() === 2,'REVISION_HISTORY');

} finally {
    $db->rollBack();
}

check(
    $store->read('project','12',$report) === null,
    'TEST_ROLLBACK'
);

echo "REPORT_DATABASE_INTEGRATION=PASS\n";
