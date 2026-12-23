<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceProcurementProof.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceProcurementProof as Proof;

function check(bool $ok,string $name): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    echo "PASS: $name\n";
}

$canonical = [
    [
        'order_id'=>10,
        'awarded_cents'=>1000000,
        'order_line_ids'=>[101,102],
        'line_count'=>2,
    ],
    [
        'order_id'=>11,
        'awarded_cents'=>250000,
        'order_line_ids'=>[103],
        'line_count'=>1,
    ],
];

$proof = Proof::compare($canonical,$canonical,true);
$result = Proof::release($proof,true);

check(
    $result['procurement_scope_complete'],
    'All issued orders verified'
);

check(
    $result['procurement_totals_verified'],
    'Canonical order totals verified'
);

$changed = $canonical;
$changed[0]['awarded_cents']--;

$result = Proof::release(
    Proof::compare($canonical,$changed,true),
    true
);

check(
    !$result['procurement_totals_verified'],
    'Changed order amount blocked'
);

$result = Proof::release(
    Proof::compare(
        $canonical,[$canonical[0]],true
    ),
    true
);

check(
    !$result['procurement_scope_complete'],
    'Missing order blocked'
);

$changed = $canonical;
$changed[0]['order_line_ids'] = [101,999];

$result = Proof::release(
    Proof::compare($canonical,$changed,true),
    true
);

check(
    !$result['procurement_scope_complete'],
    'Incorrect order line blocked'
);

check(
    !Proof::release($proof,false)
        ['procurement_totals_verified'],
    'Incomplete snapshot blocked'
);

check(
    !Proof::release([],true)
        ['procurement_scope_complete'],
    'Missing proof blocked'
);

check(
    Proof::release(
        Proof::compare([],[],true),true
    )['procurement_totals_verified'],
    'Verified empty order administration supported'
);

check(
    !Proof::release(
        Proof::compare([],[],false),true
    )['procurement_totals_verified'],
    'Unverified empty administration blocked'
);

$changed = $canonical;
$changed[1]['order_line_ids'] = [101];

$blocked = false;

try {
    Proof::compare($canonical,$changed,true);
} catch (DomainException $error) {
    $blocked = true;
}

check($blocked,'Duplicate order line blocked');

echo "PURCHASE_INVOICE_PROCUREMENT_PROOF=PASS\n";
