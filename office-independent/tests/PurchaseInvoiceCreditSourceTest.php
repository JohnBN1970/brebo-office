<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCreditSource.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCreditSource as Source;
use Brebo\Office\Finance\Center\Amounts;

function creditSourceCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$original = [
    'id'=>101,
    'source_kind'=>'purchase',
    'status'=>'booked',
    'source_hash'=>str_repeat('a',64),
    'lines'=>[
        [
            'id'=>501,
            'office_project_id'=>4,
            'net_cents'=>400000,
        ],
    ],
];

$snapshot = [
    'original_posting_id'=>101,
    'original_source_hash'=>$original['source_hash'],
    'supplier_id'=>20,
    'currency'=>'EUR',
    'credit_line_references'=>[601=>501],
];

$credit = [
    'id'=>201,
    'source_id'=>101,
    'source_kind'=>'purchase_credit',
    'status'=>'booked',
    'snapshot_json'=>json_encode($snapshot),
    'source_hash'=>Amounts::hash($snapshot),
    'lines'=>[
        [
            'id'=>601,
            'office_project_id'=>4,
            'net_cents'=>-100000,
        ],
    ],
];

$link = [
    'invoice_line_id'=>501,
    'project_id'=>4,
    'order_id'=>301,
    'supplier_id'=>20,
    'amount_cents'=>400000,
    'verified'=>true,
];

$r = Source::project(
    4,[$original,$credit],[$link]
);

creditSourceCheck(
    count($r['credits']) === 1,
    'Booked credit recognized'
);

creditSourceCheck(
    $r['credits'][0]['amount_cents'] === 100000,
    'Credit amount normalized'
);

creditSourceCheck(
    $r['credits'][0]['order_id'] === 301,
    'Original purchase order retained'
);

creditSourceCheck(
    $r['credits'][0]['original_id'] === 501,
    'Original invoice line retained'
);

creditSourceCheck(
    $r['review_lines'] === [],
    'Verified credit needs no additional matching'
);

$r = Source::project(
    4,[$original,$credit],[]
);

creditSourceCheck(
    $r['credits'] === [] &&
    count($r['review_lines']) === 1,
    'Unmatched credit sent to review'
);

$invalid = $credit;
$invalid['source_hash'] = str_repeat('b',64);

$r = Source::project(
    4,[$original,$invalid],[$link]
);

creditSourceCheck(
    $r['credits'] === [],
    'Invalid snapshot blocked'
);

$invalid = $credit;
$invalid['lines'][0]['net_cents'] = -500000;

$r = Source::project(
    4,[$original,$invalid],[$link]
);

creditSourceCheck(
    $r['credits'] === [],
    'Excessive credit blocked'
);

$reversed = $credit;
$reversed['status'] = 'reversed';

$r = Source::project(
    4,[$original,$reversed],[$link]
);

creditSourceCheck(
    $r['credits'] === [],
    'Reversed credit excluded'
);

$r = Source::project(
    4,[$credit],[$link]
);

creditSourceCheck(
    $r['credits'] === [],
    'Missing original posting blocked'
);

$r = Source::project(
    4,[$original,$credit],[$link]
);

creditSourceCheck(
    $r['forecast_ready'] === false,
    'Incomplete history remains provisional'
);

echo "PURCHASE_INVOICE_CREDIT_SOURCE_TEST=PASS\n";
