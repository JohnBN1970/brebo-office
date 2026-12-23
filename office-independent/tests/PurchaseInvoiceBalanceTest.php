<?php
declare(strict_types=1);

require_once __DIR__ .
    '/../src/WorkingBudget/PurchaseInvoiceBalance.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceBalance;

function check(bool $condition, string $name): void {
    if (!$condition) {
        throw new RuntimeException('FAIL: '.$name);
    }
    echo "PASS: $name\n";
}

function invoice(int $id, int $amount): array {
    return [
        'id'=>$id,
        'kind'=>'invoice',
        'amount_cents'=>$amount,
        'verified'=>true,
    ];
}

function credit(int $id, int $original, int $amount): array {
    return [
        'id'=>$id,
        'kind'=>'credit',
        'original_id'=>$original,
        'amount_cents'=>$amount,
        'verified'=>true,
    ];
}

$order = 1000000;

$r = PurchaseInvoiceBalance::calculate($order, []);
check($r['open_commitment_cents'] === 1000000, 'No invoice');

$r = PurchaseInvoiceBalance::calculate(
    $order, [invoice(1,400000)]
);
check($r['open_commitment_cents'] === 600000, 'Partial invoice');

$docs = [invoice(1,400000),invoice(2,300000)];

$r = PurchaseInvoiceBalance::calculate($order,$docs);
check($r['open_commitment_cents'] === 300000, 'Two partial invoices');

$docs[] = credit(3,1,100000);

$r = PurchaseInvoiceBalance::calculate($order,$docs);
check($r['open_commitment_cents'] === 400000, 'Credit reopens active order');

$r = PurchaseInvoiceBalance::calculate($order,$docs,true);
check($r['open_commitment_cents'] === 0, 'Closed order stays closed');

$r = PurchaseInvoiceBalance::calculate(
    $order,[invoice(1,1000000)]
);
check($r['open_commitment_cents'] === 0, 'Fully invoiced');

$r = PurchaseInvoiceBalance::calculate(
    $order,[invoice(1,1200000)]
);
check(
    $r['open_commitment_cents'] === 0 &&
    $r['overrun_cents'] === 200000,
    'Overrun'
);

$r = PurchaseInvoiceBalance::calculate(
    $order,[credit(3,99,100000)]
);
check(!$r['forecast_ready'], 'Unknown original invoice');

$r = PurchaseInvoiceBalance::calculate(
    $order,[invoice(1,100000),credit(2,1,200000)]
);
check(!$r['forecast_ready'], 'Excessive credit');

$uncertain = invoice(4,200000);
$uncertain['verified'] = false;

$r = PurchaseInvoiceBalance::calculate($order,[$uncertain]);
check(
    !$r['forecast_ready'] &&
    $r['open_commitment_cents'] === $order,
    'Uncertain match'
);

$rejected = false;
try {
    PurchaseInvoiceBalance::calculate(
        $order,[invoice(1,100000),invoice(1,100000)]
    );
} catch (InvalidArgumentException $e) {
    $rejected = true;
}
check($rejected, 'Duplicate document rejected');

echo "PURCHASE_INVOICE_BALANCE_TEST=PASS\n";
