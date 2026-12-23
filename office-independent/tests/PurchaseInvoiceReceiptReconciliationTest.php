<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptReconciliation.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptProjection.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptReconciliation;
use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptProjection;

function combinedCheck(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$financial = [
    'project_id'=>4,
    'awarded_cents'=>1000000,
    'posted_purchase_cents'=>600000,
    'matched_purchase_cents'=>600000,
    'provisional_open_cents'=>400000,
    'open_commitment_cents'=>null,
    'forecast_ready'=>false,
    'finance_complete'=>false,
    'procurement_complete'=>false,
];

$orderLines = [
    [
        'order_id'=>10,
        'order_line_id'=>100,
        'project_id'=>4,
        'quantity_milli'=>10000,
    ],
];

$receipts =
    PurchaseInvoiceReceiptProjection::project(
        4,
        $orderLines,
        [
            [
                'id'=>1,
                'order_line_id'=>100,
                'receipt_key'=>'R-001',
                'quantity_milli'=>10000,
            ],
        ]
    );

$result =
    PurchaseInvoiceReceiptReconciliation::combine(
        4,$financial,$receipts
    );

foreach ($financial as $key=>$value) {
    combinedCheck(
        $result[$key] === $value,
        'Financial field unchanged: '.$key
    );
}

combinedCheck(
    $result['receipt_evidence']
        ['lines'][100]['status'] === 'received',
    'Receipt evidence attached'
);

combinedCheck(
    $result['receipt_evidence']
        ['receipt_cost_cents'] === 0,
    'No duplicate receipt costs'
);

combinedCheck(
    $result['provisional_open_cents'] === 400000,
    'Open order remains EUR 4000'
);

combinedCheck(
    $result['forecast_ready'] === false,
    'Incomplete forecast remains blocked'
);

$invalid = $receipts;
$invalid['receipt_cost_cents'] = 100000;

$blocked = false;

try {
    PurchaseInvoiceReceiptReconciliation::combine(
        4,$financial,$invalid
    );
} catch (DomainException $e) {
    $blocked = true;
}

combinedCheck(
    $blocked,
    'Receipt cost contamination rejected'
);

$invalid = $receipts;
$invalid['project_id'] = 5;

$blocked = false;

try {
    PurchaseInvoiceReceiptReconciliation::combine(
        4,$financial,$invalid
    );
} catch (DomainException $e) {
    $blocked = true;
}

combinedCheck(
    $blocked,
    'Foreign project evidence rejected'
);

echo "PURCHASE_INVOICE_RECEIPT_RECONCILIATION=PASS\n";
