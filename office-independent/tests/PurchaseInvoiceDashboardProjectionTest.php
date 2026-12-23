<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDashboardProjection.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardProjection;

function dashboardCheck(
    $expected,
    $actual,
    string $name
): void {
    if ($expected !== $actual) {
        throw new RuntimeException(
            $name.' expected '.var_export($expected, true).
            ' got '.var_export($actual, true)
        );
    }

    echo "PASS: $name\n";
}

$r = PurchaseInvoiceDashboardProjection::project(
    2000000,
    2500000,
    1000000,
    null
);

dashboardCheck(
    'unavailable',
    $r['state'],
    'Missing source remains unavailable'
);

dashboardCheck(
    false,
    $r['automatic'],
    'No automatic order value without source'
);

$source = [
    'awarded_cents' => 1000000,
    'posted_purchase_cents' => 700000,
    'matched_purchase_cents' => 700000,
    'unmatched_purchase_cents' => 0,
    'provisional_open_cents' => 300000,
    'open_commitment_cents' => 300000,
    'forecast_ready' => true,
    'finance_complete' => true,
    'procurement_complete' => true,
    'matching_complete' => true,
    'credit_booking_supported' => true,
    'review_count' => 0,
];

$r = PurchaseInvoiceDashboardProjection::project(
    2000000,
    2500000,
    1000000,
    $source
);

dashboardCheck(
    true,
    $r['automatic'],
    'Verified order amount available automatically'
);

dashboardCheck(
    300000,
    $r['open_commitment_cents'],
    'Verified remaining order value'
);

dashboardCheck(
    700000,
    $r['matched_purchase_cents'],
    'Matched invoices shown separately'
);

$pending = $source;
$pending['finance_complete'] = false;
$pending['forecast_ready'] = false;
$pending['open_commitment_cents'] = null;
$pending['review_count'] = 1;

$r = PurchaseInvoiceDashboardProjection::project(
    2000000,
    2500000,
    1000000,
    $pending
);

dashboardCheck(
    'provisional',
    $r['state'],
    'Incomplete source remains provisional'
);

dashboardCheck(
    false,
    $r['automatic'],
    'Provisional amount cannot replace manual input'
);

dashboardCheck(
    null,
    $r['open_commitment_cents'],
    'Definitive commitment withheld'
);

dashboardCheck(
    300000,
    $r['provisional_open_cents'],
    'Provisional commitment visible'
);

dashboardCheck(
    1,
    $r['review_count'],
    'Review count visible'
);

$r = PurchaseInvoiceDashboardProjection::project(
    2000000,
    2500000,
    600000,
    $source
);

dashboardCheck(
    false,
    $r['automatic'],
    'Inconsistent finance totals block automation'
);

echo "PURCHASE_INVOICE_DASHBOARD_PROJECTION_TEST=PASS\n";
