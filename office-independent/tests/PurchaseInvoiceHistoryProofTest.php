<?php
declare(strict_types=1);

require_once __DIR__.'/../src/WorkingBudget/PurchaseInvoiceCreditSource.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCreditSource as Source;

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException($label);
    }

    echo "PASS: $label\n";
}

$result = Source::validateHistory(4,[]);

check(
    $result['credit_history_projection_valid'],
    'Empty credit history structurally valid'
);

check(
    !$result['credit_history_complete'],
    'Empty history does not prove source completeness'
);

check(
    !$result['credit_booking_supported'],
    'Live credit booking remains blocked'
);

$result = Source::validateHistory(4,[
    [
        'id'=>10,
        'status'=>'booked',
        'source_kind'=>'purchase_credit',
        'source_id'=>9,
        'snapshot_json'=>'invalid',
        'source_hash'=>'invalid',
    ]
]);

check(
    !$result['credit_history_projection_valid'],
    'Invalid credit snapshot blocked'
);

check(
    count($result['review_lines']) === 1,
    'Invalid credit routed to review'
);

$result = Source::validateHistory(4,[
    [
        'id'=>10,
        'status'=>'reversed',
        'source_kind'=>'purchase_credit',
    ]
]);

check(
    $result['credit_posting_count'] === 0,
    'Reversed credit excluded'
);

echo "PURCHASE_INVOICE_HISTORY_PROOF=PASS\n";
