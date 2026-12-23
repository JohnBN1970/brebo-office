<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceReviewRuntime.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceReviewRuntime;

function reviewRuntimeCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function reviewRuntimeReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException $error) {
        echo "PASS: $name\n";
        return;
    }

    throw new RuntimeException($name);
}

$finance = [
    'project_id' => 4,
    'postings' => [
        ['id'=>701],
        ['id'=>702],
    ],
];

$procurement = [
    'project_id' => 4,
    'rows' => [
        ['order_id'=>301],
    ],
];

$result = PurchaseInvoiceReviewRuntime::assemble(
    4,
    $finance,
    $procurement,
    [101=>201]
);

reviewRuntimeCheck(
    $result['project_id'] === 4,
    'Project identity retained'
);

reviewRuntimeCheck(
    count($result['postings']) === 2,
    'Canonical financial postings retained'
);

reviewRuntimeCheck(
    count($result['procurement_rows']) === 1,
    'Canonical procurement rows retained'
);

reviewRuntimeCheck(
    $result['supplier_map'] === [101=>201],
    'Verified supplier identity retained'
);

reviewRuntimeCheck(
    $result['finance_complete'] === false,
    'Finance completeness not assumed'
);

reviewRuntimeCheck(
    $result['procurement_complete'] === false,
    'Procurement completeness not assumed'
);

reviewRuntimeReject(
    fn() => PurchaseInvoiceReviewRuntime::assemble(
        5,$finance,$procurement,[101=>201]
    ),
    'Cross-project source rejected'
);

reviewRuntimeReject(
    fn() => PurchaseInvoiceReviewRuntime::assemble(
        4,$finance,$procurement,[101=>0]
    ),
    'Invalid supplier identity rejected'
);

reviewRuntimeReject(
    fn() => PurchaseInvoiceReviewRuntime::assemble(
        4,$finance,$procurement,[101=>201,102=>201]
    ),
    'Ambiguous supplier identity rejected'
);

$result = PurchaseInvoiceReviewRuntime::assemble(
    4,$finance,$procurement,[]
);

reviewRuntimeCheck(
    $result['supplier_map'] === [],
    'Missing mapping never invented'
);

echo "PURCHASE_INVOICE_REVIEW_RUNTIME_TEST=PASS\n";
