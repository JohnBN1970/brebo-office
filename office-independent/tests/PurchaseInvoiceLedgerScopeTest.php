<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceLedgerScope.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceLedgerScope as S;

function scopeCheck(
    bool $ok,string $label
): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: ".$label.PHP_EOL;
}

$lines = [
    ['id'=>101],
    ['id'=>102],
    ['id'=>103],
];

$r = S::evaluate(3,$lines);

scopeCheck(
    $r['ledger_line_count_matches'],
    'All ledger lines represented'
);

scopeCheck(
    !$r['finance_complete'],
    'Count alone cannot release forecast'
);

scopeCheck(
    !S::evaluate(4,$lines)
        ['ledger_line_count_matches'],
    'Missing ledger line detected'
);

scopeCheck(
    !S::evaluate(2,$lines)
        ['ledger_line_count_matches'],
    'Unexpected ledger line detected'
);

scopeCheck(
    S::evaluate(0,[])
        ['ledger_line_count_matches'],
    'Empty ledger count supported'
);

scopeCheck(
    !S::evaluate(0,[])['finance_complete'],
    'Empty ledger not automatically complete'
);

try {
    S::evaluate(2,[
        ['id'=>101],
        ['id'=>101],
    ]);

    throw new RuntimeException(
        'Duplicate accepted'
    );
} catch (DomainException $e) {
    echo "PASS: Duplicate rejected".PHP_EOL;
}

echo "LEDGER_SCOPE_TEST=PASS".PHP_EOL;
