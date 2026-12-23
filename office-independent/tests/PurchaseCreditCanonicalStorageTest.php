<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Finance/Center/Schema.php';
require_once __DIR__.'/../src/Finance/Center/PurchaseCreditPersistence.php';
require_once __DIR__.'/../src/Finance/Center/PurchaseCreditHistory.php';

use Brebo\Office\Finance\Center\Schema;
use Brebo\Office\Finance\Center\Amounts;
use Brebo\Office\Finance\Center\PurchaseCreditPersistence;
use Brebo\Office\Finance\Center\PurchaseCreditHistory;

function canonicalCheck(bool $ok,string $name): void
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

foreach (Schema::statements(true) as $sql) {
    $db->exec($sql);
}

$hash = str_repeat('a',64);

$original = [
    'original_posting_id'=>101,
    'original_source_hash'=>$hash,
    'project_id'=>4,
    'supplier_id'=>20,
    'lines'=>[
        501=>[
            'id'=>501,
            'category'=>'direct',
            'net_cents'=>1000000,
            'vat_cents'=>210000,
            'gross_cents'=>1210000,
        ],
    ],
];

$proposal = [
    'source_kind'=>'purchase_credit',
    'original_posting_id'=>101,
    'original_source_hash'=>$hash,
    'supplier_id'=>20,
    'project_id'=>4,
    'invoice_number'=>'CN-001',
    'currency'=>'EUR',
    'net_cents'=>-100000,
    'vat_cents'=>-21000,
    'gross_cents'=>-121000,
    'lines'=>[
        [
            'original_line_id'=>501,
            'office_project_id'=>4,
            'category'=>'direct',
            'net_cents'=>-100000,
            'vat_cents'=>-21000,
            'gross_cents'=>-121000,
        ],
    ],
];

$db->beginTransaction();

$id = PurchaseCreditPersistence::insert(
    $db,
    'test-operator',
    $proposal,
    '2026-12-23',
    'Testleverancier / CN-001',
    Amounts::hash(['20','cn-001'])
);

$q = $db->prepare(
    'SELECT * FROM office_finance_postings
     WHERE id=?'
);

$q->execute([$id]);

$posting = $q->fetch(PDO::FETCH_ASSOC);

$q = $db->prepare(
    'SELECT * FROM office_finance_posting_lines
     WHERE posting_id=?'
);

$q->execute([$id]);

$posting['lines'] = $q->fetchAll(PDO::FETCH_ASSOC);

canonicalCheck(
    $posting['status'] === 'booked',
    'Canonical posting status'
);

canonicalCheck(
    (int)$posting['revision'] === 1,
    'Canonical revision initialized'
);

canonicalCheck(
    (int)$posting['paid_cents'] === 0,
    'No artificial payment created'
);

canonicalCheck(
    (int)$posting['net_cents'] === -100000,
    'Signed credit amount retained'
);

$history = PurchaseCreditHistory::project(
    $original,
    [$posting]
);

canonicalCheck(
    $history['history_projection_valid'] === true,
    'Persisted credit accepted by history reader'
);

canonicalCheck(
    count($history['history_by_line'][501]) === 1,
    'Credit linked to original invoice line'
);

canonicalCheck(
    $history['history_by_line'][501][0]['net_cents']
        === 100000,
    'Credit history amount correct'
);

canonicalCheck(
    $history['credit_posting_count'] === 1,
    'Credit counted exactly once'
);

canonicalCheck(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_finance_center_audit'
    )->fetchColumn() === 1,
    'Canonical audit event stored'
);

canonicalCheck(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_finance_cash_records'
    )->fetchColumn() === 0,
    'No cash transaction created'
);

$db->rollBack();

canonicalCheck(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_finance_postings'
    )->fetchColumn() === 0,
    'Canonical transaction rollback'
);

echo "PURCHASE_CREDIT_CANONICAL_STORAGE_TEST=PASS\n";
