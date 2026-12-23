<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReconciliation.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReconciliation;

function checkValue($expected, $actual, string $name): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            $name.' expected '.var_export($expected, true).
            ' got '.var_export($actual, true)
        );
    }

    echo "PASS: $name\n";
}

$order = [
    'order_id' => 10,
    'project_id' => 4,
    'supplier_id' => 7,
    'awarded_cents' => 1000000,
    'closed' => false,
];

function invoiceLine(int $id, int $amount): array
{
    return [
        'invoice_line_id' => $id,
        'project_id' => 4,
        'supplier_id' => 7,
        'status' => 'posted',
        'source' => 'office_financecenter',
        'currency' => 'EUR',
        'vat_basis' => 'excluding',
        'amount_cents' => $amount,
        'cost_type' => 'material',
    ];
}

function orderLink(int $id, int $amount): array
{
    return [
        'invoice_line_id' => $id,
        'order_id' => 10,
        'project_id' => 4,
        'supplier_id' => 7,
        'amount_cents' => $amount,
        'verified' => true,
        'evidence_ref' => 'fixture-'.$id,
    ];
}

$lines = [
    invoiceLine(101, 400000),
    invoiceLine(102, 300000),
];

$links = [
    orderLink(101, 400000),
    orderLink(102, 300000),
];

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], [], [], [], true
);

checkValue(
    1000000,
    $r['open_commitment_cents'],
    'No invoices'
);

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], [$lines[0]], [$links[0]], [], true
);

checkValue(
    600000,
    $r['open_commitment_cents'],
    'Partial invoice'
);

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], $lines, $links, [], true
);

checkValue(
    300000,
    $r['open_commitment_cents'],
    'Two partial invoices'
);

$credit = [
    'id' => 201,
    'original_id' => 101,
    'project_id' => 4,
    'order_id' => 10,
    'amount_cents' => 100000,
    'verified' => true,
];

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], $lines, $links, [$credit], true
);

checkValue(
    400000,
    $r['open_commitment_cents'],
    'Credit reopens active order'
);

checkValue(
    600000,
    $r['matched_net_cents'],
    'Net matched costs'
);

$closed = $order;
$closed['closed'] = true;

$r = PurchaseInvoiceReconciliation::project(
    4, [$closed], $lines, $links, [$credit], true
);

checkValue(
    0,
    $r['open_commitment_cents'],
    'Closed order stays closed'
);

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], $lines, [$links[0]], [], true
);

checkValue(
    false,
    $r['forecast_ready'],
    'Unmatched invoice blocks definitive forecast'
);

checkValue(
    null,
    $r['open_commitment_cents'],
    'No definitive amount with uncertain matches'
);

checkValue(
    700000,
    $r['finance_allocation']['posted_actual_cents'],
    'Unmatched posted costs retained'
);

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], $lines, $links, [], false
);

checkValue(
    false,
    $r['forecast_ready'],
    'Incomplete finance source'
);

$invalidCredit = $credit;
$invalidCredit['amount_cents'] = 500000;

$r = PurchaseInvoiceReconciliation::project(
    4, [$order], $lines, $links, [$invalidCredit], true
);

checkValue(
    false,
    $r['forecast_ready'],
    'Excessive credit requires review'
);

checkValue(
    700000,
    $r['matched_net_cents'],
    'Excessive credit not deducted'
);

echo "RECONCILIATION_TESTS=PASS\n";
