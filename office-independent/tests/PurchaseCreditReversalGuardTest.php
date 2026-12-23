<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditReversalGuard.php';

use Brebo\Office\Finance\Center\PurchaseCreditReversalGuard as Guard;

function reversalCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function reversalRejected(Closure $action): bool
{
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$purchase = [
    'id'=>101,
    'source_kind'=>'purchase',
];

$credit = [
    'id'=>201,
    'source_kind'=>'purchase_credit',
    'status'=>'booked',
    'snapshot_json'=>json_encode([
        'original_posting_id'=>101,
    ]),
];

Guard::requireReversalAllowed($purchase,[]);

reversalCheck(
    true,
    'Ordinary purchase reversal preserved'
);

reversalCheck(
    reversalRejected(
        fn()=>Guard::requireReversalAllowed(
            $purchase,[$credit]
        )
    ),
    'Original invoice with active credit protected'
);

reversalCheck(
    reversalRejected(
        fn()=>Guard::requireReversalAllowed(
            $credit,[]
        )
    ),
    'Direct credit reversal blocked'
);

$other = $credit;
$other['snapshot_json'] = json_encode([
    'original_posting_id'=>999,
]);

Guard::requireReversalAllowed(
    $purchase,[$other]
);

reversalCheck(
    true,
    'Unrelated credit excluded'
);

$reversed = $credit;
$reversed['status'] = 'reversed';

Guard::requireReversalAllowed(
    $purchase,[$reversed]
);

reversalCheck(
    true,
    'Reversed credit excluded'
);

$invalid = $credit;
$invalid['snapshot_json'] = 'invalid';

reversalCheck(
    reversalRejected(
        fn()=>Guard::requireReversalAllowed(
            $purchase,[$invalid]
        )
    ),
    'Invalid credit reference fails closed'
);

Guard::requireReversalAllowed(
    ['id'=>5,'source_kind'=>'manual'],
    [$credit]
);

reversalCheck(
    true,
    'Manual posting unaffected'
);

$source = file_get_contents(
    __DIR__.'/../src/Finance/Center/Ledger.php'
);

reversalCheck(
    str_contains(
        $source,
        'PurchaseCreditReversalGuard::requireReversalAllowed('
    ),
    'Reversal guard connected to Ledger'
);

echo "PURCHASE_CREDIT_REVERSAL_GUARD_TEST=PASS\n";
