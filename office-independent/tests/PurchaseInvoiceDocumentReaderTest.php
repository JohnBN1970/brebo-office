<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDocumentReader.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceDocumentReader;

function readerReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException $e) {
        echo "PASS: $name\n";
        return;
    }

    throw new RuntimeException($name);
}

// Isolated in-memory test database.
$db = new PDO('sqlite::memory:');
$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

$reader = new PurchaseInvoiceDocumentReader(
    $db,
    static fn(int $p, int $d): bool => false
);

readerReject(
    fn() => $reader->read(4,501),
    'Unauthorized document denied before database read'
);

$db->exec(
    'CREATE TABLE office_documents (
        id INTEGER PRIMARY KEY,
        original_id INTEGER,
        lifecycle_status TEXT
    )'
);

$db->exec(
    'CREATE TABLE office_document_originals (
        id INTEGER PRIMARY KEY,
        storage_provider TEXT,
        storage_key TEXT,
        sha256 TEXT,
        byte_size INTEGER
    )'
);

$db->exec(
    'CREATE TABLE office_document_contexts (
        document_id INTEGER,
        context_type TEXT,
        context_id TEXT
    )'
);

$reader = new PurchaseInvoiceDocumentReader(
    $db,
    static fn(int $p, int $d): bool => true
);

readerReject(
    fn() => $reader->read(4,501),
    'Missing document rejected'
);

$hash = hash('sha256','test');

$q = $db->prepare(
    'INSERT INTO office_document_originals
     VALUES (1,?,?,?,4)'
);

$q->execute([
    'office_private',
    'fixture',
    $hash
]);

$db->exec(
    "INSERT INTO office_documents
     VALUES (501,1,'active')"
);

readerReject(
    fn() => $reader->read(4,501),
    'Document without project context rejected'
);

$db->exec(
    "INSERT INTO office_document_contexts
     VALUES (501,'project','8')"
);

readerReject(
    fn() => $reader->read(4,501),
    'Cross-project document rejected before storage access'
);

$db->exec(
    "UPDATE office_documents
     SET lifecycle_status='archived'"
);

readerReject(
    fn() => $reader->read(8,501),
    'Archived document rejected'
);

echo "PURCHASE_INVOICE_DOCUMENT_READER_TEST=PASS\n";
