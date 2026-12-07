<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficePdoReportDraftStore;
use Brebo\Office\Documents\OfficeReportApprovalStore;

foreach ([
    'OfficeReportDraftStore',
    'OfficePdoReportDraftStore',
    'OfficeReportApproval',
    'OfficeReportApprovalStore'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

function blocked(string $label,callable $fn):void {
    try {
        $fn();
    } catch (RuntimeException $error) {
        check(
            $label,
            $error->getMessage()==='report_revision_locked'
        );
        return;
    }

    throw new RuntimeException($label.' FAIL');
}

$db=new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207',
    'root','',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

check(
    'ISOLATED_DATABASE',
    $db->query('SELECT DATABASE()')->fetchColumn()
        ==='brebo_report_studio_dev_20261207'
);

putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED=enabled');

$drafts=new OfficePdoReportDraftStore($db);
$approvals=new OfficeReportApprovalStore($db);

$draft=[
    'schema_version'=>1,
    'status'=>'draft',
    'chapters'=>[]
];

$report='LOCK-'.bin2hex(random_bytes(16));

$db->beginTransaction();

try {
    check(
        'FIRST_REVISION',
        $drafts->append(
            'project','12',$report,0,'7',$draft
        )===1
    );

    $approvals->submit(
        'project','12',$report,1,'7'
    );

    blocked(
        'SUBMITTED_REVISION_LOCKED',
        fn()=>$drafts->append(
            'project','12',$report,1,'7',$draft
        )
    );

    $approvals->review(
        'project','12',$report,1,'8',false,
        'Aanvulling vereist'
    );

    check(
        'REJECTED_REVISION_EDITABLE',
        $drafts->append(
            'project','12',$report,1,'7',$draft
        )===2
    );

    $approvals->submit(
        'project','12',$report,2,'7'
    );

    $approvals->review(
        'project','12',$report,2,'8',true
    );

    blocked(
        'APPROVED_REVISION_LOCKED',
        fn()=>$drafts->append(
            'project','12',$report,2,'7',$draft
        )
    );

    check(
        'APPROVED_REVISION_PRESERVED',
        $drafts->read(
            'project','12',$report
        )['revision']===2
    );

    check(
        'OUTER_TRANSACTION_PRESERVED',
        $db->inTransaction()
    );

    $db->rollBack();

    check(
        'ROLLBACK_VERIFIED',
        $drafts->read('project','12',$report)===null
    );

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED');
    putenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED');
}

echo "REPORT_TRANSACTIONAL_LOCK=PASS\n";
