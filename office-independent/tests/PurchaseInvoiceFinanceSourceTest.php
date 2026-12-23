<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceFinanceSource.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceFinanceSource;

function sourceCheck($expected, $actual, string $name): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $name.' expected '.var_export($expected, true).
            ' got '.var_export($actual, true)
        );
    }

    echo "PASS: $name\n";
}

function sourcePosting(
    int $id,
    int $lineId,
    int $amount,
    string $status = 'booked',
    int $project = 4,
    ?int $supplier = 7,
    string $kind = 'purchase'
): array {
    return [
        'id' => $id,
        'source_kind' => $kind,
        'status' => $status,
        'snapshot_json' => json_encode([
            'supplier_id' => $supplier,
            'currency' => 'EUR',
        ], JSON_THROW_ON_ERROR),
        'lines' => [[
            'id' => $lineId,
            'office_project_id' => $project,
            'net_cents' => $amount,
        ]],
    ];
}

$first = sourcePosting(1, 101, 400000);
$second = sourcePosting(2, 102, 300000);

$r = PurchaseInvoiceFinanceSource::project(
    4, [$first, $second]
);

sourceCheck(
    700000,
    $r['posted_purchase_cents'],
    'Two booked purchase invoices'
);

sourceCheck(
    2,
    count($r['posted_lines']),
    'Two canonical posting lines'
);

sourceCheck(
    7,
    $r['posted_lines'][0]['supplier_id'],
    'Supplier from frozen snapshot'
);

sourceCheck(
    null,
    $r['posted_lines'][0]['cost_type'],
    'No invented cost classification'
);

sourceCheck(
    false,
    $r['finance_complete'],
    'Purchase subset is not full finance'
);

$r = PurchaseInvoiceFinanceSource::project(4, [
    $first,
    sourcePosting(3, 103, 200000, 'draft'),
    sourcePosting(4, 104, 100000, 'reversed'),
    sourcePosting(5, 105, 500000, 'booked', 9),
    sourcePosting(6, 106, 600000, 'booked', 4, 7, 'manual'),
]);

sourceCheck(
    400000,
    $r['posted_purchase_cents'],
    'Exclude drafts reversals other projects and manual costs'
);

$r = PurchaseInvoiceFinanceSource::project(4, [
    $first,
    sourcePosting(7, 107, 100000, 'booked', 4, null),
]);

sourceCheck(
    500000,
    $r['posted_purchase_cents'],
    'Uncertain supplier costs retained in source total'
);

sourceCheck(
    1,
    count($r['review_lines']),
    'Unknown supplier requires review'
);

sourceCheck(
    false,
    $r['projection_complete'],
    'Uncertain source blocks completeness'
);

$duplicateRejected = false;

try {
    PurchaseInvoiceFinanceSource::project(
        4, [$first, $first]
    );
} catch (DomainException $e) {
    $duplicateRejected = true;
}

sourceCheck(
    true,
    $duplicateRejected,
    'Duplicate posting line rejected'
);

$negativeRejected = false;

try {
    PurchaseInvoiceFinanceSource::project(4, [
        sourcePosting(8, 108, -100000),
    ]);
} catch (DomainException $e) {
    $negativeRejected = true;
}

sourceCheck(
    true,
    $negativeRejected,
    'Unsupported signed booking rejected'
);

echo "PURCHASE_INVOICE_FINANCE_SOURCE_TEST=PASS\n";
