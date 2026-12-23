<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditSettlement.php';

use Brebo\Office\Finance\Center\PurchaseCreditSettlement as Settlement;

function settlementCheck(
    bool $ok,
    string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function settlementRejected(
    Closure $action
): bool {
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$r = Settlement::calculate(121000,0,0);

settlementCheck(
    $r['open_payable_cents'] === 121000,
    'Unpaid original invoice'
);

$r = Settlement::calculate(121000,0,24200);

settlementCheck(
    $r['open_payable_cents'] === 96800,
    'Partial credit reduces payable'
);

$r = Settlement::calculate(
    121000,48400,24200
);

settlementCheck(
    $r['open_payable_cents'] === 48400,
    'Payment and credit combined'
);

$r = Settlement::calculate(
    121000,121000,24200
);

settlementCheck(
    $r['refund_due_cents'] === 24200,
    'Paid invoice creates refund receivable'
);

settlementCheck(
    $r['open_payable_cents'] === 0,
    'Refund never becomes negative payable'
);

settlementCheck(
    $r['state'] === 'refund_due',
    'Refund separately classified'
);

$r = Settlement::calculate(121000,0,121000);

settlementCheck(
    $r['state'] === 'settled',
    'Full credit settles unpaid invoice'
);

$r = Settlement::calculate(
    121000,121000,121000
);

settlementCheck(
    $r['refund_due_cents'] === 121000,
    'Full credit after full payment'
);

$r = Settlement::calculate(
    121000,0,24200,30000
);

settlementCheck(
    $r['review_required'] === true,
    'G-account credit requires review'
);

settlementCheck(
    $r['payment_limit_cents'] === null,
    'Uncertain G-account allocation blocked'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::validatePayment($r,100)
    ),
    'G-account payment cannot proceed automatically'
);

$r = Settlement::calculate(
    121000,48400,24200
);

Settlement::validatePayment($r,48400);

settlementCheck(
    true,
    'Exact remaining payment accepted'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::validatePayment($r,48401)
    ),
    'Overpayment blocked'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::validatePayment($r,0)
    ),
    'Zero payment rejected'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::calculate(
            121000,0,121001
        )
    ),
    'Excessive credit rejected'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::calculate(
            121000,121001,0
        )
    ),
    'Invalid existing payment rejected'
);

settlementCheck(
    settlementRejected(
        fn()=>Settlement::calculate(
            121000,0,-1
        )
    ),
    'Negative input rejected'
);

settlementCheck(
    $r['automatic_payment_authorized'] === false,
    'Calculation cannot authorize payment'
);

settlementCheck(
    $r['automatic_refund_authorized'] === false,
    'Calculation cannot authorize refund'
);

echo "PURCHASE_CREDIT_SETTLEMENT_TEST=PASS\n";
