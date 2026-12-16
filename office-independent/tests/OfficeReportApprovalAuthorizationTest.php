<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportApprovalAuthorization;
use Brebo\Office\Documents\OfficeReportRevisionProtection;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportApprovalAuthorization',
    'OfficeReportRevisionProtection'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

function blocked(string $label,callable $operation):void {
    try {
        $operation();
    } catch (RuntimeException $error) {
        check($label,true);
        return;
    }

    throw new RuntimeException($label.' FAIL');
}

$gate=new OfficeReportContextGate(
    static fn($actor,$type,$id,$action):bool =>
        in_array($actor,['7','8','9'],true)
        && $type==='project'
        && $id==='12'
        && (
            $action==='read'
            || ($actor==='7' && $action==='edit')
            || ($actor==='9' && $action==='export')
        )
);

$auth=new OfficeReportApprovalAuthorization(
    $gate,
    static fn($actor,$permission,$type,$id):bool =>
        match ($permission) {
            'report.submit'=>$actor==='7',
            'report.review'=>$actor==='8',
            'report.issue'=>$actor==='9',
            default=>false
        }
);

$auth->requireAccess('7','project','12','submit');
check('AUTHORIZED_SUBMISSION',true);

$auth->requireAccess('8','project','12','review');
check('AUTHORIZED_REVIEW',true);

$auth->requireAccess('9','project','12','issue');
check('AUTHORIZED_ISSUANCE',true);

blocked(
    'AUTHOR_REVIEW_DENIED',
    fn()=>$auth->requireAccess('7','project','12','review')
);

blocked(
    'REVIEWER_ISSUANCE_DENIED',
    fn()=>$auth->requireAccess('8','project','12','issue')
);

blocked(
    'OTHER_PROJECT_DENIED',
    fn()=>$auth->requireAccess('8','project','13','review')
);

blocked(
    'UNKNOWN_ACTOR_DENIED',
    fn()=>$auth->requireAccess('99','project','12','review')
);

blocked(
    'UNKNOWN_ACTION_DENIED',
    fn()=>$auth->requireAccess('8','project','12','delete')
);

blocked(
    'AUTHOR_SELF_APPROVAL',
    fn()=>OfficeReportApprovalAuthorization::
        requireIndependentReviewer('7','7','9')
);

blocked(
    'SUBMITTER_SELF_APPROVAL',
    fn()=>OfficeReportApprovalAuthorization::
        requireIndependentReviewer('9','7','9')
);

OfficeReportApprovalAuthorization::
    requireIndependentReviewer('8','7','9');

check('INDEPENDENT_REVIEWER_ALLOWED',true);

foreach (['submitted','approved','issued','unknown'] as $status) {
    blocked(
        'REVISION_LOCK_'.strtoupper($status),
        fn()=>OfficeReportRevisionProtection::
            assertEditable($status)
    );
}

OfficeReportRevisionProtection::assertEditable(null);
check('CONCEPT_EDIT_ALLOWED',true);

OfficeReportRevisionProtection::assertEditable('rejected');
check('REJECTED_EDIT_ALLOWED',true);

OfficeReportRevisionProtection::assertNewRevision(3,3,4);
check('NEXT_REVISION_ALLOWED',true);

blocked(
    'STALE_REVISION_BLOCKED',
    fn()=>OfficeReportRevisionProtection::
        assertNewRevision(3,2,4)
);

blocked(
    'OVERWRITE_BLOCKED',
    fn()=>OfficeReportRevisionProtection::
        assertNewRevision(3,3,3)
);

echo "REPORT_APPROVAL_AUTHORIZATION=PASS\n";
