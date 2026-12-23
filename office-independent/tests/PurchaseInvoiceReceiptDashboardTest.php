<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptDashboard.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptProjection.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptReconciliation.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptDashboard;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptProjection;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptReconciliation;

function dashboardCheck(
    mixed $expected,
    mixed $actual,
    string $label
): void {
    if ($expected !== $actual) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$lines = [];

foreach ([10,20,30,40] as $id) {
    $lines[] = [
        'order_id'=>$id,
        'order_line_id'=>$id*10,
        'project_id'=>4,
        'quantity_milli'=>10000,
    ];
}

$receipts = [
    [
        'id'=>1,
        'order_line_id'=>100,
        'receipt_key'=>'R-1',
        'quantity_milli'=>10000,
    ],
    [
        'id'=>2,
        'order_line_id'=>200,
        'receipt_key'=>'R-2',
        'quantity_milli'=>4000,
    ],
    [
        'id'=>3,
        'order_line_id'=>400,
        'receipt_key'=>'R-3',
        'quantity_milli'=>12000,
    ],
];

$evidence =
    PurchaseInvoiceReceiptProjection::project(
        4,$lines,$receipts
    );

$financial = [
    'project_id'=>4,
    'awarded_cents'=>1000000,
    'posted_purchase_cents'=>600000,
    'provisional_open_cents'=>400000,
    'forecast_ready'=>false,
];

$snapshot =
    PurchaseInvoiceReceiptReconciliation::combine(
        4,$financial,$evidence
    );

$result =
    PurchaseInvoiceReceiptDashboard::project(
        $snapshot
    );

dashboardCheck(
    true,$result['available'],
    'Dashboard evidence available'
);

dashboardCheck(
    4,$result['order_count'],
    'Four issued orders'
);

dashboardCheck(
    1,$result['received_orders'],
    'Fully received order'
);

dashboardCheck(
    1,$result['partial_orders'],
    'Partially received order'
);

dashboardCheck(
    1,$result['pending_orders'],
    'Pending order'
);

dashboardCheck(
    1,$result['excess_orders'],
    'Excess delivery order'
);

dashboardCheck(
    1,$result['review_count'],
    'Excess delivery review'
);

dashboardCheck(
    'review_required',$result['status'],
    'Review status visible'
);

dashboardCheck(
    0,$result['receipt_cost_cents'],
    'No additional financial costs'
);

dashboardCheck(
    0,$result['commitment_adjustment_cents'],
    'No receipt commitment deduction'
);

dashboardCheck(
    400000,$snapshot['provisional_open_cents'],
    'Financial order commitment unchanged'
);

dashboardCheck(
    false,$snapshot['forecast_ready'],
    'Forecast remains protected'
);

dashboardCheck(
    false,$result['snapshot_verified'],
    'Snapshot not falsely verified'
);

$missing =
    PurchaseInvoiceReceiptDashboard::project([]);

dashboardCheck(
    false,$missing['available'],
    'Missing source not presented as zero'
);

$invalid = $snapshot;

$invalid['receipt_evidence']
    ['receipt_cost_cents'] = 100;

$blocked = false;

try {
    PurchaseInvoiceReceiptDashboard::project(
        $invalid
    );
} catch (DomainException $e) {
    $blocked = true;
}

dashboardCheck(
    true,$blocked,
    'Invalid financial adjustment rejected'
);

echo "PURCHASE_INVOICE_RECEIPT_DASHBOARD=PASS\n";
