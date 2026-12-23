<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceStoredEvidence.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceStoredEvidence;

function storedCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$hash = hash('sha256','Testfactuur');
$postingHash = hash('sha256','Boeking');

$postings = [[
    'id' => 701,
    'source_kind' => 'purchase',
    'status' => 'booked',
    'source_hash' => $postingHash,
    'snapshot_json' => json_encode([
        'supplier_id' => 201,
        'currency' => 'EUR',
    ]),
    'lines' => [[
        'id' => 801,
        'office_project_id' => 4,
        'net_cents' => 400000,
    ]],
]];

$orders = [[
    'order_id' => 301,
    'project_id' => 4,
    'supplier_relation_id' => 101,
    'order_ref' => 'TEST-ORDER-001',
    'status' => 'issued',
    'order_line_id' => 401,
    'quantity_milli' => 1000,
    'unit_price_cents' => 1000000,
]];

$document = [
    'document_id' => 501,
    'project_id' => 4,
    'sha256' => $hash,
    'integrity_verified' => true,
];

$row = [
    'invoice_line_id' => '801',
    'posting_id' => '701',
    'project_id' => '4',
    'order_id' => '301',
    'order_ref' => 'TEST-ORDER-001',
    'supplier_id' => '201',
    'amount_cents' => '400000',
    'source_document_id' => '501',
    'source_sha256' => $hash,
    'source_reference' => 'invoice-line-1',
    'posting_source_hash' => $postingHash,
    'verified_by' => 'reviewer',
    'verified_at' => '2026-12-23T09:00:00Z',
    'revision' => '1',
];

$run = static fn(
    array $rows,
    array $p,
    array $o,
    array $m,
    array $d
): array =>
    PurchaseInvoiceStoredEvidence::project(
        4,$rows,$p,$o,$m,
        static fn(int $project,int $id): array => $d
    );

$r = $run(
    [$row],$postings,$orders,
    [101=>201],$document
);

storedCheck(
    count($r['allocations']) === 1,
    'Stored allocation structurally revalidated'
);

storedCheck(
    $r['allocations'][0]['amount_cents'] === 400000,
    'Database numeric values normalized'
);

storedCheck(
    $r['allocations'][0]['reviewed'] === false,
    'Stored metadata cannot grant review authority'
);

storedCheck(
    $r['structural_checks_complete'] === true,
    'Canonical evidence remains consistent'
);

foreach ([
    'posting_source_hash' => str_repeat('a',64),
    'source_sha256' => str_repeat('b',64),
    'order_id' => '999',
    'posting_id' => '999',
    'supplier_id' => '999',
    'project_id' => '5',
    'amount_cents' => '300000',
    'order_ref' => 'WRONG-ORDER',
    'verified_by' => '',
    'revision' => '0',
] as $field => $value) {
    $changed = $row;
    $changed[$field] = $value;

    $r = $run(
        [$changed],$postings,$orders,
        [101=>201],$document
    );

    storedCheck(
        $r['allocations'] === [] &&
        count($r['review_lines']) === 1,
        'Changed '.$field.' blocks stored evidence'
    );
}

$changed = $postings;
$changed[0]['status'] = 'reversed';

$r = $run(
    [$row],$changed,$orders,
    [101=>201],$document
);

storedCheck(
    $r['allocations'] === [],
    'Reversed posting invalidates stored allocation'
);

$r = $run(
    [$row],$postings,$orders,
    [],$document
);

storedCheck(
    $r['allocations'] === [],
    'Missing supplier mapping invalidates allocation'
);

try {
    $run(
        [$row,$row],$postings,$orders,
        [101=>201],$document
    );

    throw new RuntimeException(
        'Duplicate allocation accepted'
    );

} catch (DomainException $error) {
    echo "PASS: Duplicate stored allocation rejected\n";
}

echo "PURCHASE_INVOICE_STORED_EVIDENCE_TEST=PASS\n";
