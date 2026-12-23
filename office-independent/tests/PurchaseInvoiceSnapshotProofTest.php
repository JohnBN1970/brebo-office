<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSnapshotProof.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceSnapshotProof;

function proofCheck(
    bool $condition,
    string $label
): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$proof = [
    'ledger_line_count_matches'=>true,
    'ledger_lines_compared'=>true,
    'ledger_line_identity_matches'=>true,
    'ledger_amounts_match'=>true,
];

$result =
    PurchaseInvoiceSnapshotProof::ledger(
        $proof,true
    );

proofCheck(
    $result['finance_complete'] === true,
    'Complete ledger comparison accepted'
);

proofCheck(
    $result['ledger_scope_complete'] === true,
    'Ledger scope verified'
);

proofCheck(
    $result['ledger_totals_verified'] === true,
    'Ledger totals verified'
);

foreach ($proof as $key=>$value) {
    $invalid = $proof;
    $invalid[$key] = false;

    $result =
        PurchaseInvoiceSnapshotProof::ledger(
            $invalid,true
        );

    proofCheck(
        $result['finance_complete'] === false,
        'Failed comparison blocks proof: '.$key
    );

    unset($invalid[$key]);

    $result =
        PurchaseInvoiceSnapshotProof::ledger(
            $invalid,true
        );

    proofCheck(
        $result['finance_complete'] === false,
        'Missing comparison blocks proof: '.$key
    );
}

$result =
    PurchaseInvoiceSnapshotProof::ledger(
        $proof,false
    );

proofCheck(
    $result['finance_complete'] === false,
    'Uncompleted snapshot rejected'
);

$result =
    PurchaseInvoiceSnapshotProof::ledger(
        [],true
    );

proofCheck(
    $result['finance_complete'] === false,
    'Missing source rejected'
);

$invalid = $proof;
$invalid['ledger_amounts_match'] = 1;

$result =
    PurchaseInvoiceSnapshotProof::ledger(
        $invalid,true
    );

proofCheck(
    $result['finance_complete'] === false,
    'Non-boolean evidence rejected'
);

echo "PURCHASE_INVOICE_SNAPSHOT_PROOF=PASS\n";
