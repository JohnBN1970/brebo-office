<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/OfficeFinanceAccess.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReceiptReader.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReceiptReader;

function checkReceiptReader(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$db = new PDO('sqlite::memory:');

$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

$db->exec("
CREATE TABLE office_operator_accounts (
    id INTEGER PRIMARY KEY,
    active INTEGER
);

CREATE TABLE office_module_permissions (
    operator_id INTEGER,
    module TEXT,
    permission TEXT
);

CREATE TABLE office_project_memberships (
    operator_id INTEGER,
    project_id INTEGER,
    permission TEXT
);

CREATE TABLE office_work_budget_purchase_orders (
    id INTEGER PRIMARY KEY,
    project_id INTEGER,
    status TEXT
);

CREATE TABLE office_work_budget_purchase_order_lines (
    id INTEGER PRIMARY KEY,
    order_id INTEGER,
    quantity_milli INTEGER
);

CREATE TABLE office_work_budget_receipts (
    id INTEGER PRIMARY KEY,
    order_line_id INTEGER,
    receipt_key TEXT,
    quantity_milli INTEGER
);

INSERT INTO office_operator_accounts VALUES
    (1,1),(2,1),(3,0),(4,1);

INSERT INTO office_module_permissions VALUES
    (1,'finance','read'),
    (2,'finance','read'),
    (3,'finance','read');

INSERT INTO office_project_memberships VALUES
    (1,4,'manage'),
    (2,5,'read'),
    (3,4,'manage'),
    (4,4,'manage');

INSERT INTO office_work_budget_purchase_orders VALUES
    (10,4,'issued'),
    (11,4,'draft'),
    (20,5,'issued');

INSERT INTO office_work_budget_purchase_order_lines VALUES
    (100,10,10000),
    (101,10,5000),
    (110,11,10000),
    (200,20,10000);

INSERT INTO office_work_budget_receipts VALUES
    (1,100,'R-001',4000),
    (2,100,'R-002',6000),
    (3,101,'R-003',2000),
    (4,110,'R-004',10000),
    (5,200,'R-005',10000);
");

$reader = new PurchaseInvoiceReceiptReader(
    $db,'1'
);

$result = $reader->read(4);

checkReceiptReader(
    count($result['lines']) === 2,
    'Only issued project order lines included'
);

checkReceiptReader(
    count($result['orders']) === 1,
    'Only issued project orders included'
);

checkReceiptReader(
    $result['lines'][100]['status']
        === 'received',
    'Complete receipt detected'
);

checkReceiptReader(
    $result['lines'][101]['status']
        === 'partially_received',
    'Partial receipt detected'
);

checkReceiptReader(
    $result['lines'][101]
        ['remaining_quantity_milli'] === 3000,
    'Remaining delivery quantity correct'
);

checkReceiptReader(
    !isset($result['lines'][110]),
    'Draft order excluded'
);

checkReceiptReader(
    !isset($result['lines'][200]),
    'Foreign project excluded'
);

checkReceiptReader(
    $result['receipt_cost_cents'] === 0,
    'No additional costs'
);

checkReceiptReader(
    $result['commitment_adjustment_cents'] === 0,
    'No financial commitment reduction'
);

checkReceiptReader(
    $result['consistent_snapshot_verified'] === false,
    'Unverified snapshot not declared complete'
);

foreach (['2','3','4'] as $actor) {
    $blocked = false;

    try {
        (new PurchaseInvoiceReceiptReader(
            $db,$actor
        ))->read(4);
    } catch (DomainException $e) {
        $blocked = true;
    }

    checkReceiptReader(
        $blocked,
        'Unauthorized actor '.$actor.' rejected'
    );
}

checkReceiptReader(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_work_budget_receipts'
    )->fetchColumn() === 5,
    'Original receipt records unchanged'
);

echo "PURCHASE_INVOICE_RECEIPT_READER=PASS\n";
