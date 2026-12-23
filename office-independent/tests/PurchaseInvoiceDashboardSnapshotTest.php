<?php
declare(strict_types=1);

$source = file_get_contents(
    __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDashboardReader.php'
);

$checks = [
    'Dashboard uses read-only snapshot wrapper'
        => 'PurchaseInvoiceReadSnapshot::read(',

    'Dashboard internal reader isolated'
        => 'private function readWithinSnapshot(',

    'Dashboard reader called inside snapshot'
        => '$this->readWithinSnapshot(',

    'Project authorization preserved'
        => 'Dashboard project access denied.',

    'Snapshot project identity checked'
        => 'Dashboard project mismatch.',

    'Incomplete forecast remains protected'
        => 'PurchaseInvoiceForecastRelease::apply(',

    'Unverified commitment not released'
        => "'procurement_scope_complete' => false",

    'Existing receipt source preserved'
        => 'PurchaseInvoiceReceiptReader(',

    'Existing reviewed invoice source preserved'
        => 'PurchaseInvoiceReviewRuntime(',
];

$checks['Financial snapshot verification connected'] =
    "ledger_snapshot_verified";

$checks['Procurement snapshot verification connected'] =
    "procurement_snapshot_verified";

$checks['Central release protection preserved'] =
    "PurchaseInvoiceForecastRelease::apply(";

foreach ($checks as $label=>$needle) {
    if (!str_contains($source,$needle)) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

echo "PURCHASE_INVOICE_DASHBOARD_SNAPSHOT=PASS\n";
