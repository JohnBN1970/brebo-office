<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSupplierSource.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceSupplierSource;

function supplierSourceCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

function supplierPosting(
    int $id,
    int $supplier,
    string $name,
    int $project=4,
    string $status='booked'
): array {
    return [
        'id' => $id,
        'source_kind' => 'purchase',
        'status' => $status,
        'snapshot_json' => json_encode([
            'supplier_id' => $supplier,
            'supplier_name' => $name,
            'currency' => 'EUR',
        ]),
        'lines' => [[
            'office_project_id' => $project,
        ]],
    ];
}

$relations = [
    ['id'=>'101'],
    ['id'=>'102'],
];

$orders = [
    [
        'order_id'=>301,
        'project_id'=>4,
        'supplier_relation_id'=>101,
        'status'=>'issued',
    ],
    [
        'order_id'=>302,
        'project_id'=>4,
        'supplier_relation_id'=>102,
        'status'=>'issued',
    ],
];

$postings = [
    supplierPosting(701,201,'Testleverancier A'),
    supplierPosting(702,201,'Testleverancier A'),
    supplierPosting(703,202,'Testleverancier B'),
    supplierPosting(704,203,'Ander project',5),
    supplierPosting(705,204,'Concept',4,'draft'),
];

$r = PurchaseInvoiceSupplierSource::project(
    4,$relations,$postings,$orders
);

supplierSourceCheck(
    count($r['relations']) === 2,
    'Existing CRM supplier identities retained'
);

supplierSourceCheck(
    count($r['suppliers']) === 2,
    'Booked project suppliers retained'
);

supplierSourceCheck(
    $r['suppliers'][0]['posting_ids'] === [701,702],
    'Multiple invoices share supplier identity'
);

supplierSourceCheck(
    $r['suppliers'][0]['names']
        === ['Testleverancier A'],
    'Test supplier supported without fixed ID'
);

supplierSourceCheck(
    $r['review_lines'] === [],
    'Consistent supplier candidates'
);

supplierSourceCheck(
    $r['supplier_map'] === [],
    'No automatic identity assumption'
);

supplierSourceCheck(
    $r['mapping_complete'] === false,
    'Explicit supplier verification required'
);

$changed = $postings;

$changed[] = supplierPosting(
    706,201,'Afwijkende leveranciersnaam'
);

$r = PurchaseInvoiceSupplierSource::project(
    4,$relations,$changed,$orders
);

supplierSourceCheck(
    count($r['suppliers']) === 1,
    'Conflicting supplier excluded'
);

supplierSourceCheck(
    $r['review_lines'][0]['reason']
        === 'finance_supplier_name_conflict',
    'Conflicting supplier requires review'
);

$changed = $postings;

$changed[] = supplierPosting(
    707,0,'Onbekende leverancier'
);

$r = PurchaseInvoiceSupplierSource::project(
    4,$relations,$changed,$orders
);

supplierSourceCheck(
    $r['review_lines'][0]['reason']
        === 'finance_supplier_identity_missing',
    'Unknown supplier requires review'
);

$r = PurchaseInvoiceSupplierSource::project(
    4,[['id'=>101]],$postings,$orders
);

supplierSourceCheck(
    $r['review_lines'][0]['reason']
        === 'crm_supplier_role_missing',
    'Missing CRM supplier role requires review'
);

$r = PurchaseInvoiceSupplierSource::project(
    4,[],[],[]
);

supplierSourceCheck(
    $r['suppliers'] === [] &&
    $r['relations'] === [],
    'Empty project supported'
);

echo "PURCHASE_INVOICE_SUPPLIER_SOURCE_TEST=PASS\n";
