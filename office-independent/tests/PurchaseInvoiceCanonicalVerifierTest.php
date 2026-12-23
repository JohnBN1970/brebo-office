<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCanonicalVerifier.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDocumentAuthorization.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCanonicalVerifier;
use Brebo\Office\WorkingBudget\PurchaseInvoiceDocumentAuthorization;

function canonicalCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function canonicalReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException|RuntimeException $error) {
        echo "PASS: $name\n";
        return;
    }

    throw new RuntimeException($name);
}

$db = new PDO('sqlite::memory:');

$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

$db->exec(
    'CREATE TABLE office_document_contexts (
        document_id INTEGER,
        context_type TEXT,
        context_id TEXT
    )'
);

$db->exec(
    "INSERT INTO office_document_contexts VALUES
    (501,'project','4'),
    (502,'project','5'),
    (503,'project','4'),
    (503,'project','5')"
);

$contextAccess = static fn(
    string $actor,
    string $type,
    string $id,
    string $action
): bool =>
    $actor === 'reviewer' &&
    $type === 'project' &&
    $id === '4' &&
    $action === 'read';

$gate = new PurchaseInvoiceDocumentAuthorization(
    $db,'reviewer',$contextAccess
);

canonicalCheck(
    $gate->authorize(4,501),
    'Central document gate authorizes valid project'
);

canonicalCheck(
    !$gate->authorize(4,502),
    'Cross-project document denied'
);

canonicalCheck(
    !$gate->authorize(4,503),
    'Mixed project contexts denied'
);

canonicalCheck(
    !$gate->authorize(4,999),
    'Unknown document denied'
);

$denied = new PurchaseInvoiceDocumentAuthorization(
    $db,'other-user',$contextAccess
);

canonicalReject(
    fn() => $denied->authorize(4,501),
    'Central document gate rejects unauthorized actor'
);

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

$candidate = [
    'invoice_line_id' => 801,
    'order_id' => 301,
    'document_id' => 501,
    'amount_cents' => 400000,
    'source_reference' => 'invoice-line-1',
    'verified' => true,
];

$run = static fn(
    array $c,
    array $p,
    array $o,
    array $m,
    array $d
): array =>
    PurchaseInvoiceCanonicalVerifier::verify(
        4,$c,$p,$o,$m,$d
    );

$r = $run(
    $candidate,$postings,$orders,
    [101=>201],$document
);

canonicalCheck(
    $r['structural_checks_passed'] === true,
    'Canonical sources structurally verified'
);

canonicalCheck(
    $r['verified'] === false,
    'Candidate cannot grant human verification'
);

canonicalCheck(
    $r['posting_source_hash'] === $postingHash,
    'Frozen posting hash retained'
);

canonicalCheck(
    $r['amount_cents'] === 400000,
    'Canonical amount retained'
);

canonicalCheck(
    $r['order_ref'] === 'TEST-ORDER-001',
    'Canonical order reference retained'
);

canonicalReject(
    fn() => $run(
        $candidate,$postings,$orders,
        [101=>999],$document
    ),
    'Different supplier rejected'
);

$changed = $candidate;
$changed['amount_cents'] = 300000;

canonicalReject(
    fn() => $run(
        $changed,$postings,$orders,
        [101=>201],$document
    ),
    'Changed invoice amount rejected'
);

$changed = $candidate;
$changed['order_id'] = 999;

canonicalReject(
    fn() => $run(
        $changed,$postings,$orders,
        [101=>201],$document
    ),
    'Unknown order rejected'
);

$changed = $document;
$changed['integrity_verified'] = false;

canonicalReject(
    fn() => $run(
        $candidate,$postings,$orders,
        [101=>201],$changed
    ),
    'Unverified document rejected'
);

$changed = $postings;
$changed[0]['status'] = 'reversed';

canonicalReject(
    fn() => $run(
        $candidate,$changed,$orders,
        [101=>201],$document
    ),
    'Reversed invoice rejected'
);

$changed = $postings;
$changed[0]['source_hash'] = '';

canonicalReject(
    fn() => $run(
        $candidate,$changed,$orders,
        [101=>201],$document
    ),
    'Missing canonical posting hash rejected'
);

echo "PURCHASE_INVOICE_CANONICAL_VERIFIER_TEST=PASS\n";
