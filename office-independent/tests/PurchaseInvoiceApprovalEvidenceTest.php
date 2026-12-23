<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceApprovalEvidence.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceAuditVerifier.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceApprovalEvidence as Evidence;
use Brebo\Office\WorkingBudget\PurchaseInvoiceAuditVerifier as Audit;

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$label);
    }

    echo 'PASS: ',$label,PHP_EOL;
}

$a = [
    'invoice_line_id'=>101,
    'posting_id'=>201,
    'project_id'=>4,
    'order_id'=>301,
    'order_ref'=>'TEST-ORDER',
    'supplier_id'=>401,
    'amount_cents'=>400000,
    'source_document_id'=>501,
    'source_sha256'=>str_repeat('a',64),
    'source_reference'=>'invoice-line-1',
    'posting_source_hash'=>str_repeat('b',64),
    'verified_by'=>'1',
    'verified_at'=>'2026-12-23T12:00:00Z',
    'revision'=>1,
];

$snapshot = $a;

$snapshot['approval_evidence'] = [
    'version'=>Evidence::VERSION,
    'allocation_hash'=>Evidence::fingerprint($a),
    'actor'=>'1',
    'project_id'=>4,
    'permission'=>'write',
    'decision'=>'allowed',
    'checked_at'=>$a['verified_at'],
    'source'=>'server_evidence_transaction',
];

$event = [
    'entity_type'=>'invoice_allocation',
    'entity_id'=>101,
    'project_id'=>4,
    'event_type'=>'verified',
    'operator_id'=>'1',
    'reason'=>'Synthetic approval test',
    'previous_json'=>null,
    'snapshot_json'=>json_encode(
        $snapshot,JSON_THROW_ON_ERROR
    ),
    'created_at'=>$a['verified_at'],
];

check(
    Audit::matches($a,[$event]),
    'Existing audit contract preserved'
);

check(
    Audit::approvalRecorded($a,[$event]),
    'New approval evidence recognized'
);

$legacy = $event;
$legacy['snapshot_json'] = json_encode(
    $a,JSON_THROW_ON_ERROR
);

check(
    Audit::matches($a,[$legacy]),
    'Legacy audit remains readable'
);

check(
    !Audit::approvalRecorded($a,[$legacy]),
    'Legacy audit cannot establish authorization'
);

foreach ([
    'version'=>99,
    'actor'=>'2',
    'project_id'=>5,
    'permission'=>'read',
    'decision'=>'denied',
    'checked_at'=>'2026-12-24T12:00:00Z',
    'source'=>'client_request',
    'allocation_hash'=>str_repeat('0',64),
] as $field=>$value) {
    $changed = $snapshot;
    $changed['approval_evidence'][$field] = $value;

    $bad = $event;
    $bad['snapshot_json'] = json_encode(
        $changed,JSON_THROW_ON_ERROR
    );

    check(
        !Audit::approvalRecorded($a,[$bad]),
        'Invalid approval '.$field.' rejected'
    );
}

$changed = $a;
$changed['amount_cents']++;

check(
    !Audit::approvalRecorded($changed,[$event]),
    'Changed invoice amount rejected'
);

check(
    !Audit::approvalRecorded($a,[]),
    'Missing approval rejected'
);

check(
    !Audit::approvalRecorded($a,[$event,$event]),
    'Ambiguous approval rejected'
);

echo "PURCHASE_INVOICE_APPROVAL_EVIDENCE_TEST=PASS\n";
