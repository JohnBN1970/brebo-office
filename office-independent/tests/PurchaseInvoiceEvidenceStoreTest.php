<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceEvidenceStore.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceStore;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;

function storeCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function storeReject(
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

foreach (Schema::statements(true) as $sql) {
    $db->exec($sql);
}

$allowed = static fn(
    string $actor,
    int $project,
    string $permission
): bool =>
    $actor === 'reviewer' &&
    $project === 4 &&
    in_array($permission,['read','write'],true);

$fixture = [
    'verified' => true,
    'invoice_line_id' => 801,
    'posting_id' => 701,
    'project_id' => 4,
    'order_id' => 301,
    'order_ref' => 'TEST-ORDER-001',
    'supplier_id' => 201,
    'amount_cents' => 400000,
    'source_document_id' => 501,
    'source_sha256' => hash('sha256','invoice'),
    'source_reference' => 'invoice-line-1',
    'posting_source_hash' => hash('sha256','posting'),
];

// Test verifier only. Not a production verifier.
$verify = static fn(
    int $project,
    array $candidate,
    string $actor
): array => $candidate;

$store = new PurchaseInvoiceEvidenceStore(
    $db,'reviewer',$allowed,$verify
);

$store->registerAllocation(
    4,$fixture,'Fictieve deelfactuur gecontroleerd'
);

storeCheck(
    count($store->readAllocations(4)) === 1,
    'Verified allocation stored'
);

storeCheck(
    (int)$db->query(
        'SELECT COUNT(*) FROM '.Schema::AUDIT
    )->fetchColumn() === 1,
    'Audit event stored in same transaction'
);

$event = $db->query(
    'SELECT * FROM '.Schema::AUDIT
)->fetch(PDO::FETCH_ASSOC);

storeCheck(
    $event['operator_id'] === 'reviewer',
    'Authenticated reviewer recorded'
);

storeCheck(
    $event['reason'] ===
        'Fictieve deelfactuur gecontroleerd',
    'Review reason retained'
);

storeReject(
    fn() => $store->registerAllocation(
        4,$fixture,'Duplicate'
    ),
    'Duplicate allocation rejected'
);

storeReject(
    fn() => $store->readAllocations(5),
    'Cross-project read denied'
);

storeReject(
    fn() => $store->registerAllocation(
        5,$fixture,'Wrong project'
    ),
    'Cross-project write denied'
);

$unverified = $fixture;
$unverified['verified'] = false;

storeReject(
    fn() => $store->registerAllocation(
        4,$unverified,'Unverified'
    ),
    'Unverified evidence rejected'
);

$invalid = $fixture;
$invalid['source_sha256'] = 'invalid';

storeReject(
    fn() => $store->registerAllocation(
        4,$invalid,'Invalid hash'
    ),
    'Invalid evidence hash rejected'
);

$denied = new PurchaseInvoiceEvidenceStore(
    $db,'other-user',$allowed,$verify
);

storeReject(
    fn() => $denied->readAllocations(4),
    'Unauthorized operator denied'
);

storeCheck(
    count($store->readAllocations(4)) === 1,
    'Rejected actions leave evidence unchanged'
);

$second = $fixture;
$second['invoice_line_id'] = 802;
$second['source_reference'] = 'invoice-line-2';

// Force audit failure to verify atomic rollback.
$db->exec(
    'DROP TABLE '.Schema::AUDIT
);

storeReject(
    fn() => $store->registerAllocation(
        4,$second,'Audit failure test'
    ),
    'Audit failure rejects registration'
);

storeCheck(
    count($store->readAllocations(4)) === 1,
    'Audit failure rolls back allocation'
);

storeCheck(
    !$db->inTransaction(),
    'Failed transaction closed'
);

echo "PURCHASE_INVOICE_EVIDENCE_STORE_TEST=PASS\n";
