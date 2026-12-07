<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportApprovalService;
use Brebo\Office\Documents\OfficeReportApprovalHandler;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportApprovalAuthorization',
    'OfficeReportApproval',
    'OfficeReportApprovalStore',
    'OfficeReportApprovalService',
    'OfficeReportApprovalHandler'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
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
        $type==='project' && $id==='12'
        && in_array($actor,['7','8','9'],true)
        && (
            $action==='read'
            || ($actor==='7' && $action==='edit')
        )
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

$handler=new OfficeReportApprovalHandler(
    new OfficeReportApprovalService($db,$auth)
);

$report='HTTP-'.bin2hex(random_bytes(16));
$csrf=bin2hex(random_bytes(32));

putenv('OFFICE_TEST_REPORT_APPROVAL_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_APPROVAL_SCHEMA_VERIFIED=enabled');

try {
    $q=$db->prepare(
        'INSERT INTO office_report_draft_revisions
         (context_type,context_id,report_id,
          revision,actor_id,draft_json)
         VALUES (?,?,?,?,?,?)'
    );

    $q->execute([
        'project','12',$report,1,'7',
        '{"title":"HTTP regressietest","chapters":[]}'
    ]);

    $request=[
        'csrf'=>$csrf,
        'approval_action'=>'submit',
        'revision'=>'1'
    ];

    $call=static fn($actor,$post,$id='12') =>
        $handler->handle(
            $actor,'project',$id,$report,$post,$csrf
        );

    check('INVALID_CSRF_BLOCKED',
        $call('7',array_replace(
            $request,['csrf'=>'invalid']
        ))[0]===403
    );

    check('INVALID_ACTION_BLOCKED',
        $call('7',array_replace(
            $request,['approval_action'=>'delete']
        ))[0]===400
    );

    check('INVALID_REVISION_BLOCKED',
        $call('7',array_replace(
            $request,['revision'=>'0']
        ))[0]===400
    );

    check('UNAUTHORIZED_SUBMISSION_BLOCKED',
        $call('9',$request)[0]===403
    );

    check('AUTHORIZED_SUBMISSION',
        $call('7',$request)[0]===200
    );

    $review=array_replace(
        $request,['approval_action'=>'approve']
    );

    check('SELF_APPROVAL_BLOCKED',
        $call('7',$review)[0]===403
    );

    check('OTHER_PROJECT_BLOCKED',
        $call('8',$review,'13')[0]===403
    );

    check('UNAUTHORIZED_REVIEW_BLOCKED',
        $call('9',$review)[0]===403
    );

    check('EMPTY_REJECTION_BLOCKED',
        $call('8',array_replace(
            $review,['approval_action'=>'reject']
        ))[0]===400
    );

    check('READ_ONLY_REVIEWER_CAN_APPROVE',
        $call('8',$review)[0]===200
    );

    check('SECOND_APPROVAL_BLOCKED',
        $call('8',$review)[0]===409
    );

    check('TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    foreach ([
        'office_report_approvals',
        'office_report_draft_revisions'
    ] as $table) {
        $q=$db->prepare(
            "DELETE FROM $table
             WHERE context_type=? AND context_id=?
               AND report_id=?"
        );

        $q->execute(['project','12',$report]);
    }
}

echo "REPORT_APPROVAL_HTTP=PASS\n";
