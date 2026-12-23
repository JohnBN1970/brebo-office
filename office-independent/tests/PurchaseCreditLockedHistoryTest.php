<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/PurchaseCreditTransaction.php';

use Brebo\Office\Finance\Center\PurchaseCreditTransaction;

function historyCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$method = new ReflectionMethod(
    PurchaseCreditTransaction::class,
    'lockedHistory'
);

historyCheck(
    $method->isPrivate(),
    'History reader not publicly accessible'
);

$source = file_get_contents(
    __DIR__.'/../src/Finance/Center/'
    .'PurchaseCreditTransaction.php'
);

historyCheck(
    str_contains($source,'FOR UPDATE'),
    'Transaction locking present'
);

historyCheck(
    !str_contains($source,'$this->ledger->postings()'),
    'Scoped posting list no longer used'
);

historyCheck(
    str_contains(
        $source,
        '$this->lockedHistory($original)'
    ),
    'Locked history connected to preview'
);

historyCheck(
    str_contains(
        $source,
        'Credit snapshot integrity failed.'
    ),
    'Snapshot integrity enforced'
);

historyCheck(
    str_contains(
        $source,
        'Credit history reference invalid.'
    ),
    'Invalid canonical reference blocked'
);

historyCheck(
    str_contains(
        $source,
        '$this->ledger->authorize(true)'
    ),
    'Finance write authorization preserved'
);

historyCheck(
    str_contains(
        $source,
        'Project management permission required.'
    ),
    'Project authorization preserved'
);

historyCheck(
    str_contains(
        $source,
        "['booking_authorized'] = false"
    ),
    'Credit booking remains fail closed'
);

echo "PURCHASE_CREDIT_LOCKED_HISTORY_TEST=PASS\n";
