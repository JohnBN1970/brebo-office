<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCombinedSnapshot.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCombinedSnapshot as S;

function check(bool $ok,string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$f = [
    'project_id'=>4,
    'postings'=>[['id'=>101]],
];

$p = [
    'project_id'=>4,
    'rows'=>[['order_id'=>10]],
];

$proof = [
    'ledger_line_count_matches'=>true,
];

$r = S::assemble(4,$f,$p,$proof);

check(
    $r['postings'] === $f['postings'],
    'Financial source retained'
);

check(
    $r['procurement_rows'] === $p['rows'],
    'Procurement source retained'
);

check(
    $r['ledger_proof'] === $proof,
    'Ledger evidence retained'
);

check(
    !$r['forecast_ready'],
    'Unverified forecast remains blocked'
);

foreach ([
    [5,$f,$p],
    [4,['project_id'=>4],$p],
    [4,$f,['project_id'=>99,'rows'=>[]]],
] as [$id,$finance,$procurement]) {
    try {
        S::assemble(
            $id,$finance,$procurement,$proof
        );

        throw new RuntimeException(
            'Invalid source accepted'
        );
    } catch (DomainException $e) {
        echo "PASS: Invalid source rejected".PHP_EOL;
    }
}

echo "COMBINED_SNAPSHOT_TEST=PASS".PHP_EOL;
