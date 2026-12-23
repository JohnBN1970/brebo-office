<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditPaymentGuard.php';

use Brebo\Office\Finance\Center\PurchaseCreditPaymentGuard as Guard;

function guardCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function guardRejected(Closure $action): bool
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
    'source_kind'=>'purchase_credit',
    'status'=>'booked',
    'snapshot_json'=>json_encode([
        'original_posting_id'=>101,
    ]),
];

Guard::requirePaymentAllowed($purchase,[]);

guardCheck(
    true,
    'Ordinary purchase payment preserved'
);

guardCheck(
    guardRejected(
        fn()=>Guard::requirePaymentAllowed(
            $purchase,[$credit]
        )
    ),
    'Credited invoice payment blocked'
);

guardCheck(
    guardRejected(
        fn()=>Guard::requirePaymentAllowed(
            $credit,[]
        )
    ),
    'Direct credit payment blocked'
);

$other = $credit;
$other['snapshot_json'] = json_encode([
    'original_posting_id'=>999,
]);

Guard::requirePaymentAllowed(
    $purchase,[$other]
);

guardCheck(
    true,
    'Unrelated credit does not block payment'
);

$reversed = $credit;
$reversed['status'] = 'reversed';

Guard::requirePaymentAllowed(
    $purchase,[$reversed]
);

guardCheck(
    true,
    'Reversed credit excluded'
);

$draft = $credit;
$draft['status'] = 'draft';

Guard::requirePaymentAllowed(
    $purchase,[$draft]
);

guardCheck(
    true,
    'Draft credit excluded'
);

$invalid = $credit;
$invalid['snapshot_json'] = 'invalid';

guardCheck(
    guardRejected(
        fn()=>Guard::requirePaymentAllowed(
            $purchase,[$invalid]
        )
    ),
    'Invalid credit reference fails closed'
);

Guard::requirePaymentAllowed(
    ['id'=>5,'source_kind'=>'manual'],
    [$credit]
);

guardCheck(
    true,
    'Manual payment unaffected'
);

guardCheck(
    guardRejected(
        fn()=>Guard::requirePaymentAllowed(
            ['id'=>0,'source_kind'=>'purchase'],
            []
        )
    ),
    'Invalid purchase identity rejected'
);

$source = file_get_contents(
    __DIR__.'/../src/Finance/Center/Ledger.php'
);

guardCheck(
    str_contains(
        $source,
        'PurchaseCreditPaymentGuard::requirePaymentAllowed('
    ),
    'Guard connected to Ledger'
);

echo "PURCHASE_CREDIT_PAYMENT_GUARD_TEST=PASS\n";
