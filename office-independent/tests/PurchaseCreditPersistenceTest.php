<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditPersistence.php';

use Brebo\Office\Finance\Center\PurchaseCreditPersistence as Store;
use Brebo\Office\Finance\Center\Amounts;

function storageCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$db = new PDO('sqlite::memory:');

$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

$db->exec(
    'CREATE TABLE office_finance_postings (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source_key TEXT UNIQUE,
        document_key TEXT UNIQUE,
        source_kind TEXT,
        source_id INTEGER,
        document_ref TEXT,
        booking_date TEXT,
        operator_id TEXT,
        net_cents INTEGER,
        vat_cents INTEGER,
        gross_cents INTEGER,
        g_cents INTEGER,
        cash_due INTEGER,
        source_hash TEXT,
        snapshot_json TEXT,
        created_at TEXT,
        status TEXT DEFAULT "booked"
    )'
);

$db->exec(
    'CREATE TABLE office_finance_posting_lines (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        posting_id INTEGER,
        office_project_id INTEGER,
        category TEXT,
        net_cents INTEGER,
        vat_cents INTEGER,
        gross_cents INTEGER,
        description TEXT
    )'
);

$db->exec(
    'CREATE TABLE office_finance_center_audit (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        operator_id TEXT,
        event TEXT,
        entity_id INTEGER,
        detail_json TEXT,
        created_at TEXT
    )'
);

$proposal = [
    'source_kind'=>'purchase_credit',
    'original_posting_id'=>101,
    'original_source_hash'=>str_repeat('a',64),
    'supplier_id'=>20,
    'project_id'=>4,
    'invoice_number'=>'CN-001',
    'net_cents'=>-150000,
    'vat_cents'=>-31500,
    'gross_cents'=>-181500,
    'lines'=>[
        [
            'original_line_id'=>501,
            'office_project_id'=>4,
            'category'=>'direct',
            'net_cents'=>-100000,
            'vat_cents'=>-21000,
            'gross_cents'=>-121000,
        ],
        [
            'original_line_id'=>502,
            'office_project_id'=>4,
            'category'=>'direct',
            'net_cents'=>-50000,
            'vat_cents'=>-10500,
            'gross_cents'=>-60500,
        ],
    ],
];

$key = Amounts::hash(['20','cn-001']);

$db->beginTransaction();

$id = Store::insert(
    $db,
    'test-operator',
    $proposal,
    '2026-12-23',
    'Testleverancier / CN-001',
    $key
);

$p = $db->query(
    'SELECT * FROM office_finance_postings'
)->fetch(PDO::FETCH_ASSOC);

storageCheck(
    $id > 0,
    'Credit posting created'
);

storageCheck(
    $p['source_kind'] === 'purchase_credit',
    'Credit type retained'
);

storageCheck(
    (int)$p['source_id'] === 101,
    'Original posting linked'
);

storageCheck(
    (int)$p['gross_cents'] === -181500,
    'Signed gross amount stored'
);

storageCheck(
    (int)$p['cash_due'] === 0,
    'Direct credit payment disabled'
);

$snapshot = json_decode(
    $p['snapshot_json'],
    true,
    512,
    JSON_THROW_ON_ERROR
);

storageCheck(
    count($snapshot['credit_line_references']) === 2,
    'Original invoice line references stored'
);

storageCheck(
    $p['source_hash'] === Amounts::hash($snapshot),
    'Final snapshot hash verified'
);

storageCheck(
    (int)$db->query(
        'SELECT COUNT(*)
         FROM office_finance_posting_lines'
    )->fetchColumn() === 2,
    'Both credit lines stored'
);

storageCheck(
    (int)$db->query(
        "SELECT COUNT(*)
         FROM office_finance_center_audit
         WHERE event='purchase_credit_booked'"
    )->fetchColumn() === 1,
    'Credit audit event stored'
);

$duplicate = false;

try {
    Store::insert(
        $db,
        'test-operator',
        $proposal,
        '2026-12-23',
        'Testleverancier / CN-001',
        $key
    );
} catch (PDOException $error) {
    $duplicate = true;
}

storageCheck(
    $duplicate,
    'Duplicate document blocked by unique key'
);

$db->rollBack();

foreach ([
    'office_finance_postings',
    'office_finance_posting_lines',
    'office_finance_center_audit'
] as $table) {
    storageCheck(
        (int)$db->query(
            'SELECT COUNT(*) FROM '.$table
        )->fetchColumn() === 0,
        'Rollback verified: '.$table
    );
}

$blocked = false;

try {
    Store::insert(
        $db,
        'test-operator',
        $proposal,
        '2026-12-23',
        'Testleverancier / CN-001',
        $key
    );
} catch (DomainException $error) {
    $blocked = true;
}

storageCheck(
    $blocked,
    'Storage outside transaction blocked'
);

echo "PURCHASE_CREDIT_PERSISTENCE_TEST=PASS\n";
