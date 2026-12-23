<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReviewService.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReviewService;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceRegistration as Registration;

function reviewCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function reviewReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException|PDOException $error) {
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
    'CREATE TABLE office_operator_accounts (
        id TEXT PRIMARY KEY,
        active INTEGER
    )'
);

$db->exec(
    'CREATE TABLE office_module_permissions (
        operator_id TEXT,
        module TEXT,
        permission TEXT
    )'
);

$db->exec(
    'CREATE TABLE office_project_memberships (
        operator_id TEXT,
        project_id INTEGER,
        permission TEXT
    )'
);

$db->exec(
    "INSERT INTO office_operator_accounts VALUES
    ('manager',1),('reader',1)"
);

$db->exec(
    "INSERT INTO office_module_permissions VALUES
    ('manager','finance','read'),
    ('manager','finance','draft_edit'),
    ('reader','finance','read')"
);

$db->exec(
    "INSERT INTO office_project_memberships VALUES
    ('manager',4,'manage'),
    ('reader',4,'read')"
);

$db->exec(
    'CREATE TABLE office_development_migrations (
        migration_id TEXT PRIMARY KEY,
        checksum TEXT
    )'
);

foreach (Schema::statements(true) as $sql) {
    $db->exec($sql);
}

$q = $db->prepare(
    'INSERT INTO office_development_migrations
     VALUES (?,?)'
);

$q->execute([
    Registration::ID,
    Schema::checksum()
]);

$hash = hash('sha256','Testfactuur');

$sources = [
    'postings' => [[
        'id' => 701,
        'source_kind' => 'purchase',
        'status' => 'booked',
        'source_hash' => hash('sha256','Boeking'),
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
    'procurement_rows' => [[
        'order_id' => 301,
        'project_id' => 4,
        'supplier_relation_id' => 101,
        'order_ref' => 'TEST-ORDER-001',
        'status' => 'issued',
        'order_line_id' => 401,
        'quantity_milli' => 1000,
        'unit_price_cents' => 1000000,
    ]],
    'supplier_map' => [101=>201],
];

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
];

$readSources = static function (
    int $project
) use (&$sources): array {
    return $sources;
};

$readDocument = static function (
    int $project,
    int $id
) use (&$document): array {
    return $document;
};

$manager = new PurchaseInvoiceReviewService(
    $db,'manager',$readSources,$readDocument
);

$reader = new PurchaseInvoiceReviewService(
    $db,'reader',$readSources,$readDocument
);

$prepared = $manager->prepare(4,$candidate);

reviewCheck(
    $prepared['verified'] === false,
    'Preparation does not approve evidence'
);

reviewCheck(
    strlen($prepared['review_hash']) === 64,
    'Review snapshot generated'
);

reviewReject(
    fn() => $reader->prepare(4,$candidate),
    'Read-only operator cannot prepare approval'
);

reviewReject(
    fn() => $manager->prepare(5,$candidate),
    'Cross-project review denied'
);

$oldHash = $sources['postings'][0]['source_hash'];

$sources['postings'][0]['source_hash'] =
    hash('sha256','Changed posting');

reviewReject(
    fn() => $manager->approve(
        4,$candidate,
        $prepared['review_hash'],
        'Changed source'
    ),
    'Changed posting requires new review'
);

$sources['postings'][0]['source_hash'] =
    $oldHash;

reviewCheck(
    count($manager->read(4)['allocations']) === 0,
    'Rejected approval leaves no allocation'
);

reviewReject(
    fn() => $reader->approve(
        4,$candidate,
        $prepared['review_hash'],
        'Unauthorized'
    ),
    'Read-only operator cannot approve'
);

$manager->approve(
    4,$candidate,
    $prepared['review_hash'],
    'Deelfactuur gecontroleerd'
);

$result = $manager->read(4);

reviewCheck(
    count($result['allocations']) === 1,
    'Approved allocation persisted'
);

reviewCheck(
    $result['audit_consistent'] === true,
    'Stored allocation matches audit'
);

reviewCheck(
    $result['allocations'][0]['verified_by']
        === 'manager',
    'Authenticated reviewer retained'
);

reviewCheck(
    count($reader->read(4)['allocations']) === 1,
    'Authorized reader can view evidence'
);

reviewReject(
    fn() => $manager->approve(
        4,$candidate,
        $prepared['review_hash'],
        'Duplicate'
    ),
    'Duplicate approval rejected'
);

$db->exec(
    'UPDATE '.Schema::ALLOCATIONS.
    ' SET amount_cents=300000'
);

$result = $manager->read(4);

reviewCheck(
    $result['allocations'] === [],
    'Changed allocation excluded'
);

reviewCheck(
    count($result['review_lines']) === 1,
    'Changed allocation requires review'
);

reviewCheck(
    $result['forecast_ready'] === false,
    'Incomplete financial chain remains blocked'
);

echo "PURCHASE_INVOICE_REVIEW_SERVICE_TEST=PASS\n";
