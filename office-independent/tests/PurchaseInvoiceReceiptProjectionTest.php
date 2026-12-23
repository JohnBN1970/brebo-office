<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptProjection.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceBalance.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptProjection;
use Brebo\Office\WorkingBudget\PurchaseInvoiceBalance;

function receiptCheck(
    mixed $expected,
    mixed $actual,
    string $label
): void {
    if ($expected !== $actual) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

function receiptBlocked(
    Closure $action,
    string $label
): void {
    try {
        $action();
    } catch (DomainException $e) {
        echo "PASS: ".$label.PHP_EOL;
        return;
    }

    throw new RuntimeException($label);
}

$orders = [
    [
        'order_id'=>10,
        'order_line_id'=>100,
        'project_id'=>4,
        'quantity_milli'=>10000,
    ],
];

$r1 = [
    'id'=>1,
    'order_line_id'=>100,
    'receipt_key'=>'receipt-1',
    'quantity_milli'=>4000,
];

$r2 = [
    'id'=>2,
    'order_line_id'=>100,
    'receipt_key'=>'receipt-2',
    'quantity_milli'=>6000,
];

$empty = PurchaseInvoiceReceiptProjection::project(
    4,$orders,[]
);

receiptCheck(
    'not_received',
    $empty['lines'][100]['status'],
    'Order without receipt'
);

$partial = PurchaseInvoiceReceiptProjection::project(
    4,$orders,[$r1]
);

receiptCheck(
    4000,
    $partial['lines'][100]['received_quantity_milli'],
    'Partial receipt'
);

receiptCheck(
    6000,
    $partial['lines'][100]['remaining_quantity_milli'],
    'Remaining delivery quantity'
);

$full = PurchaseInvoiceReceiptProjection::project(
    4,$orders,[$r1,$r2]
);

receiptCheck(
    'received',
    $full['lines'][100]['status'],
    'Full receipt'
);

receiptCheck(
    0,$full['receipt_cost_cents'],
    'Receipt creates no additional financial cost'
);

receiptCheck(
    0,$full['commitment_adjustment_cents'],
    'Receipt does not reduce order commitment'
);

receiptCheck(
    false,$full['financial_booking_created'],
    'No duplicate financial posting'
);

$balance = PurchaseInvoiceBalance::calculate(
    1000000,[]
);

receiptCheck(
    1000000,
    $balance['open_commitment_cents'],
    'Fully received but not invoiced remains committed'
);

$balance = PurchaseInvoiceBalance::calculate(
    1000000,
    [
        [
            'id'=>101,
            'kind'=>'invoice',
            'amount_cents'=>400000,
            'verified'=>true,
        ],
        [
            'id'=>102,
            'kind'=>'invoice',
            'amount_cents'=>300000,
            'verified'=>true,
        ],
        [
            'id'=>103,
            'kind'=>'credit',
            'original_id'=>101,
            'amount_cents'=>100000,
            'verified'=>true,
        ],
    ]
);

receiptCheck(
    400000,
    $balance['open_commitment_cents'],
    'Invoices and credit determine remaining order'
);

receiptCheck(
    600000,
    $balance['matched_net_cents'],
    'Net invoiced amount'
);

$extra = $r2;
$extra['quantity_milli'] = 7000;

$excess = PurchaseInvoiceReceiptProjection::project(
    4,$orders,[$r1,$extra]
);

receiptCheck(
    1000,
    $excess['lines'][100]['excess_quantity_milli'],
    'Excess delivery separately identified'
);

receiptCheck(
    1,$excess['review_count'],
    'Excess delivery requires review'
);

$unknown = $r1;
$unknown['order_line_id'] = 999;

$review = PurchaseInvoiceReceiptProjection::project(
    4,$orders,[$unknown]
);

receiptCheck(
    1,$review['review_count'],
    'Unknown order line requires review'
);

receiptBlocked(
    fn()=>PurchaseInvoiceReceiptProjection::project(
        4,$orders,[$r1,$r1]
    ),
    'Duplicate receipt blocked'
);

$duplicateKey = $r2;
$duplicateKey['receipt_key'] = $r1['receipt_key'];

receiptBlocked(
    fn()=>PurchaseInvoiceReceiptProjection::project(
        4,$orders,[$r1,$duplicateKey]
    ),
    'Duplicate receipt key blocked'
);

receiptBlocked(
    fn()=>PurchaseInvoiceReceiptProjection::project(
        5,$orders,[$r1]
    ),
    'Foreign project blocked'
);

echo "PURCHASE_INVOICE_RECEIPT_PROJECTION=PASS\n";
