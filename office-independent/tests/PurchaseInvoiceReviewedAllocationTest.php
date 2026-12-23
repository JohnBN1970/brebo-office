<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReviewRuntime.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReviewRuntime as Runtime;

function reviewedCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$hash = str_repeat('a',64);

$audit = [
    'invoice_line_id'=>101,
    'posting_id'=>1,
    'project_id'=>4,
    'supplier_id'=>7,
    'amount_cents'=>400000,
    'order_ref'=>'INK-10',
    'source_document_id'=>88,
    'source_sha256'=>$hash,
    'verified_by'=>'test-manager',
    'verified_at'=>'2026-12-23T12:00:00Z',
];

$structural = [
    'invoice_line_id'=>101,
    'posting_id'=>1,
    'project_id'=>4,
    'supplier_id'=>7,
    'amount_cents'=>400000,
    'order_ref'=>'INK-10',
    'document_id'=>88,
    'document_sha256'=>$hash,
    'reviewed_by'=>'test-manager',
    'reviewed_at'=>'2026-12-23T12:00:00Z',
    'structural_checks_passed'=>true,
    'reviewed'=>false,
];

$r = Runtime::reviewedAllocations(
    [$audit],[$structural]
);

reviewedCheck(
    $r[0]['reviewed'] === true,
    'Audited and structurally checked allocation'
);

$r = Runtime::reviewedAllocations(
    [],[$structural]
);

reviewedCheck(
    $r[0]['reviewed'] === false,
    'Missing audit blocks matching'
);

foreach ([
    'posting_id'=>99,
    'project_id'=>99,
    'supplier_id'=>99,
    'amount_cents'=>500000,
    'order_ref'=>'INK-99',
    'document_id'=>99,
    'document_sha256'=>str_repeat('b',64),
    'reviewed_by'=>'other-operator',
    'reviewed_at'=>'changed',
    'structural_checks_passed'=>false,
] as $key=>$value) {
    $changed = $structural;
    $changed[$key] = $value;

    $r = Runtime::reviewedAllocations(
        [$audit],[$changed]
    );

    reviewedCheck(
        $r[0]['reviewed'] === false,
        'Changed '.$key.' blocks matching'
    );
}

echo "PURCHASE_INVOICE_REVIEWED_ALLOCATION_TEST=PASS\n";
