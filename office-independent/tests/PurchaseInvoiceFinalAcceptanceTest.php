<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceBalance.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceForecastRelease.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceBalance;
use Brebo\Office\WorkingBudget\PurchaseInvoiceForecastRelease;

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}

$invoice1 = [
    'id'=>101,
    'kind'=>'invoice',
    'amount_cents'=>400000,
    'verified'=>true,
];

$invoice2 = [
    'id'=>102,
    'kind'=>'invoice',
    'amount_cents'=>300000,
    'verified'=>true,
];

$credit = [
    'id'=>103,
    'kind'=>'credit',
    'original_id'=>101,
    'amount_cents'=>100000,
    'verified'=>true,
];

foreach ([
    [[],1000000,0,'Order without invoice'],
    [[$invoice1],600000,400000,'First partial invoice'],
    [[$invoice1,$invoice2],300000,700000,'Second partial invoice'],
    [[$invoice1,$invoice2,$credit],400000,600000,'Credit invoice'],
] as [$docs,$open,$posted,$label]) {
    $r = PurchaseInvoiceBalance::calculate(
        1000000,$docs,false
    );

    check(
        $r['open_commitment_cents'] === $open,
        $label.' remaining commitment'
    );

    check(
        $r['matched_net_cents'] === $posted,
        $label.' net posted costs'
    );

    check(
        $open+$posted === 1000000,
        $label.' no duplicate costs'
    );
}

$r = PurchaseInvoiceBalance::calculate(
    1000000,
    [$invoice1,$invoice2,$credit],
    true
);

check(
    $r['open_commitment_cents'] === 0,
    'Closed order not reopened by credit'
);

$uncertain = $invoice1;
$uncertain['verified'] = false;

$r = PurchaseInvoiceBalance::calculate(
    1000000,[$uncertain],false
);

check(
    $r['open_commitment_cents'] === 1000000,
    'Uncertain invoice does not reduce commitment'
);

check(
    !$r['forecast_ready'],
    'Uncertain invoice blocks definitive forecast'
);

// Synthetic proof for pure-function acceptance only.
// These flags do not authorize any live operation.

$proof = array_fill_keys([
    'ledger_scope_complete',
    'ledger_totals_verified',
    'procurement_scope_complete',
    'procurement_totals_verified',
    'supplier_mapping_complete',
    'document_verification_complete',
    'allocation_audit_complete',
    'credit_history_complete',
    'credit_booking_supported',
    'consistent_snapshot',
],true);

$base = [
    'project_id'=>4,
    'review_count'=>0,
    'unmatched_purchase_cents'=>0,
    'posted_purchase_cents'=>600000,
    'matched_purchase_cents'=>600000,
    'provisional_open_cents'=>400000,
    'matching_complete'=>true,
    'credit_projection_valid'=>true,
    'credit_history_projection_valid'=>true,
    'credit_posting_count'=>1,
    'validated_credit_posting_count'=>1,
    'source_orders'=>[
        [
            'order_id'=>1,
            'awarded_cents'=>1000000,
        ],
    ],
    'orders'=>[
        [
            'order_id'=>1,
            'ordered_cents'=>1000000,
            'open_commitment_cents'=>400000,
        ],
    ],
];

$r = PurchaseInvoiceForecastRelease::apply(
    $base,$proof
);

check(
    $r['forecast_ready'] === true,
    'Complete synthetic evidence releases calculation'
);

check(
    $r['open_commitment_cents'] === 400000,
    'Verified remaining amount EUR 4000'
);

$bad = $base;
$bad['orders'][0]['order_id'] = 999;

$r = PurchaseInvoiceForecastRelease::apply(
    $bad,$proof
);

check(
    !$r['forecast_ready'],
    'Incorrect order identity blocks release'
);

$bad = $base;
$bad['validated_credit_posting_count'] = 0;

$r = PurchaseInvoiceForecastRelease::apply(
    $bad,$proof
);

check(
    !$r['forecast_ready'],
    'Incomplete credit history blocks release'
);

$badProof = $proof;
$badProof['allocation_audit_complete'] = false;

$r = PurchaseInvoiceForecastRelease::apply(
    $base,$badProof
);

check(
    !$r['forecast_ready'],
    'Missing audit evidence blocks release'
);

check(
    $r['open_commitment_cents'] === null,
    'Unverified amount not released'
);

echo "PURCHASE_INVOICE_FINAL_ACCEPTANCE=PASS\n";
