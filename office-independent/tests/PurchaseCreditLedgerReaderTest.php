<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditLedgerReader.php';

use Brebo\Office\Finance\Center\PurchaseCreditLedgerReader as Reader;

function ledgerCheck(
    bool $ok,
    string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function ledgerRejected(Closure $action): bool
{
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$posting = [
    'id'=>101,
    'source_kind'=>'purchase',
    'status'=>'booked',
    'source_hash'=>str_repeat('a',64),
    'snapshot_json'=>json_encode([
        'supplier_id'=>20,
        'currency'=>'EUR',
    ]),
    'lines'=>[
        [
            'id'=>501,
            'office_project_id'=>4,
            'category'=>'material',
            'net_cents'=>400000,
            'vat_cents'=>84000,
            'gross_cents'=>484000,
        ],
    ],
];

$r = Reader::selectOriginal(
    101,4,20,[$posting]
);

ledgerCheck(
    $r['original_posting_id'] === 101,
    'Canonical posting selected'
);

ledgerCheck(
    $r['lines'][501]['net_cents'] === 400000,
    'Canonical original amount retained'
);

ledgerCheck(
    $r['supplier_id'] === 20,
    'Original supplier retained'
);

ledgerCheck(
    $r['project_id'] === 4,
    'Original project retained'
);

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        102,4,20,[$posting]
    )),
    'Unknown posting rejected'
);

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        101,4,20,[]
    )),
    'Unavailable posting rejected'
);

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        101,4,20,[$posting,$posting]
    )),
    'Duplicate posting rejected'
);

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        101,5,20,[$posting]
    )),
    'Other project rejected'
);

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        101,4,21,[$posting]
    )),
    'Other supplier rejected'
);

$reversed = $posting;
$reversed['status'] = 'reversed';

ledgerCheck(
    ledgerRejected(fn()=>Reader::selectOriginal(
        101,4,20,[$reversed]
    )),
    'Reversed original rejected'
);

ledgerCheck(
    $r['credit_history_complete'] === false,
    'Incomplete credit history explicitly reported'
);

ledgerCheck(
    $r['booking_authorized'] === false,
    'Read operation cannot authorize booking'
);

echo "PURCHASE_CREDIT_LEDGER_READER_TEST=PASS\n";
