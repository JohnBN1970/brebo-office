<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficePdoReportDraftStore;

require_once __DIR__.'/../src/Documents/OfficeReportDraftStore.php';
require_once __DIR__.'/../src/Documents/OfficePdoReportDraftStore.php';

$db=new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207',
    'root','',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !=='brebo_report_studio_dev_20261207') {
    throw new RuntimeException('UNSAFE_DATABASE');
}

$db->exec('CREATE TEMPORARY TABLE office_report_draft_revisions (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100) NOT NULL,
    revision INT UNSIGNED NOT NULL,
    actor_id VARCHAR(191) NOT NULL,
    draft_json LONGTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(context_type,context_id,report_id,revision)
)');

$store=new OfficePdoReportDraftStore($db);

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$insert=$db->prepare(
    'INSERT INTO office_report_draft_revisions
    (context_type,context_id,report_id,revision,actor_id,draft_json)
    VALUES (?,?,?,?,?,?)'
);

foreach ([
    ['project','12','inspectie',1],
    ['project','12','inspectie',2],
    ['project','12','advies',1],
    ['project','13','vertrouwelijk',1],
    ['deal','12','opname',1]
] as $row) {
    $insert->execute([...$row,'7','{}']);
}

$reports=$store->listReports('project','12');
$indexed=array_column($reports,null,'report_id');

check(count($reports)===2,'MULTIPLE_REPORTS');
check((int)$indexed['inspectie']['revision']===2,'LATEST_REVISION');
check(isset($indexed['advies']),'SECOND_REPORT');
check(!isset($indexed['vertrouwelijk']),'PROJECT_ISOLATION');
check(!isset($indexed['opname']),'CONTEXT_ISOLATION');
check(count($store->listReports('deal','12'))===1,'DEAL_LIBRARY');
check($store->listReports('project','999')===[],'EMPTY_LIBRARY');


require_once __DIR__.'/../src/Documents/OfficeReportContextGate.php';
require_once __DIR__.'/../src/Documents/OfficeReportLibraryService.php';

$gate=new \Brebo\Office\Documents\OfficeReportContextGate(
    static fn($actor,$type,$id,$action):bool =>
        $actor==='7' && $type==='project'
        && $id==='12' && $action==='read'
);

$library=new \Brebo\Office\Documents\OfficeReportLibraryService(
    $gate,$store
);

check(
    count($library->listReports('7','project','12'))===2,
    'AUTHORIZED_LIBRARY'
);

foreach ([
    ['8','project','12'],
    ['7','project','13'],
    ['7','deal','12'],
    ['7','invalid','12'],
    ['7','project','0']
] as [$actor,$type,$id]) {
    $denied=false;

    try {
        $library->listReports($actor,$type,$id);
    } catch (RuntimeException $error) {
        $denied=$error->getMessage()==='report_context_access_denied';
    }

    check($denied,'LIBRARY_DENIED_'.$actor.'_'.$type.'_'.$id);
}

echo "REPORT_LIBRARY_AUTHORIZATION=PASS\n";

echo "REPORT_LIBRARY=PASS\n";
