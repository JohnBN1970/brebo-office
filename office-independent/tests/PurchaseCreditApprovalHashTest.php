<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditTransaction.php';

use Brebo\Office\Finance\Center\PurchaseCreditTransaction;

function checkHash(bool $ok,string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$proposal = str_repeat('a',64);
$key = str_repeat('b',64);

$posting = [
    'id'=>100,
    'source_hash'=>str_repeat('c',64),
    'revision'=>1,
    'paid_cents'=>0,
    'g_cents'=>0,
    'status'=>'booked',
];

$history = [
    'history_by_line'=>[
        101=>[],
    ],
];

$settlement = [
    'open_payable_cents'=>90000,
    'refund_due_cents'=>0,
    'review_required'=>false,
];

$hash = static fn(
    array $p,
    array $h,
    array $s
): string =>
    PurchaseCreditTransaction::approvalHash(
        $proposal,$key,$p,$h,$s
    );

$original = $hash(
    $posting,$history,$settlement
);

checkHash(
    strlen($original) === 64,
    'Valid approval hash'
);

checkHash(
    $original === $hash(
        $posting,$history,$settlement
    ),
    'Unchanged proposal remains stable'
);

foreach ([
    'revision'=>2,
    'paid_cents'=>10000,
    'g_cents'=>5000,
    'status'=>'reversed',
    'source_hash'=>str_repeat('d',64),
    'id'=>200,
] as $field=>$value) {
    $changed = $posting;
    $changed[$field] = $value;

    checkHash(
        $original !== $hash(
            $changed,$history,$settlement
        ),
        'Changed '.$field.' invalidates approval'
    );
}

$changedHistory = $history;

$changedHistory['history_by_line'][101][] = [
    'id'=>501,
    'gross_cents'=>10000,
];

checkHash(
    $original !== $hash(
        $posting,$changedHistory,$settlement
    ),
    'Previous credit invalidates approval'
);

$changedSettlement = $settlement;
$changedSettlement['open_payable_cents'] = 80000;

checkHash(
    $original !== $hash(
        $posting,$history,$changedSettlement
    ),
    'Changed settlement invalidates approval'
);

echo "PURCHASE_CREDIT_APPROVAL_HASH_TEST=PASS".PHP_EOL;
