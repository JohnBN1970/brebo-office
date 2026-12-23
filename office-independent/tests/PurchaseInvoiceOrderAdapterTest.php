<?php
declare(strict_types=1);

require_once __DIR__ .
    '/../src/WorkingBudget/PurchaseInvoiceOrderAdapter.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceOrderAdapter;

function check(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException('FAIL: '.$name);
    }
    echo "PASS: $name\n";
}

function line(int $id, int $amount): array
{
    return [
        'invoice_line_id'=>$id,
        'project_id'=>4,
        'supplier_id'=>12,
        'source'=>'office_financecenter',
        'status'=>'posted',
        'currency'=>'EUR',
        'vat_basis'=>'excluding',
        'amount_cents'=>$amount,
        'cost_type'=>'material',
    ];
}

function makeOrderLink(int $id, int $amount): array
{
    return [
        'invoice_line_id'=>$id,
        'order_id'=>10,
        'project_id'=>4,
        'amount_cents'=>$amount,
        'verified'=>true,
        'evidence_ref'=>'TEST-ORDER-10',
    ];
}

$orders = [[
    'order_id'=>10,
    'project_id'=>4,
    'supplier_id'=>12,
]];

$lines = [line(1,400000),line(2,300000)];
$links = [makeOrderLink(1,400000),makeOrderLink(2,300000)];

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,$lines,$links
);

check(
    $r['posted_actual_cents'] === 700000,
    'Canonical actuals'
);

check(
    $r['matched_by_order_cents'][10] === 700000,
    'Multiple invoices matched'
);

check(
    $r['matching_complete'],
    'All matches verified'
);

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,$lines,[$links[0]]
);

check(
    $r['posted_actual_cents'] === 700000 &&
    $r['unmatched_actual_cents'] === 300000 &&
    !$r['matching_complete'],
    'Unmatched cost retained'
);

$bad = $links[0];
$bad['verified'] = false;

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$lines[0]],[$bad]
);

check(
    $r['review_lines'][0]['reason'] === 'unverified_link',
    'Unverified match'
);

$bad = $links[0];
$bad['amount_cents'] = 1;

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$lines[0]],[$bad]
);

check(
    $r['review_lines'][0]['reason'] === 'amount_mismatch',
    'Amount mismatch'
);

$bad = $links[0];
$bad['project_id'] = 5;

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$lines[0]],[$bad]
);

check(
    $r['review_lines'][0]['reason'] === 'project_mismatch',
    'Project mismatch'
);

$badLine = $lines[0];
$badLine['supplier_id'] = 99;

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$badLine],[$links[0]]
);

check(
    $r['review_lines'][0]['reason'] === 'supplier_mismatch',
    'Supplier mismatch'
);

$bad = $links[0];
$bad['order_id'] = 999;

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$lines[0]],[$bad]
);

check(
    $r['review_lines'][0]['reason'] === 'unknown_order',
    'Unknown order'
);

$bad = $links[0];
$bad['evidence_ref'] = '';

$r = PurchaseInvoiceOrderAdapter::project(
    4,$orders,[$lines[0]],[$bad]
);

check(
    $r['review_lines'][0]['reason'] === 'missing_evidence',
    'Missing evidence'
);

$rejected = false;

try {
    PurchaseInvoiceOrderAdapter::project(
        4,$orders,$lines,[$links[0],$links[0]]
    );
} catch (InvalidArgumentException $e) {
    $rejected = true;
}

check($rejected,'Duplicate link rejected');

$rejected = false;

try {
    PurchaseInvoiceOrderAdapter::project(
        4,$orders,[$lines[0],$lines[0]],$links
    );
} catch (InvalidArgumentException $e) {
    $rejected = true;
}

check($rejected,'Duplicate invoice line rejected');

echo "PURCHASE_INVOICE_ORDER_ADAPTER_TEST=PASS\n";
