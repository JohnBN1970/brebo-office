<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceDocumentIntegrity.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceDocumentIntegrity;

function docCheck(
    $expected,
    $actual,
    string $name
): void {
    if ($expected !== $actual) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function docReject(
    callable $action,
    string $name
): void {
    try {
        $action();
    } catch (DomainException $e) {
        echo "PASS: $name\n";
        return;
    }

    throw new RuntimeException($name);
}

$content = 'Fictieve leveranciersfactuur';
$hash = hash('sha256', $content);
$size = strlen($content);

$document = [
    'id' => 501,
    'lifecycle_status' => 'active',
    'storage_provider' => 'office_private',
    'sha256' => $hash,
    'byte_size' => $size,
];

$contexts = [
    [
        'context_type' => 'project',
        'context_id' => '4',
    ],
];

$r = PurchaseInvoiceDocumentIntegrity::verify(
    4, $document, $contexts, $hash, $size
);

docCheck(
    true,
    $r['integrity_verified'],
    'Original document integrity verified'
);

docCheck(
    false,
    $r['invoice_match_verified'],
    'Document integrity alone cannot verify invoice match'
);

docCheck(
    501,
    $r['document_id'],
    'Existing central document ID retained'
);

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        8, $document, $contexts, $hash, $size
    ),
    'Cross-project document rejected'
);

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4, $document, [], $hash, $size
    ),
    'Missing document context rejected'
);

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4,
        $document,
        [
            ...$contexts,
            [
                'context_type' => 'project',
                'context_id' => '8',
            ],
        ],
        $hash,
        $size
    ),
    'Mixed project contexts rejected'
);

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4,
        $document,
        $contexts,
        hash('sha256', 'Modified document'),
        $size
    ),
    'Changed document hash rejected'
);

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4, $document, $contexts, $hash, $size + 1
    ),
    'Changed document size rejected'
);

$archived = $document;
$archived['lifecycle_status'] = 'archived';

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4, $archived, $contexts, $hash, $size
    ),
    'Inactive document rejected'
);

$external = $document;
$external['storage_provider'] = 'external';

docReject(
    fn() => PurchaseInvoiceDocumentIntegrity::verify(
        4, $external, $contexts, $hash, $size
    ),
    'Unsupported storage provider rejected'
);

echo "DOCUMENT_INTEGRITY_TEST=PASS\n";
