<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCreditSource.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReconciliation.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCreditSource;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReconciliation;
use Brebo\Office\Finance\Center\Amounts;

function chainCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$orders = [
    [
        'order_id'=>301,
        'project_id'=>4,
        'supplier_id'=>20,
        'awarded_cents'=>1000000,
        'closed'=>false,
    ],
];

$lines = [];
$links = [];
$postings = [];

foreach ([501=>400000,502=>300000] as $id=>$amount) {
    $postingId = $id+1000;

    $lines[] = [
        'invoice_line_id'=>$id,
        'posting_id'=>$postingId,
        'project_id'=>4,
        'supplier_id'=>20,
        'status'=>'posted',
        'source'=>'office_financecenter',
        'currency'=>'EUR',
        'vat_basis'=>'excluding',
        'amount_cents'=>$amount,
        'cost_type'=>'material',
    ];

    $links[] = [
        'invoice_line_id'=>$id,
        'project_id'=>4,
        'order_id'=>301,
        'supplier_id'=>20,
        'amount_cents'=>$amount,
        'verified'=>true,
        'evidence_ref'=>'test-document:'.$id,
    ];

    $postings[] = [
        'id'=>$postingId,
        'source_kind'=>'purchase',
        'status'=>'booked',
        'source_hash'=>str_repeat('a',64),
        'lines'=>[
            [
                'id'=>$id,
                'office_project_id'=>4,
                'net_cents'=>$amount,
            ],
        ],
    ];
}

$snapshot = [
    'original_posting_id'=>1501,
    'original_source_hash'=>str_repeat('a',64),
    'supplier_id'=>20,
    'currency'=>'EUR',
    'credit_line_references'=>[601=>501],
];

$credit = [
    'id'=>1601,
    'source_id'=>1501,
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

$r = PurchaseInvoiceReconciliation::project(
    4,$orders,[],[],[],false
);

chainCheck(
    $r['provisional_open_cents'] === 1000000,
    'Uninvoiced order: EUR 10000'
);

$r = PurchaseInvoiceReconciliation::project(
    4,$orders,[$lines[0]],[$links[0]],[],false
);

chainCheck(
    $r['provisional_open_cents'] === 600000,
    'First partial invoice: EUR 6000 open'
);

$r = PurchaseInvoiceReconciliation::project(
    4,$orders,$lines,$links,[],false
);

chainCheck(
    $r['provisional_open_cents'] === 300000,
    'Second partial invoice: EUR 3000 open'
);

$source = PurchaseInvoiceCreditSource::project(
    4,[...$postings,$credit],$links
);

chainCheck(
    count($source['credits']) === 1,
    'Canonical credit projected'
);

$r = PurchaseInvoiceReconciliation::project(
    4,$orders,$lines,$links,
    $source['credits'],false
);

chainCheck(
    $r['matched_net_cents'] === 600000,
    'Net invoiced amount EUR 6000'
);

chainCheck(
    $r['provisional_open_cents'] === 400000,
    'Credit reopens EUR 1000 commitment'
);

chainCheck(
    $r['matched_net_cents']
        + $r['provisional_open_cents']
        === 1000000,
    'No duplicate procurement costs'
);

chainCheck(
    $r['forecast_ready'] === false,
    'Incomplete sources remain provisional'
);

$closed = $orders;
$closed[0]['closed'] = true;

$r = PurchaseInvoiceReconciliation::project(
    4,$closed,$lines,$links,
    $source['credits'],false
);

chainCheck(
    $r['provisional_open_cents'] === 0,
    'Closed order not automatically reopened'
);

$unmatched = PurchaseInvoiceCreditSource::project(
    4,[...$postings,$credit],[]
);

chainCheck(
    count($unmatched['review_lines']) === 1 &&
    $unmatched['credits'] === [],
    'Uncertain credit separated for review'
);

$reversed = $credit;
$reversed['status'] = 'reversed';

$source = PurchaseInvoiceCreditSource::project(
    4,[...$postings,$reversed],$links
);

$r = PurchaseInvoiceReconciliation::project(
    4,$orders,$lines,$links,
    $source['credits'],false
);

chainCheck(
    $r['provisional_open_cents'] === 300000,
    'Reversed credit does not affect commitment'
);

echo "PURCHASE_INVOICE_CREDIT_CHAIN_TEST=PASS\n";
