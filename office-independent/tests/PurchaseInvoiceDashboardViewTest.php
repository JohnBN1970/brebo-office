<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Project/OfficeProjectDashboardView.php';

use Brebo\Office\Project\OfficeProjectDashboardView;

function viewCheck(bool $ok, string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$legacy = OfficeProjectDashboardView::costScenario(
    2000000, 1000000, 1000000, 2500000
);

viewCheck(
    substr_count($legacy, '<input data-estimate') === 4,
    'Existing four-field scenario retained'
);

viewCheck(
    !str_contains($legacy, 'data-automatic-order'),
    'No automatic value without reconciliation'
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

$html = OfficeProjectDashboardView::costScenario(
    2000000, 1000000, 1000000, 2500000, $source
);

viewCheck(
    str_contains($html, 'data-automatic-order'),
    'Verified order rendered automatically'
);

viewCheck(
    str_contains($html, 'readonly value="3000,00"'),
    'Automatic amount read only'
);

viewCheck(
    substr_count($html, '<input data-estimate') === 4,
    'Existing scenario input contract retained'
);

viewCheck(
    str_contains($html, 'Geboekte inkoopfacturen'),
    'Booked purchase costs visible'
);

$source['forecast_ready'] = false;
$source['finance_complete'] = false;
$source['open_commitment_cents'] = null;

$html = OfficeProjectDashboardView::costScenario(
    2000000, 1000000, 1000000, 2500000, $source
);

viewCheck(
    str_contains($html, 'Voorlopige reconciliatie.'),
    'Provisional warning visible'
);

viewCheck(
    !str_contains($html, 'data-automatic-order'),
    'Unverified value not automatically inserted'
);

viewCheck(
    str_contains($html, 'Voorlopig resterende inkooporders'),
    'Provisional order amount visible'
);

echo "PURCHASE_INVOICE_DASHBOARD_VIEW_TEST=PASS\n";
