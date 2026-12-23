<?php
declare(strict_types=1);

$source = file_get_contents(
    __DIR__.'/../public/office-project.php'
);

function wiringCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

wiringCheck(
    str_contains(
        $source,
        "getenv('OFFICE_BASE_PATH')==='/office-test'"
    ),
    'Office-test environment restriction present'
);

wiringCheck(
    str_contains(
        $source,
        "getenv('OFFICE_TEST_PURCHASE_INVOICE_RECONCILIATION_ENABLED')==='enabled'"
    ),
    'Explicit feature activation required'
);

wiringCheck(
    str_contains(
        $source,
        'new \Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardReader'
    ),
    'Reviewed dashboard reader connected'
);

wiringCheck(
    str_contains(
        $source,
        '$purchaseInvoiceReader->read((int)$projectId)'
    ),
    'Current project passed to runtime reader'
);

wiringCheck(
    substr_count(
        $source,
        '$purchaseInvoiceReconciliation=null;'
    ) >= 2,
    'Unavailable source retains fallback'
);

wiringCheck(
    str_contains(
        $source,
        '$contract,'."\n".
        '        $purchaseInvoiceReconciliation'
    ),
    'Reconciliation passed to dashboard view'
);

echo "PURCHASE_INVOICE_DASHBOARD_WIRING_TEST=PASS\n";
