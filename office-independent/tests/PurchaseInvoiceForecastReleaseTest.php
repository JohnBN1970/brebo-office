<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceForecastRelease.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceForecastRelease;

function releaseCheck(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$proof = [
    'ledger_scope_complete'=>true,
    'ledger_totals_verified'=>true,
    'procurement_scope_complete'=>true,
    'procurement_totals_verified'=>true,
    'supplier_mapping_complete'=>true,
    'document_verification_complete'=>true,
    'allocation_audit_complete'=>true,
    'credit_history_complete'=>true,
    'credit_booking_supported'=>true,
    'consistent_snapshot'=>true,
];

$financial = [
    'project_id'=>4,
    'awarded_cents'=>1000000,
    'posted_purchase_cents'=>600000,
    'matched_purchase_cents'=>600000,
    'unmatched_purchase_cents'=>0,
    'provisional_open_cents'=>400000,
    'review_count'=>0,
    'matching_complete'=>true,
    'credit_projection_valid'=>true,
    'orders'=>[
        [
            'order_id'=>10,
            'open_commitment_cents'=>400000,
        ],
    ],
];

$result =
    PurchaseInvoiceForecastRelease::apply(
        $financial,$proof
    );

releaseCheck(
    $result['forecast_ready'] === true,
    'Complete evidence releases forecast'
);

releaseCheck(
    $result['automatic_order_amount'] === true,
    'Automatic order amount enabled'
);

releaseCheck(
    $result['open_commitment_cents'] === 400000,
    'Automatic remaining order EUR 4000'
);

releaseCheck(
    $result['posted_purchase_cents'] === 600000,
    'Posted costs unchanged'
);

releaseCheck(
    $result['state'] === 'reconciled',
    'Verified reconciliation state'
);

foreach ($proof as $key=>$value) {
    $incomplete = $proof;
    $incomplete[$key] = false;

    $result =
        PurchaseInvoiceForecastRelease::apply(
            $financial,$incomplete
        );

    releaseCheck(
        $result['forecast_ready'] === false &&
        $result['open_commitment_cents'] === null &&
        $result['automatic_order_amount'] === false,
        'Missing proof blocks release: '.$key
    );
}

$uncertain = $financial;
$uncertain['review_count'] = 1;

$result =
    PurchaseInvoiceForecastRelease::apply(
        $uncertain,$proof
    );

releaseCheck(
    $result['forecast_ready'] === false,
    'Uncertain invoice requires review'
);

$unmatched = $financial;
$unmatched['unmatched_purchase_cents'] = 100000;
$unmatched['matched_purchase_cents'] = 500000;

$result =
    PurchaseInvoiceForecastRelease::apply(
        $unmatched,$proof
    );

releaseCheck(
    $result['forecast_ready'] === false,
    'Unmatched invoice blocks automation'
);

$wrong = $financial;
$wrong['provisional_open_cents'] = 500000;

$result =
    PurchaseInvoiceForecastRelease::apply(
        $wrong,$proof
    );

releaseCheck(
    $result['forecast_ready'] === false,
    'Incorrect order total rejected'
);

$zero = $financial;
$zero['posted_purchase_cents'] = 1000000;
$zero['matched_purchase_cents'] = 1000000;
$zero['provisional_open_cents'] = 0;
$zero['orders'][0]['open_commitment_cents'] = 0;

$result =
    PurchaseInvoiceForecastRelease::apply(
        $zero,$proof
    );

releaseCheck(
    $result['forecast_ready'] === true &&
    $result['open_commitment_cents'] === 0,
    'Fully invoiced order has verified zero balance'
);

$invalid = $financial;
$invalid['credit_projection_valid'] = false;

$result =
    PurchaseInvoiceForecastRelease::apply(
        $invalid,$proof
    );

releaseCheck(
    $result['forecast_ready'] === false,
    'Invalid credit projection blocks release'
);

$missing = $financial;
unset($missing['orders']);

$result =
    PurchaseInvoiceForecastRelease::apply(
        $missing,$proof
    );

releaseCheck(
    $result['forecast_ready'] === false,
    'Missing order evidence blocks release'
);

echo "PURCHASE_INVOICE_FORECAST_RELEASE=PASS\n";
