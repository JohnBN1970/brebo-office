<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceProcurementSource.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceEvidenceMatcher.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceProcurementSource;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceMatcher;

function procurementCheck(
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

$row = [
    'order_id' => '10',
    'project_id' => '4',
    'supplier_relation_id' => '70',
    'order_ref' => 'INK-001',
    'status' => 'issued',
    'order_line_id' => '1001',
    'quantity_milli' => '10000',
    'unit_price_cents' => '100000',
];

$r = PurchaseInvoiceProcurementSource::project(
    4, [$row]
);

procurementCheck(
    1000000,
    $r['orders'][0]['awarded_cents'],
    'Issued order value'
);

$second = $row;
$second['order_line_id'] = '1002';
$second['quantity_milli'] = '2500';
$second['unit_price_cents'] = '2000';

$r = PurchaseInvoiceProcurementSource::project(
    4, [$row, $second]
);

procurementCheck(
    1005000,
    $r['orders'][0]['awarded_cents'],
    'Multiple lines and fractional quantity'
);

$draft = $row;
$draft['status'] = 'draft';

$r = PurchaseInvoiceProcurementSource::project(
    4, [$draft]
);

procurementCheck(
    [],
    $r['orders'],
    'Draft order excluded'
);

$rejected = false;

try {
    PurchaseInvoiceProcurementSource::project(
        4, [$row, $row]
    );
} catch (DomainException $e) {
    $rejected = true;
}

procurementCheck(
    true,
    $rejected,
    'Duplicate order line rejected'
);

$wrongProject = $row;
$wrongProject['project_id'] = '9';

$rejected = false;

try {
    PurchaseInvoiceProcurementSource::project(
        4, [$wrongProject]
    );
} catch (DomainException $e) {
    $rejected = true;
}

procurementCheck(
    true,
    $rejected,
    'Cross-project procurement rejected'
);

$orders = PurchaseInvoiceProcurementSource::project(
    4, [$row]
)['orders'];

$invoice = [
    'invoice_line_id' => 101,
    'project_id' => 4,
    'supplier_id' => 7,
    'amount_cents' => 400000,
];

$evidence = [
    'invoice_line_id' => 101,
    'project_id' => 4,
    'supplier_id' => 7,
    'amount_cents' => 400000,
    'order_ref' => 'INK-001',
    'verified' => true,
    'evidence_ref' => 'fixture-document-101',
];

$r = PurchaseInvoiceEvidenceMatcher::match(
    4, $orders, [$invoice], [$evidence], [70 => 7]
);

procurementCheck(
    10,
    $r['verified_links'][0]['order_id'],
    'Verified order reference matched'
);

procurementCheck(
    true,
    $r['matching_complete'],
    'Verified match complete'
);

$r = PurchaseInvoiceEvidenceMatcher::match(
    4, $orders, [$invoice], [], [70 => 7]
);

procurementCheck(
    [],
    $r['verified_links'],
    'No evidence means no automatic match'
);

$r = PurchaseInvoiceEvidenceMatcher::match(
    4, $orders, [$invoice], [$evidence], []
);

procurementCheck(
    false,
    $r['matching_complete'],
    'Missing supplier mapping blocks matching'
);

$r = PurchaseInvoiceEvidenceMatcher::match(
    4, $orders, [$invoice], [$evidence], [70 => 8]
);

procurementCheck(
    [],
    $r['verified_links'],
    'Different supplier rejected'
);

$wrongAmount = $evidence;
$wrongAmount['amount_cents'] = 300000;

$r = PurchaseInvoiceEvidenceMatcher::match(
    4, $orders, [$invoice], [$wrongAmount], [70 => 7]
);

procurementCheck(
    [],
    $r['verified_links'],
    'Amount mismatch rejected'
);

$duplicateOrder = $orders[0];
$duplicateOrder['order_id'] = 11;

$r = PurchaseInvoiceEvidenceMatcher::match(
    4,
    [$orders[0], $duplicateOrder],
    [$invoice],
    [$evidence],
    [70 => 7]
);

procurementCheck(
    [],
    $r['verified_links'],
    'Ambiguous reference not matched'
);

$rejected = false;

try {
    PurchaseInvoiceEvidenceMatcher::match(
        4,
        $orders,
        [$invoice],
        [$evidence, $evidence],
        [70 => 7]
    );
} catch (DomainException $e) {
    $rejected = true;
}

procurementCheck(
    true,
    $rejected,
    'Duplicate evidence rejected'
);

echo "PURCHASE_INVOICE_PROCUREMENT_SOURCE_TEST=PASS\n";
