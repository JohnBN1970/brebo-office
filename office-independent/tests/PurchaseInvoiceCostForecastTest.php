<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCostForecast.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCostForecast;

function forecastCheck(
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

$reconciliation = [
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

$remaining = [
    'labor_cents' => 200000,
    'material_cents' => 50000,
    'other_cents' => 50000,
];

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    1000000,
    $reconciliation,
    $remaining
);

forecastCheck(
    1600000,
    $r['forecast_cents'],
    'Total forecast without double counting'
);

forecastCheck(
    400000,
    $r['budget_space_cents'],
    'Remaining budget space'
);

forecastCheck(
    900000,
    $r['expected_margin_cents'],
    'Expected project margin'
);

forecastCheck(
    300000,
    $r['remaining_outside_orders_cents'],
    'Remaining work outside purchase orders'
);

forecastCheck(
    true,
    $r['forecast_ready'],
    'Verified sources permit final forecast'
);

$pending = $reconciliation;
$pending['forecast_ready'] = false;
$pending['finance_complete'] = false;
$pending['open_commitment_cents'] = null;

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    1000000,
    $pending,
    $remaining
);

forecastCheck(
    false,
    $r['forecast_ready'],
    'Incomplete sources block final forecast'
);

forecastCheck(
    null,
    $r['forecast_cents'],
    'No definitive forecast'
);

forecastCheck(
    1600000,
    $r['provisional_forecast_cents'],
    'Provisional forecast retained'
);

forecastCheck(
    null,
    $r['expected_margin_cents'],
    'No definitive margin'
);

forecastCheck(
    900000,
    $r['provisional_margin_cents'],
    'Provisional margin separately available'
);

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    600000,
    $reconciliation,
    $remaining
);

forecastCheck(
    null,
    $r['provisional_forecast_cents'],
    'Inconsistent posted costs block calculation'
);

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    null,
    $reconciliation,
    $remaining
);

forecastCheck(
    null,
    $r['forecast_cents'],
    'Missing posted costs block forecast'
);

$r = PurchaseInvoiceCostForecast::calculate(
    null,
    2500000,
    1000000,
    $reconciliation,
    $remaining
);

forecastCheck(
    false,
    $r['forecast_ready'],
    'Missing budget blocks final forecast'
);

$r = PurchaseInvoiceCostForecast::calculate(
    0,
    2500000,
    1000000,
    $reconciliation,
    $remaining
);

forecastCheck(
    -1600000,
    $r['budget_space_cents'],
    'Zero budget is not missing budget'
);

$r = PurchaseInvoiceCostForecast::calculate(
    1200000,
    1400000,
    1000000,
    $reconciliation,
    $remaining
);

forecastCheck(
    -400000,
    $r['budget_space_cents'],
    'Budget overrun visible'
);

forecastCheck(
    -200000,
    $r['expected_margin_cents'],
    'Negative project margin visible'
);

$credit = $reconciliation;
$credit['credit_booking_supported'] = false;

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    1000000,
    $credit,
    $remaining
);

forecastCheck(
    true,
    $r['forecast_ready'],
    'Verified reconciliation does not require new credit booking'
);

$review = $reconciliation;
$review['review_count'] = 1;

$r = PurchaseInvoiceCostForecast::calculate(
    2000000,
    2500000,
    1000000,
    $review,
    $remaining
);

forecastCheck(
    false,
    $r['forecast_ready'],
    'Open review blocks final forecast'
);

$rejected = false;

try {
    $invalid = $remaining;
    $invalid['labor_cents'] = -1;

    PurchaseInvoiceCostForecast::calculate(
        2000000,
        2500000,
        1000000,
        $reconciliation,
        $invalid
    );
} catch (InvalidArgumentException $e) {
    $rejected = true;
}

forecastCheck(
    true,
    $rejected,
    'Negative remaining work rejected'
);

echo "PURCHASE_INVOICE_COST_FORECAST_TEST=PASS\n";
