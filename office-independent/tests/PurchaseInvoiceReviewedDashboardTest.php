<?php
declare(strict_types=1);

require_once __DIR__.'/PurchaseInvoiceProjectServiceTest.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReviewRuntime.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReviewRuntime;

$hash = str_repeat('a',64);

$sources = [
    'project_id'=>4,
    'postings'=>[
        projectPosting(1,400000),
        projectPosting(2,300000),
    ],
    'procurement_rows'=>[projectOrder()],
    'supplier_map'=>[70=>7],
];

$review = [
    'audit_consistent'=>true,
    'review_lines'=>[],
    'allocations'=>[],
    'documents'=>[
        88=>[
            'document_id'=>88,
            'project_id'=>4,
            'sha256'=>$hash,
            'integrity_verified'=>true,
        ],
    ],
];

foreach ([101=>400000,102=>300000] as $id=>$amount) {
    $review['allocations'][] = [
        'invoice_line_id'=>$id,
        'posting_id'=>$id-100,
        'project_id'=>4,
        'supplier_id'=>7,
        'amount_cents'=>$amount,
        'order_ref'=>'INK-10',
        'document_id'=>88,
        'document_sha256'=>$hash,
        'reviewed'=>true,
        'structural_checks_passed'=>true,
    ];
}

$r = PurchaseInvoiceReviewRuntime::dashboardProjection(
    4,$sources,$review
);

projectCheck(
    700000,
    $r['matched_purchase_cents'],
    'Reviewed invoices automatically matched'
);

projectCheck(
    300000,
    $r['provisional_open_cents'],
    'Remaining order automatically calculated'
);

projectCheck(
    1000000,
    $r['provisional_purchase_exposure_cents'],
    'No duplicate costs'
);

projectCheck(
    2,
    $r['reviewed_allocation_count'],
    'Two reviewed allocations'
);

projectCheck(
    false,
    $r['forecast_ready'],
    'Final forecast remains protected'
);

$invalid = $review;
$invalid['audit_consistent'] = false;

$r = PurchaseInvoiceReviewRuntime::dashboardProjection(
    4,$sources,$invalid
);

projectCheck(
    0,
    $r['matched_purchase_cents'],
    'Invalid audit blocks automatic matching'
);

projectCheck(
    1000000,
    $r['provisional_open_cents'],
    'Unverified order remains open'
);

$invalid = $review;
$invalid['documents'][88]['sha256'] =
    str_repeat('b',64);

$r = PurchaseInvoiceReviewRuntime::dashboardProjection(
    4,$sources,$invalid
);

projectCheck(
    0,
    $r['reviewed_allocation_count'],
    'Changed document blocks matching'
);

echo "PURCHASE_INVOICE_REVIEWED_DASHBOARD_TEST=PASS\n";
