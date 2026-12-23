<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSupplierRegistry.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceSupplierRegistry;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceRegistration as Registration;

function registryCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function registryReject(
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
        id TEXT PRIMARY KEY,active INTEGER
    )'
);

$db->exec(
    'CREATE TABLE office_module_permissions (
        operator_id TEXT,module TEXT,permission TEXT
    )'
);

$db->exec(
    'CREATE TABLE office_project_memberships (
        operator_id TEXT,project_id INTEGER,permission TEXT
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
    ('manager',5,'manage'),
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

$hash = hash('sha256','Testleverancier');

$readSources = static fn(int $project): array => [
    'project_id'=>$project,
    'relations'=>[
        ['id'=>101],
        ['id'=>102],
    ],
    'suppliers'=>[
        ['id'=>201],
        ['id'=>202],
    ],
];

$readDocument = static function (
    int $project,
    int $id
) use (&$hash): array {
    return [
        'document_id'=>$id,
        'project_id'=>$project,
        'sha256'=>$hash,
        'integrity_verified'=>true,
    ];
};

$registry = new PurchaseInvoiceSupplierRegistry(
    $db,'manager',$readSources,$readDocument
);

$reader = new PurchaseInvoiceSupplierRegistry(
    $db,'reader',$readSources,$readDocument
);

$p = $registry->prepare(
    4,101,201,501,'Leveranciersbewijs'
);

registryCheck(
    $p['verified'] === false,
    'Preparation does not approve supplier'
);

registryReject(
    fn() => $reader->prepare(
        4,101,201,501,'Bewijs'
    ),
    'Read-only operator cannot approve'
);

registryReject(
    fn() => $registry->prepare(
        4,999,201,501,'Bewijs'
    ),
    'Unknown CRM supplier rejected'
);

registryReject(
    fn() => $registry->prepare(
        4,101,999,501,'Bewijs'
    ),
    'Unknown Finance supplier rejected'
);

registryReject(
    fn() => $registry->approve(
        4,101,201,501,'Leveranciersbewijs',
        str_repeat('0',64),'Controle'
    ),
    'Changed approval snapshot rejected'
);

$registry->approve(
    4,101,201,501,'Leveranciersbewijs',
    $p['review_hash'],'Leverancier gecontroleerd'
);

$r = $registry->read(4);

registryCheck(
    $r['supplier_map'] === [101=>201],
    'Approved supplier mapping retained'
);

registryCheck(
    $reader->read(4)['supplier_map'] === [101=>201],
    'Authorized reader can reuse supplier mapping'
);

registryCheck(
    $r['mapping_complete'] === false,
    'Unmapped supplier remains open'
);

registryCheck(
    $registry->read(5)['supplier_map'] === [],
    'Other project cannot reuse private evidence'
);

registryReject(
    fn() => $registry->approve(
        4,101,201,501,'Leveranciersbewijs',
        $p['review_hash'],'Dubbel'
    ),
    'Duplicate supplier registration rejected'
);

$p2 = $registry->prepare(
    4,102,201,502,'Ander bewijs'
);

registryReject(
    fn() => $registry->approve(
        4,102,201,502,'Ander bewijs',
        $p2['review_hash'],'Conflict'
    ),
    'Conflicting supplier identity rejected'
);

$originalHash = $hash;
$hash = hash('sha256','Gewijzigd document');

registryCheck(
    $registry->read(4)['supplier_map'] === [],
    'Changed document invalidates supplier mapping'
);

$hash = $originalHash;

$db->exec(
    'UPDATE '.Schema::SUPPLIERS.
    ' SET supplier_id=202 WHERE relation_id=101'
);

registryCheck(
    $registry->read(4)['supplier_map'] === [],
    'Changed supplier mapping rejected by audit'
);

registryCheck(
    !$db->inTransaction(),
    'Rejected registrations close transaction'
);

echo "PURCHASE_INVOICE_SUPPLIER_REGISTRY_TEST=PASS\n";
