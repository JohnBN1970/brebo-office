<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportApprovalStore;

require_once __DIR__.'/../src/Documents/OfficeReportApproval.php';
require_once __DIR__.'/../src/Documents/OfficeReportApprovalStore.php';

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

$store=new OfficeReportApprovalStore($db);

$report='TEST-'.bin2hex(random_bytes(16));
$snapshot='{"title":"Test rapportage","chapters":[]}';

blocked(
    'TRANSACTION_REQUIRED',
    fn()=>$store->submit('project','12',$report,1,'7'),
    'transaction_required'
);

$db->beginTransaction();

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
        'project','12',$report,1,'7',$snapshot
    ]);

    $submission=$store->submit(
        'project','12',$report,1,'7'
    );

    check(
        'SUBMISSION_PERSISTED',
        $submission['status']==='submitted'
    );

    blocked(
        'SELF_APPROVAL_BLOCKED',
        fn()=>$store->review(
            'project','12',$report,1,'7',true
        ),
        'four_eyes_required'
    );

    blocked(
        'OTHER_PROJECT_BLOCKED',
        fn()=>$store->review(
            'project','13',$report,1,'8',true
        ),
        'report_revision_changed'
    );

    blocked(
        'EMPTY_REJECTION_BLOCKED',
        fn()=>$store->review(
            'project','12',$report,1,'8',false
        ),
        'rejection_reason_required'
    );

    $approval=$store->review(
        'project','12',$report,1,'8',true,
        'Technisch gecontroleerd'
    );

    check(
        'INDEPENDENT_APPROVAL',
        $approval['status']==='approved'
        && $approval['reviewed_by']==='8'
    );

    $query=$db->prepare(
        'SELECT * FROM office_report_approvals
         WHERE context_type=?
           AND context_id=?
           AND report_id=?
           AND revision=?'
    );

    $query->execute(['project','12',$report,1]);

    $saved=$query->fetch(PDO::FETCH_ASSOC);

    check('APPROVAL_PERSISTED',
        $saved['status']==='approved');

    check('HASH_PERSISTED',
        $saved['snapshot_hash']===hash('sha256',$snapshot));

    check('REVIEWER_PERSISTED',
        $saved['reviewed_by']==='8');

    check('REVIEW_DATE_PERSISTED',
        !empty($saved['reviewed_at']));

    blocked(
        'SECOND_REVIEW_BLOCKED',
        fn()=>$store->review(
            'project','12',$report,1,'9',true
        ),
        'invalid_review_status'
    );

    $insert->execute([
        'project','12',$report,2,'7',
        '{"title":"Gewijzigde rapportage","chapters":[]}'
    ]);

    blocked(
        'OLD_REVISION_BLOCKED',
        fn()=>$store->submit(
            'project','12',$report,1,'7'
        ),
        'report_revision_changed'
    );

    $db->rollBack();

    $query->execute(['project','12',$report,1]);

    check(
        'TEST_ROLLBACK',
        $query->fetch(PDO::FETCH_ASSOC)===false
    );

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

echo "REPORT_APPROVAL_STORE=PASS\n";
