<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceLedgerCompleteness.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceLedgerCompleteness as Check;

function verify(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$invoice = [
    'id' => 101,
    'net_cents' => 400000,
    'source_kind' => 'purchase',
];

$partial = [
    'id' => 102,
    'net_cents' => 300000,
    'source_kind' => 'purchase',
];

$credit = [
    'id' => 103,
    'net_cents' => -100000,
    'source_kind' => 'purchase_credit',
];

$all = [$invoice, $partial, $credit];

verify(
    Check::compare($all,$all,true,true)['finance_complete'],
    'All invoices and credit included'
);

verify(
    Check::compare(
        $all,array_reverse($all),true,true
    )['finance_complete'],
    'Ordering does not affect completeness'
);

verify(
    !Check::compare(
        $all,[$invoice,$partial],true,true
    )['finance_complete'],
    'Missing credit blocked'
);

verify(
    !Check::compare(
        $all,[$invoice,$credit],true,true
    )['finance_complete'],
    'Missing partial invoice blocked'
);

verify(
    !Check::compare(
        $all,$all,false,true
    )['finance_complete'],
    'Unverified authorization scope blocked'
);

verify(
    !Check::compare(
        $all,$all,true,false
    )['finance_complete'],
    'Inconsistent snapshot blocked'
);

$changed = $all;
$changed[0]['net_cents'] += 100;
$changed[1]['net_cents'] -= 100;

verify(
    !Check::compare(
        $all,$changed,true,true
    )['finance_complete'],
    'Equal totals with changed lines blocked'
);

verify(
    Check::compare([],[],true,true)['finance_complete'],
    'Verified empty ledger accepted'
);

verify(
    !Check::compare([],[],false,true)['finance_complete'],
    'Unverified empty ledger blocked'
);

try {
    Check::compare(
        $all,[$invoice,$invoice],true,true
    );

    throw new RuntimeException(
        'Duplicate line not rejected'
    );
} catch (DomainException $e) {
    echo "PASS: Duplicate line rejected".PHP_EOL;
}

echo "LEDGER_COMPLETENESS_TEST=PASS".PHP_EOL;
