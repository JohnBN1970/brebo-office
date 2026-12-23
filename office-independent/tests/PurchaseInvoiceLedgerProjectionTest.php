<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceLedgerProjection.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceLedgerProjection as P;

function check(bool $ok,string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

function posting(
    int $id,
    string $kind,
    int $amount,
    string $status = 'booked',
    int $project = 4
): array {
    return [
        'id' => $id,
        'source_kind' => $kind,
        'status' => $status,
        'lines' => [[
            'id' => (string)($id + 100),
            'office_project_id' => (string)$project,
            'net_cents' => (string)$amount,
        ]],
    ];
}

$invoice = posting(1,'purchase',400000);
$partial = posting(2,'purchase',300000);
$credit = posting(3,'purchase_credit',-100000);

$all = [
    $invoice,
    $partial,
    $credit,
    posting(4,'purchase',900000,'reversed'),
    posting(5,'purchase',700000,'booked',99),
    posting(6,'sales',800000),
];

$rows = P::project(4,$all);

check(count($rows) === 3,'Only booked project purchases');

check(
    array_sum(array_column($rows,'net_cents')) === 600000,
    'Net invoice balance including credit'
);

check(
    P::verify(4,$all,$all,true,true)['finance_complete'],
    'Complete projection accepted'
);

check(
    !P::verify(
        4,$all,[$invoice,$partial],true,true
    )['finance_complete'],
    'Missing credit rejected'
);

check(
    !P::verify(
        4,$all,$all,false,true
    )['finance_complete'],
    'Unverified scope rejected'
);

check(
    !P::verify(
        4,$all,$all,true,false
    )['finance_complete'],
    'Inconsistent snapshot rejected'
);

check(
    P::project(999,$all) === [],
    'Other projects excluded'
);

echo "LEDGER_PROJECTION_TEST=PASS".PHP_EOL;
