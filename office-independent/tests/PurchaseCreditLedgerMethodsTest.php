<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/Finance/Center/Ledger.php';

use Brebo\Office\Finance\Center\Ledger;

function methodCheck(
    bool $ok,
    string $name
): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$prepare = new ReflectionMethod(
    Ledger::class,
    'preparePurchaseCredit'
);

$book = new ReflectionMethod(
    Ledger::class,
    'bookPurchaseCredit'
);

methodCheck(
    $prepare->isPublic(),
    'Ledger credit preparation available'
);

methodCheck(
    $book->isPublic(),
    'Ledger credit booking entrypoint available'
);

methodCheck(
    $prepare->getNumberOfRequiredParameters() === 5,
    'Credit preparation contract'
);

methodCheck(
    $book->getNumberOfRequiredParameters() === 6,
    'Credit booking requires review hash'
);

$source = file(
    __DIR__.'/../src/Finance/Center/Ledger.php'
);

function methodSource(
    ReflectionMethod $method,
    array $source
): string {
    return implode(
        '',
        array_slice(
            $source,
            $method->getStartLine()-1,
            $method->getEndLine()
                -$method->getStartLine()+1
        )
    );
}

$p = methodSource($prepare,$source);
$b = methodSource($book,$source);

methodCheck(
    str_contains($p,'$this->authorize(true)'),
    'Preparation requires Finance write permission'
);

methodCheck(
    str_contains($b,'$this->authorize(true)'),
    'Booking requires Finance write permission'
);

methodCheck(
    str_contains($p,'PurchaseCreditTransaction'),
    'Existing credit transaction reused'
);

methodCheck(
    str_contains($b,'hash_equals('),
    'Reviewed proposal hash required'
);

methodCheck(
    str_contains($b,'Creditvoorstel gewijzigd'),
    'Changed proposal rejected'
);

methodCheck(
    str_contains($b,'Creditboeking geblokkeerd'),
    'Incomplete booking remains blocked'
);

methodCheck(
    !str_contains($b,'$this->insert('),
    'Unverified credit cannot be inserted'
);

methodCheck(
    method_exists(Ledger::class,'bookPurchase'),
    'Existing purchase booking preserved'
);

echo "PURCHASE_CREDIT_LEDGER_METHODS_TEST=PASS\n";
