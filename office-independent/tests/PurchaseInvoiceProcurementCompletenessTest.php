<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceProcurementCompleteness.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceProcurementCompleteness as C;

function check(bool $ok,string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$a = [
    'order_id'=>10,
    'awarded_cents'=>1000000,
    'order_line_ids'=>[101,102],
];

$b = [
    'order_id'=>20,
    'awarded_cents'=>500000,
    'order_line_ids'=>[201],
];

$orders = [$a,$b];

check(
    C::compare(
        $orders,$orders,true,true,true
    )['procurement_complete'],
    'Complete issued orders accepted'
);

check(
    !C::compare(
        $orders,[$a],true,true,true
    )['procurement_complete'],
    'Missing order blocked'
);

$changed = $orders;
$changed[0]['order_line_ids'] = [101];

check(
    !C::compare(
        $orders,$changed,true,true,true
    )['procurement_complete'],
    'Missing order line blocked'
);

$changed = $orders;
$changed[0]['awarded_cents'] += 100;
$changed[1]['awarded_cents'] -= 100;

check(
    !C::compare(
        $orders,$changed,true,true,true
    )['procurement_complete'],
    'Equal total with changed orders blocked'
);

foreach ([[false,true,true],
          [true,false,true],
          [true,true,false]] as $flags) {
    check(
        !C::compare(
            $orders,$orders,...$flags
        )['procurement_complete'],
        'Missing source evidence blocked'
    );
}

check(
    C::compare([],[],true,true,true)
        ['procurement_complete'],
    'Verified empty order administration accepted'
);

try {
    C::compare(
        [$a,$a],[$a],true,true,true
    );

    throw new RuntimeException(
        'Duplicate order accepted'
    );
} catch (DomainException $e) {
    echo "PASS: Duplicate order rejected".PHP_EOL;
}

echo "PROCUREMENT_COMPLETENESS_TEST=PASS".PHP_EOL;
