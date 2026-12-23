<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceProjectService.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceProjectService;

function projectCheck(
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

function projectOrder(
    int $id = 10,
    int $supplier = 70,
    int $price = 100000
): array {
    return [
        'order_id' => (string)$id,
        'project_id' => '4',
        'supplier_relation_id' => (string)$supplier,
        'order_ref' => 'INK-'.$id,
        'status' => 'issued',
        'order_line_id' => (string)($id * 100),
        'quantity_milli' => '10000',
        'unit_price_cents' => (string)$price,
    ];
}

function projectPosting(
    int $id,
    int $amount,
    ?int $supplier = 7,
    string $status = 'booked'
): array {
    return [
        'id' => $id,
        'source_kind' => 'purchase',
        'status' => $status,
        'snapshot_json' => json_encode([
            'supplier_id' => $supplier,
            'currency' => 'EUR',
        ], JSON_THROW_ON_ERROR),
        'lines' => [[
            'id' => $id + 100,
            'office_project_id' => 4,
            'net_cents' => $amount,
        ]],
    ];
}

function projectEvidence(
    int $id,
    int $amount
): array {
    return [
        'invoice_line_id' => $id + 100,
        'project_id' => 4,
        'supplier_id' => 7,
        'amount_cents' => $amount,
        'order_ref' => 'INK-10',
        'verified' => true,
        'evidence_ref' => 'fixture-'.$id,
    ];
}

$order = projectOrder();

$r = PurchaseInvoiceProjectService::project(
    4, [], [$order], [], [70 => 7]
);

projectCheck(
    1000000,
    $r['provisional_open_cents'],
    'Uninvoiced order remains open'
);

$first = projectPosting(1, 400000);
$second = projectPosting(2, 300000);

$e1 = projectEvidence(1, 400000);
$e2 = projectEvidence(2, 300000);

$r = PurchaseInvoiceProjectService::project(
    4, [$first], [$order], [$e1], [70 => 7]
);

projectCheck(
    400000,
    $r['posted_purchase_cents'],
    'Canonical posted costs'
);

projectCheck(
    600000,
    $r['provisional_open_cents'],
    'First partial invoice reduces order'
);

projectCheck(
    1000000,
    $r['provisional_purchase_exposure_cents'],
    'No double counting of first invoice'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [$first, $second],
    [$order],
    [$e1, $e2],
    [70 => 7]
);

projectCheck(
    700000,
    $r['matched_purchase_cents'],
    'Both partial invoices matched'
);

projectCheck(
    300000,
    $r['provisional_open_cents'],
    'Remaining order amount'
);

projectCheck(
    1000000,
    $r['provisional_purchase_exposure_cents'],
    'No double counting of partial invoices'
);

projectCheck(
    false,
    $r['forecast_ready'],
    'Incomplete sources block final forecast'
);

projectCheck(
    null,
    $r['open_commitment_cents'],
    'No definitive commitment published'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [$first, $second],
    [$order],
    [$e1],
    [70 => 7]
);

projectCheck(
    300000,
    $r['unmatched_purchase_cents'],
    'Unmatched invoice retained'
);

projectCheck(
    600000,
    $r['provisional_open_cents'],
    'Uncertain invoice not deducted'
);

projectCheck(
    false,
    $r['matching_complete'],
    'Uncertain invoice requires review'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [projectPosting(3, 100000, null)],
    [$order],
    [],
    [70 => 7]
);

projectCheck(
    100000,
    $r['posted_purchase_cents'],
    'Unknown supplier cost retained'
);

projectCheck(
    100000,
    $r['unmatched_purchase_cents'],
    'Unknown supplier not silently dropped'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [],
    [$order, projectOrder(11, 80, 20000)],
    [],
    [70 => 7]
);

projectCheck(
    1200000,
    $r['awarded_cents'],
    'All issued orders retained'
);

projectCheck(
    200000,
    $r['unmapped_order_cents'],
    'Unmapped order amount visible'
);

projectCheck(
    1200000,
    $r['provisional_open_cents'],
    'Unmapped order not lost'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [$first],
    [$order],
    [$e1],
    [70 => 7],
    [[
        'id' => 201,
        'original_id' => 101,
        'amount_cents' => 100000,
        'verified' => true,
    ]]
);

projectCheck(
    400000,
    $r['posted_purchase_cents'],
    'Detached credit cannot change ledger total'
);

projectCheck(
    600000,
    $r['provisional_open_cents'],
    'Detached credit cannot reopen order'
);

projectCheck(
    false,
    $r['credit_booking_supported'],
    'Canonical credit booking required'
);

projectCheck(
    false,
    $r['matching_complete'],
    'Unsupported credit requires review'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [projectPosting(1, 400000, 7, 'reversed')],
    [$order],
    [],
    [70 => 7]
);

projectCheck(
    0,
    $r['posted_purchase_cents'],
    'Reversed posting excluded'
);

projectCheck(
    1000000,
    $r['provisional_open_cents'],
    'Reversed invoice no longer reduces order'
);

$r = PurchaseInvoiceProjectService::project(
    4,
    [projectPosting(1, 1200000)],
    [$order],
    [projectEvidence(1, 1200000)],
    [70 => 7]
);

projectCheck(
    0,
    $r['provisional_open_cents'],
    'Overinvoiced order never negative'
);

projectCheck(
    200000,
    $r['overrun_cents'],
    'Order overrun reported separately'
);

echo "PURCHASE_INVOICE_PROJECT_SERVICE_TEST=PASS\n";
