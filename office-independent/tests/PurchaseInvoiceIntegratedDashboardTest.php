<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceRuntimeReader.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDashboardProjection.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceRuntimeReader;
use Brebo\Office\WorkingBudget\PurchaseInvoiceDashboardProjection;

function integratedCheck(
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

$hash = hash('sha256','Fictieve factuur');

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

$allocations = [[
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
]];

$documents = [
    501 => [
        'document_id' => 501,
        'project_id' => 4,
        'sha256' => $hash,
        'integrity_verified' => true,
    ],
];

$r = PurchaseInvoiceRuntimeReader::combineReviewed(
    4,
    $finance,
    $procurement,
    $relations,
    $suppliers,
    $links,
    $allocations,
    $documents
);

integratedCheck(
    1000000,$r['awarded_cents'],
    'Runtime retains issued order'
);

integratedCheck(
    400000,$r['matched_purchase_cents'],
    'Runtime processes reviewed invoice'
);

integratedCheck(
    600000,$r['provisional_open_cents'],
    'Runtime calculates remaining commitment'
);

integratedCheck(
    1000000,$r['provisional_purchase_exposure_cents'],
    'Runtime prevents double counting'
);

integratedCheck(
    false,$r['forecast_ready'],
    'Incomplete sources remain blocked'
);

$d = PurchaseInvoiceDashboardProjection::project(
    1500000,
    2000000,
    400000,
    $r
);

integratedCheck(
    'provisional',$d['state'],
    'Dashboard receives provisional reconciliation'
);

$r = PurchaseInvoiceRuntimeReader::combine(
    4,$finance,$procurement
);

integratedCheck(
    0,$r['matched_purchase_cents'],
    'Default runtime cannot invent verified matches'
);

integratedCheck(
    1000000,$r['provisional_open_cents'],
    'Default runtime retains unverified commitments'
);

echo "INTEGRATED_DASHBOARD_TEST=PASS\n";
