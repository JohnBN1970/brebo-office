<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportApproval;

require_once __DIR__.'/../src/Documents/OfficeReportApproval.php';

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

$snapshot='{"title":"Bouwkundige expertise"}';

$submitted=OfficeReportApproval::submit(
    '7',3,$snapshot
);

check('SUBMITTED',
    $submitted['status']==='submitted');

check('REVISION_RECORDED',
    $submitted['revision']===3);

check('SNAPSHOT_HASH',
    $submitted['snapshot_hash']===hash('sha256',$snapshot));

blocked(
    'SELF_APPROVAL_BLOCKED',
    fn()=>OfficeReportApproval::review(
        $submitted,'7',3,$snapshot,true
    ),
    'four_eyes_required'
);

blocked(
    'CHANGED_REVISION_BLOCKED',
    fn()=>OfficeReportApproval::review(
        $submitted,'8',4,$snapshot,true
    ),
    'report_revision_changed'
);

blocked(
    'CHANGED_CONTENT_BLOCKED',
    fn()=>OfficeReportApproval::review(
        $submitted,'8',3,'changed',true
    ),
    'report_revision_changed'
);

blocked(
    'UNAPPROVED_ISSUANCE_BLOCKED',
    fn()=>OfficeReportApproval::assertIssuable(
        $submitted,3,$snapshot
    ),
    'report_not_approved'
);

blocked(
    'REJECTION_REASON_REQUIRED',
    fn()=>OfficeReportApproval::review(
        $submitted,'8',3,$snapshot,false
    ),
    'rejection_reason_required'
);

$rejected=OfficeReportApproval::review(
    $submitted,'8',3,$snapshot,false,
    'Aanvullende inspectie noodzakelijk'
);

check('REJECTION_RECORDED',
    $rejected['status']==='rejected');

blocked(
    'REJECTED_ISSUANCE_BLOCKED',
    fn()=>OfficeReportApproval::assertIssuable(
        $rejected,3,$snapshot
    ),
    'report_not_approved'
);

$approved=OfficeReportApproval::review(
    $submitted,'8',3,$snapshot,true
);

check('APPROVED',
    $approved['status']==='approved');

check('INDEPENDENT_REVIEWER',
    $approved['reviewed_by']==='8');

check('REVIEW_DATE_RECORDED',
    !empty($approved['reviewed_at']));

OfficeReportApproval::assertIssuable(
    $approved,3,$snapshot
);

check('APPROVED_ISSUANCE_ALLOWED',true);

blocked(
    'APPROVAL_REUSE_BLOCKED',
    fn()=>OfficeReportApproval::assertIssuable(
        $approved,4,$snapshot
    ),
    'report_revision_changed'
);

blocked(
    'CONTENT_TAMPERING_BLOCKED',
    fn()=>OfficeReportApproval::assertIssuable(
        $approved,3,'changed'
    ),
    'report_revision_changed'
);

blocked(
    'SECOND_REVIEW_BLOCKED',
    fn()=>OfficeReportApproval::review(
        $approved,'9',3,$snapshot,true
    ),
    'invalid_review_status'
);

echo "REPORT_APPROVAL=PASS\n";
