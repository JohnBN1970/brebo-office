<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceAccess.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceEvidenceRegistration.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceAccess;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceRegistration as Registration;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;

function accessCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function accessReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException $error) {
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
    ('manager',1),
    ('reader',1),
    ('inactive',0),
    ('project-only',1)"
);

$db->exec(
    "INSERT INTO office_module_permissions VALUES
    ('manager','finance','read'),
    ('manager','finance','draft_edit'),
    ('reader','finance','read'),
    ('inactive','finance','read'),
    ('inactive','finance','draft_edit')"
);

$db->exec(
    "INSERT INTO office_project_memberships VALUES
    ('manager',4,'manage'),
    ('manager',5,'read'),
    ('reader',4,'read'),
    ('inactive',4,'manage'),
    ('project-only',4,'manage')"
);

$manager = new PurchaseInvoiceAccess(
    $db,'manager'
);

$reader = new PurchaseInvoiceAccess(
    $db,'reader'
);

$inactive = new PurchaseInvoiceAccess(
    $db,'inactive'
);

$projectOnly = new PurchaseInvoiceAccess(
    $db,'project-only'
);

accessCheck(
    $manager->allows(4,'read'),
    'Authorized manager can read'
);

accessCheck(
    $manager->allows(4,'write'),
    'Finance editor with project manage can register'
);

accessCheck(
    $manager->allows(5,'read'),
    'Read-only project remains visible'
);

accessCheck(
    !$manager->allows(5,'write'),
    'Project read permission cannot register evidence'
);

accessCheck(
    $reader->allows(4,'read'),
    'Finance reader can read'
);

accessCheck(
    !$reader->allows(4,'write'),
    'Finance reader cannot register evidence'
);

accessCheck(
    !$inactive->allows(4,'read'),
    'Inactive operator denied'
);

accessCheck(
    !$projectOnly->allows(4,'write'),
    'Project management alone grants no Finance rights'
);

accessCheck(
    !$manager->allows(99,'read'),
    'Unassigned project denied'
);

accessCheck(
    !$manager->allows(4,'unknown'),
    'Unknown permission denied'
);

$authorize = $manager->evidenceAuthorization();

accessCheck(
    $authorize('manager',4,'write'),
    'Evidence store authorization callback connected'
);

accessCheck(
    !$authorize('reader',4,'write'),
    'Different actor cannot reuse authorization'
);

accessCheck(
    Registration::registered($db) === false,
    'Missing migration remains disabled'
);

$db->exec(
    'CREATE TABLE office_development_migrations (
        migration_id TEXT PRIMARY KEY,
        checksum TEXT
    )'
);

$ddl = Schema::statements(true);

$db->exec($ddl[0]);

accessReject(
    fn() => Registration::registered($db),
    'Partial schema rejected'
);

$db->exec($ddl[1]);
$db->exec($ddl[2]);

accessReject(
    fn() => Registration::registered($db),
    'Unregistered evidence schema rejected'
);

$q = $db->prepare(
    'INSERT INTO office_development_migrations
     VALUES (?,?)'
);

$q->execute([
    Registration::ID,
    str_repeat('0',64)
]);

accessReject(
    fn() => Registration::registered($db),
    'Incorrect migration checksum rejected'
);

$q = $db->prepare(
    'UPDATE office_development_migrations
     SET checksum=?
     WHERE migration_id=?'
);

$q->execute([
    Schema::checksum(),
    Registration::ID
]);

accessCheck(
    Registration::registered($db),
    'Registered schema checksum recognized'
);

echo "PURCHASE_INVOICE_ACCESS_TEST=PASS\n";
