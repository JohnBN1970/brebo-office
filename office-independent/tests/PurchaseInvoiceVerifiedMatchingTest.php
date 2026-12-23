<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceVerifiedMatching.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceVerifiedMatching;

function matchCheck(
    $expected,
    $actual,
    string $name
): void {
    if ($expected !== $actual) {
        throw new RuntimeException(
            $name.' expected='.var_export($expected,true).
            ' actual='.var_export($actual,true)
        );
    }

    echo "PASS: $name\n";
}

$hash = hash('sha256','Testfactuur');

$finance = [
    'project_id' => 4,
    'postings' => [[
        'id' => 701,
        'source_kind' => 'purchase',
        'status' => 'booked',
        'snapshot_json' => json_encode([
            'supplier_id' => 201,
            'currency' => 'EUR',
        ]),
        'lines' => [[
            'id' => 801,
            'office_project_id' => 4,
            'net_cents' => 400000,
        ]],
    ]],
];

$procurement = [
    'project_id' => 4,
    'rows' => [[
        'order_id' => 301,
        'project_id' => 4,
        'supplier_relation_id' => 101,
        'order_ref' => 'TEST-ORDER-001',
        'status' => 'issued',
        'order_line_id' => 401,
        'quantity_milli' => 1000,
        'unit_price_cents' => 1000000,
    ]],
];

$relations = [['id' => 101]];
$suppliers = [['id' => 201]];

$links = [[
    'relation_id' => 101,
    'supplier_id' => 201,
    'verified' => true,
    'evidence_ref' => 'TEST-SUPPLIER-PROOF',
]];

$documents = [
    501 => [
        'document_id' => 501,
        'project_id' => 4,
        'sha256' => $hash,
        'integrity_verified' => true,
    ],
];

$allocation = [
    'invoice_line_id' => 801,
    'posting_id' => 701,
    'project_id' => 4,
    'supplier_id' => 201,
    'amount_cents' => 400000,
    'document_id' => 501,
    'document_sha256' => $hash,
    'order_ref' => 'TEST-ORDER-001',
    'reviewed' => true,
    'reviewed_by' => 'fixture-reviewer',
    'reviewed_at' => '2026-12-23T09:00:00Z',
];

$run = static fn(array $a, array $d, array $l) =>
    PurchaseInvoiceVerifiedMatching::project(
        4,
        $finance,
        $procurement,
        $relations,
        $suppliers,
        $l,
        $a,
        $d
    );

$r = $run([$allocation],$documents,$links);

matchCheck(
    1000000,$r['awarded_cents'],
    'Original order value retained'
);

matchCheck(
    400000,$r['posted_purchase_cents'],
    'Booked invoice retained'
);

matchCheck(
    400000,$r['matched_purchase_cents'],
    'Reviewed invoice matched'
);

matchCheck(
    600000,$r['provisional_open_cents'],
    'Partial invoice reduces open order'
);

matchCheck(
    1000000,$r['provisional_purchase_exposure_cents'],
    'No duplicate purchase costs'
);

matchCheck(
    false,$r['forecast_ready'],
    'Incomplete finance blocks definitive forecast'
);

$r = $run([$allocation],[],$links);

matchCheck(
    0,$r['matched_purchase_cents'],
    'Missing document blocks matching'
);

matchCheck(
    1000000,$r['provisional_open_cents'],
    'Unverified invoice cannot reduce order'
);

$changed = $allocation;
$changed['document_sha256'] = str_repeat('a',64);

$r = $run([$changed],$documents,$links);

matchCheck(
    0,$r['matched_purchase_cents'],
    'Changed document hash blocks matching'
);

$changed = $allocation;
$changed['posting_id'] = 999;

$r = $run([$changed],$documents,$links);

matchCheck(
    0,$r['matched_purchase_cents'],
    'Different posting blocks matching'
);

$changed = $allocation;
$changed['reviewed'] = false;

$r = $run([$changed],$documents,$links);

matchCheck(
    0,$r['matched_purchase_cents'],
    'Unreviewed allocation blocks matching'
);

$r = $run([$allocation],$documents,[]);

matchCheck(
    0,$r['matched_purchase_cents'],
    'Missing supplier mapping blocks matching'
);

echo "PURCHASE_INVOICE_VERIFIED_MATCHING_TEST=PASS\n";
