<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditAmounts.php';

use Brebo\Office\Finance\Center\PurchaseCreditAmounts as Credit;

function check(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function amounts(int $net,int $vat): array
{
    return [
        'net_cents'=>$net,
        'vat_cents'=>$vat,
        'gross_cents'=>$net+$vat,
    ];
}

function rejected(Closure $action): bool
{
    try {
        $action();
    } catch (DomainException $error) {
        return true;
    }

    return false;
}

$original = amounts(400000,84000);
$credit = amounts(100000,21000);

$r = Credit::calculate($original,[],$credit);

check(
    $r['credit_net_cents'] === -100000,
    'Credit net amount'
);

check(
    $r['credit_vat_cents'] === -21000,
    'Credit VAT amount'
);

check(
    $r['credit_gross_cents'] === -121000,
    'Credit gross amount'
);

check(
    $r['remaining']['net_cents'] === 300000,
    'Partial credit remaining invoice'
);

$previous = [
    ['id'=>1]+$credit,
];

$r = Credit::calculate(
    $original,$previous,$credit
);

check(
    $r['remaining']['net_cents'] === 200000,
    'Multiple partial credits'
);

$r = Credit::calculate(
    $original,[],$original
);

check(
    $r['fully_credited'],
    'Full credit supported'
);

check(
    rejected(fn()=>Credit::calculate(
        $original,[],amounts(500000,105000)
    )),
    'Excessive credit rejected'
);

check(
    rejected(fn()=>Credit::calculate(
        $original,$previous,$original
    )),
    'Cumulative overcredit rejected'
);

check(
    rejected(fn()=>Credit::calculate(
        $original,[$previous[0],$previous[0]],$credit
    )),
    'Duplicate previous credit rejected'
);

check(
    rejected(fn()=>Credit::calculate(
        $original,[],amounts(0,0)
    )),
    'Zero credit rejected'
);

check(
    rejected(fn()=>Credit::calculate(
        $original,[],amounts(-100,0)
    )),
    'Negative input rejected'
);

$invalid = $credit;
$invalid['gross_cents']++;

check(
    rejected(fn()=>Credit::calculate(
        $original,[],$invalid
    )),
    'Inconsistent VAT totals rejected'
);

check(
    $r['booking_authorized'] === false,
    'Calculation cannot authorize booking'
);

echo "PURCHASE_CREDIT_AMOUNTS_TEST=PASS\n";
