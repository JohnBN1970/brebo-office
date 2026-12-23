<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditTransaction.php';

use Brebo\Office\Finance\Center\PurchaseCreditTransaction as Transaction;
use Brebo\Office\Finance\Center\Amounts;

function transactionCheck(
    bool $ok,
    string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function transactionRejected(
    Closure $action
): bool {
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$key = Transaction::documentKey(
    20,'CN-2026-001'
);

transactionCheck(
    $key === Amounts::hash([
        '20','cn-2026-001'
    ]),
    'Existing Ledger document key reused'
);

transactionCheck(
    $key === Transaction::documentKey(
        20,'cn-2026-001'
    ),
    'Case insensitive invoice identity'
);

transactionCheck(
    $key === Transaction::documentKey(
        20,' CN-2026-001 '
    ),
    'Whitespace normalized'
);

transactionCheck(
    $key !== Transaction::documentKey(
        21,'CN-2026-001'
    ),
    'Different supplier identity'
);

transactionCheck(
    $key !== Transaction::documentKey(
        20,'CN-2026-002'
    ),
    'Different invoice identity'
);

transactionCheck(
    transactionRejected(
        fn()=>Transaction::documentKey(0,'CN-001')
    ),
    'Invalid supplier rejected'
);

transactionCheck(
    transactionRejected(
        fn()=>Transaction::documentKey(20,' ')
    ),
    'Empty invoice number rejected'
);

transactionCheck(
    transactionRejected(
        fn()=>Transaction::requireUnusedDocument(
            $key,
            [['id'=>1,'document_key'=>$key]]
        )
    ),
    'Duplicate supplier document rejected'
);

Transaction::requireUnusedDocument(
    $key,
    [['id'=>2,'document_key'=>'other']]
);

transactionCheck(
    true,
    'Unrelated supplier document accepted'
);

Transaction::requireUnusedDocument($key,[]);

transactionCheck(
    true,
    'Unused document accepted'
);

$db = new PDO('sqlite::memory:');
$service = new Transaction($db,'test-operator');

transactionCheck(
    transactionRejected(
        fn()=>$service->preview(
            1,4,20,'CN-001',[]
        )
    ),
    'Unsupported transaction driver rejected'
);

$db->beginTransaction();

transactionCheck(
    transactionRejected(
        fn()=>$service->preview(
            1,4,20,'CN-001',[]
        )
    ),
    'Nested transaction rejected'
);

transactionCheck(
    $db->inTransaction(),
    'Existing transaction preserved'
);

$db->rollBack();

echo "PURCHASE_CREDIT_TRANSACTION_TEST=PASS\n";
