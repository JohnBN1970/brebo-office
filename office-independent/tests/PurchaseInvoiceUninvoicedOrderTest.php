<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceEvidenceMatcher.php';
require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceBalance.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceMatcher;
use Brebo\Office\WorkingBudget\PurchaseInvoiceBalance;

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: $label\n";
}

$order = [
    'order_id'=>101,
    'project_id'=>4,
    'supplier_relation_id'=>20,
    'order_ref'=>'TEST-101',
    'awarded_cents'=>1000000,
    'closed'=>false,
];

$result = PurchaseInvoiceEvidenceMatcher::match(
    4,[$order],[],[],[]
);

check(
    $result['review_lines'] === [],
    'No supplier review for uninvoiced order'
);

check(
    $result['verified_links'] === [],
    'No invented invoice allocation'
);

check(
    $result['matching_complete'] === true,
    'No outstanding invoice matching'
);

$balance = PurchaseInvoiceBalance::calculate(
    1000000,[],false
);

check(
    $balance['open_commitment_cents'] === 1000000,
    'Uninvoiced order remains EUR 10000'
);

check(
    $balance['matched_net_cents'] === 0,
    'No fictitious posted costs'
);

$result = PurchaseInvoiceEvidenceMatcher::match(
    4,
    [$order],
    [[
        'invoice_line_id'=>501,
        'project_id'=>4,
        'supplier_id'=>30,
        'amount_cents'=>400000,
    ]],
    [],
    []
);

check(
    $result['matching_complete'] === false,
    'Invoice without evidence remains blocked'
);

check(
    $result['verified_links'] === [],
    'Unverified invoice cannot reduce commitment'
);

echo "PURCHASE_INVOICE_UNINVOICED_ORDER=PASS\n";
