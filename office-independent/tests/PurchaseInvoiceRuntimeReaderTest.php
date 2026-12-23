<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceRuntimeReader.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceLedgerReader;
use Brebo\Office\WorkingBudget\PurchaseInvoiceRuntimeReader;

function runtimeCheck(
    $expected,
    $actual,
    string $name
): void {
    if ($expected !== $actual) {
        throw new RuntimeException(
            $name.
            ' expected '.var_export($expected, true).
            ' got '.var_export($actual, true)
        );
    }

    echo "PASS: $name\n";
}

$posting = [
    'id' => 100,
    'source_kind' => 'purchase',
    'status' => 'booked',

    'snapshot_json' => json_encode([
        'supplier_id' => 20,
        'currency' => 'EUR',
    ], JSON_THROW_ON_ERROR),

    'lines' => [
        [
            'id' => 1001,
            'office_project_id' => 4,
            'net_cents' => 400000,
        ],
        [
            'id' => 1002,
            'office_project_id' => 8,
            'net_cents' => 500000,
        ],
    ],
];

$reversed = $posting;
$reversed['id'] = 101;
$reversed['status'] = 'reversed';

$draft = $posting;
$draft['id'] = 102;
$draft['status'] = 'draft';

$finance =
    PurchaseInvoiceLedgerReader::selectProject(
        4,
        [$posting, $reversed, $draft]
    );

runtimeCheck(
    1,
    count($finance['postings']),
    'Only booked purchase postings selected'
);

runtimeCheck(
    1,
    count($finance['postings'][0]['lines']),
    'Other project lines excluded'
);

runtimeCheck(
    400000,
    $finance['projection']['posted_purchase_cents'],
    'Canonical project purchase costs'
);

runtimeCheck(
    false,
    $finance['finance_complete'],
    'Visible ledger does not prove completeness'
);

$procurement = [
    'project_id' => 4,
    'rows' => [
        [
            'order_id' => 10,
            'project_id' => 4,
            'supplier_relation_id' => 30,
            'order_ref' => 'PO-10',
            'status' => 'issued',
            'order_line_id' => 101,
            'quantity_milli' => 1000,
            'unit_price_cents' => 1000000,
        ],
    ],
];

$r = PurchaseInvoiceRuntimeReader::combine(
    4,
    $finance,
    $procurement
);

runtimeCheck(
    1000000,
    $r['awarded_cents'],
    'Issued order amount retained'
);

runtimeCheck(
    400000,
    $r['posted_purchase_cents'],
    'Actual purchase costs retained'
);

runtimeCheck(
    400000,
    $r['unmatched_purchase_cents'],
    'Unverified invoice remains unmatched'
);

runtimeCheck(
    1000000,
    $r['provisional_open_cents'],
    'No unsupported invoice deduction'
);

runtimeCheck(
    null,
    $r['open_commitment_cents'],
    'No definitive open commitment'
);

runtimeCheck(
    false,
    $r['forecast_ready'],
    'Incomplete sources block final forecast'
);

runtimeCheck(
    false,
    $r['document_verification_complete'],
    'Document verification remains required'
);

runtimeCheck(
    false,
    $r['supplier_mapping_complete'],
    'Supplier mapping remains required'
);

$rejected = false;

try {
    PurchaseInvoiceLedgerReader::selectProject(
        4,
        [$posting, $posting]
    );
} catch (DomainException $e) {
    $rejected = true;
}

runtimeCheck(
    true,
    $rejected,
    'Duplicate financial lines rejected'
);

$rejected = false;

try {
    $wrong = $procurement;
    $wrong['project_id'] = 8;

    PurchaseInvoiceRuntimeReader::combine(
        4,
        $finance,
        $wrong
    );
} catch (DomainException $e) {
    $rejected = true;
}

runtimeCheck(
    true,
    $rejected,
    'Cross-project source combination rejected'
);

echo "PURCHASE_INVOICE_RUNTIME_READER_TEST=PASS\n";
