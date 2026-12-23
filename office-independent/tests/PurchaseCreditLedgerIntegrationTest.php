<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/Ledger.php';

use Brebo\Office\Finance\Center\Ledger;
use Brebo\Office\Finance\Center\LedgerPostingAmounts;

function integrationCheck(
    bool $ok,
    string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$source = file_get_contents(
    __DIR__.'/../src/Finance/Center/Ledger.php'
);

integrationCheck(
    str_contains(
        $source,
        'LedgerPostingAmounts::calculate('
    ),
    'Ledger uses shared amount validator'
);

integrationCheck(
    str_contains(
        $source,
        'Creditboekingsketen nog niet vrijgegeven.'
    ),
    'Incomplete credit workflow remains blocked'
);

$db = new PDO('sqlite::memory:');

$ledger = new Ledger($db,'test-operator');

$insert = new ReflectionMethod(
    Ledger::class,'insert'
);

$insert->setAccessible(true);

$blocked = false;

try {
    $insert->invoke(
        $ledger,
        ['kind'=>'purchase_credit'],
        [
            [
                'net_cents'=>-10000,
                'vat_cents'=>-2100,
            ],
        ]
    );
} catch (DomainException $error) {
    $blocked = str_contains(
        $error->getMessage(),
        'nog niet vrijgegeven'
    );
}

integrationCheck(
    $blocked,
    'Credit rejected before database write'
);

$blocked = false;

try {
    $insert->invoke(
        $ledger,
        ['kind'=>'purchase'],
        [
            [
                'net_cents'=>-10000,
                'vat_cents'=>-2100,
            ],
        ]
    );
} catch (DomainException $error) {
    $blocked = true;
}

integrationCheck(
    $blocked,
    'Negative ordinary purchase rejected'
);

$blocked = false;

try {
    $insert->invoke(
        $ledger,
        ['kind'=>'manual'],
        [
            [
                'net_cents'=>0,
                'vat_cents'=>0,
            ],
        ]
    );
} catch (DomainException $error) {
    $blocked = true;
}

integrationCheck(
    $blocked,
    'Zero ordinary posting rejected'
);

$tables = $db->query(
    "SELECT COUNT(*) FROM sqlite_master
     WHERE type='table'"
)->fetchColumn();

integrationCheck(
    (int)$tables === 0,
    'No database tables or postings created'
);

echo "PURCHASE_CREDIT_LEDGER_INTEGRATION_TEST=PASS\n";
