<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceEvidenceSchema.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;

function schemaCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function schemaReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (PDOException $e) {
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

$count = (int)$db->query(
    "SELECT COUNT(*) FROM sqlite_master
     WHERE type='table'
       AND name LIKE 'office_purchase_invoice_%'"
)->fetchColumn();

schemaCheck(
    $count === 3,
    'Evidence and audit tables created in memory'
);

$hash = hash('sha256','Testfactuur');

$q = $db->prepare(
    'INSERT INTO '.Schema::SUPPLIERS.'
     VALUES (4,?,?,?,?,?,?,?,?)'
);

$q->execute([
    101,201,501,$hash,
    'supplier-proof','reviewer',
    '2026-12-23T09:00:00Z',1
]);

schemaReject(
    fn() => $q->execute([
        102,201,502,$hash,
        'other-proof','reviewer',
        '2026-12-23T09:00:00Z',1
    ]),
    'Duplicate finance supplier identity rejected'
);

schemaReject(
    fn() => $q->execute([
        101,202,502,$hash,
        'other-proof','reviewer',
        '2026-12-23T09:00:00Z',1
    ]),
    'Duplicate CRM supplier identity rejected'
);

$a = $db->prepare(
    'INSERT INTO '.Schema::ALLOCATIONS.'
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
);

$row = [
    801,701,4,301,'TEST-ORDER-001',
    201,400000,501,$hash,'invoice-line-1',
    hash('sha256','posting'),
    'reviewer','2026-12-23T09:00:00Z',1
];

$a->execute($row);

schemaReject(
    fn() => $a->execute($row),
    'Duplicate financial allocation rejected'
);

$duplicate = $row;
$duplicate[0] = 802;

schemaReject(
    fn() => $a->execute($duplicate),
    'Same source document line cannot be reused'
);

$second = $row;
$second[0] = 803;
$second[9] = 'invoice-line-2';

$a->execute($second);

schemaCheck(
    (int)$db->query(
        'SELECT COUNT(*) FROM '.Schema::ALLOCATIONS
    )->fetchColumn() === 2,
    'Separate invoice lines remain supported'
);

schemaCheck(
    strlen(Schema::checksum()) === 64,
    'Schema checksum available'
);

echo "PURCHASE_INVOICE_EVIDENCE_SCHEMA_TEST=PASS\n";
