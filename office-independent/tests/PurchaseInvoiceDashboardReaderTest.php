<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDashboardReader.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardReader;

function dashboardReaderCheck(
    bool $ok,string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$dashboard = [
    'project_id'=>4,
    'matching_complete'=>true,
    'review_lines'=>[],
    'provisional_open_cents'=>400000,
    'posted_purchase_cents'=>600000,
];

$supplier = [
    'supplier_map'=>[70=>7],
    'mapping_complete'=>true,
    'review_lines'=>[],
];

$r = PurchaseInvoiceDashboardReader::combine(
    $dashboard,$supplier
);

dashboardReaderCheck(
    $r['matching_complete'] === true,
    'Verified supplier mapping retained'
);

dashboardReaderCheck(
    $r['provisional_open_cents'] === 400000,
    'Calculated order balance retained'
);

dashboardReaderCheck(
    $r['forecast_ready'] === false,
    'Final forecast remains blocked'
);

dashboardReaderCheck(
    $r['open_commitment_cents'] === null,
    'Unverified final commitment unavailable'
);

$supplier['mapping_complete'] = false;
$supplier['review_lines'][] = [
    'relation_id'=>70,
    'reason'=>'supplier_mapping_missing',
];

$r = PurchaseInvoiceDashboardReader::combine(
    $dashboard,$supplier
);

dashboardReaderCheck(
    $r['matching_complete'] === false,
    'Missing supplier blocks complete matching'
);

dashboardReaderCheck(
    $r['review_count'] === 1,
    'Supplier review included'
);

dashboardReaderCheck(
    $r['supplier_mapping_complete'] === false,
    'Incomplete supplier source visible'
);

dashboardReaderCheck(
    $r['historical_review_verified'] === false,
    'Historical authorization not inferred'
);

echo "PURCHASE_INVOICE_DASHBOARD_READER_TEST=PASS\n";
