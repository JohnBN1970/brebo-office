<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportApprovalService;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportApproval',
    'OfficeReportApprovalAuthorization',
    'OfficeReportApprovalStore',
    'OfficeReportApprovalService'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

function blocked(
    string $label,
    callable $operation,
    string $expected
):void {
    try {
        $operation();
    } catch (RuntimeException|InvalidArgumentException $error) {
        check($label,$error->getMessage()===$expected);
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

$gate=new OfficeReportContextGate(
    static fn($actor,$type,$id,$action):bool =>
        $type==='project'
        && $id==='12'
        && in_array($actor,['7','8','9'],true)
        && in_array($action,['read','edit'],true)
);

$auth=new OfficeReportApprovalAuthorization(
    $gate,
    static fn($actor,$permission,$type,$id):bool =>
        match ($permission) {
            'report.submit'=>$actor==='7',
            'report.review'=>in_array($actor,['7','8'],true),
            default=>false
        }
);

$service=new OfficeReportApprovalService($db,$auth);

$report='APPROVAL-'.bin2hex(random_bytes(16));

putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED=disabled');

blocked(
    'DISABLED_FEATURE_BLOCKED',
    fn()=>$service->submit('7','project','12',$report,1),
    'report_approval_disabled'
);

putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED=enabled');

try {
    $insert=$db->prepare(
        'INSERT INTO office_report_draft_revisions
         (
            context_type,context_id,report_id,
            revision,actor_id,draft_json
         )
         VALUES (?,?,?,?,?,?)'
    );

    $insert->execute([
        'project','12',$report,1,'7',
        '{"title":"Test rapportage","chapters":[]}'
    ]);

    blocked(
        'UNAUTHORIZED_SUBMISSION',
        fn()=>$service->submit(
            '9','project','12',$report,1
        ),
        'approval_access_denied'
    );

    blocked(
        'DEAL_APPROVAL_BLOCKED',
        fn()=>$service->submit(
            '7','deal','12',$report,1
        ),
        'approval_access_denied'
    );

    $submitted=$service->submit(
        '7','project','12',$report,1
    );

    check(
        'AUTHORIZED_SUBMISSION',
        $submitted['status']==='submitted'
    );

    blocked(
        'UNAUTHORIZED_REVIEW',
        fn()=>$service->review(
            '9','project','12',$report,1,true
        ),
        'approval_access_denied'
    );

    blocked(
        'SELF_REVIEW_BLOCKED',
        fn()=>$service->review(
            '7','project','12',$report,1,true
        ),
        'four_eyes_required'
    );

    blocked(
        'EMPTY_REJECTION_BLOCKED',
        fn()=>$service->review(
            '8','project','12',$report,1,false
        ),
        'rejection_reason_required'
    );

    check(
        'FAILED_REVIEW_TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

    $approved=$service->review(
        '8','project','12',$report,1,true,
        'Technisch gecontroleerd'
    );

    check(
        'INDEPENDENT_APPROVAL',
        $approved['status']==='approved'
        && $approved['reviewed_by']==='8'
    );

    check(
        'SUCCESS_TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

    $query=$db->prepare(
        'SELECT status FROM office_report_approvals
         WHERE context_type=? AND context_id=?
           AND report_id=? AND revision=?'
    );

    $query->execute(['project','12',$report,1]);

    check(
        'APPROVAL_COMMITTED',
        $query->fetchColumn()==='approved'
    );

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    foreach ([
        'office_report_approvals',
        'office_report_draft_revisions'
    ] as $table) {
        $delete=$db->prepare(
            "DELETE FROM $table
             WHERE context_type=?
               AND context_id=?
               AND report_id=?"
        );

        $delete->execute(['project','12',$report]);
    }

    putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED');
    putenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED');
}

echo "REPORT_APPROVAL_SERVICE=PASS\n";
