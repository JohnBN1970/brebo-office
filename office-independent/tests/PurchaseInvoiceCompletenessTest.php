<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceCompleteness.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceCompleteness;

function checkComplete(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }

    echo "PASS: ".$message.PHP_EOL;
}

$valid = array_fill_keys([
    'ledger_scope_complete',
    'ledger_totals_verified',
    'procurement_scope_complete',
    'procurement_totals_verified',
    'supplier_mapping_complete',
    'document_verification_complete',
    'allocation_audit_complete',
    'credit_history_complete',
    'consistent_snapshot',
], true);

$valid['review_count'] = 0;
$valid['unmatched_cents'] = 0;

checkComplete(
    PurchaseInvoiceCompleteness::evaluate($valid)['forecast_ready'],
    'Complete evidence accepted'
);

foreach ($valid as $key => $value) {
    $invalid = $valid;
    unset($invalid[$key]);

    checkComplete(
        !PurchaseInvoiceCompleteness::evaluate($invalid)['forecast_ready'],
        'Missing evidence blocked: '.$key
    );
}

foreach (['review_count','unmatched_cents'] as $key) {
    foreach ([-1,1,'0',null] as $value) {
        $invalid = $valid;
        $invalid[$key] = $value;

        checkComplete(
            !PurchaseInvoiceCompleteness::evaluate($invalid)['forecast_ready'],
            'Invalid balance blocked: '.$key
        );
    }
}

$invalid = $valid;
$invalid['ledger_scope_complete'] = false;

$result = PurchaseInvoiceCompleteness::evaluate($invalid);

checkComplete(
    !$result['finance_complete'],
    'Incomplete ledger scope blocked'
);

checkComplete(
    !$result['forecast_ready'],
    'Incomplete ledger cannot release forecast'
);


$withoutBooking = $valid;
$withoutBooking['credit_booking_supported'] = false;

if (\Brebo\Office\WorkingBudget\PurchaseInvoiceCompleteness::evaluate(
    $withoutBooking
)['forecast_ready'] !== true) {
    throw new RuntimeException(
        'Read-only reconciliation must not require credit booking.'
    );
}

$withoutBooking['credit_history_complete'] = false;

if (\Brebo\Office\WorkingBudget\PurchaseInvoiceCompleteness::evaluate(
    $withoutBooking
)['forecast_ready'] !== false) {
    throw new RuntimeException(
        'Incomplete credit history must block forecast.'
    );
}

echo "PASS: Credit booking independent of verified history".PHP_EOL;

echo "COMPLETENESS_TEST=PASS".PHP_EOL;
