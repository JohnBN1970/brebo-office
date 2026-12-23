<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSupplierMapping.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceSupplierMapping;

function supplierCheck(
    $expected,
    $actual,
    string $name
): void {
    if ($expected !== $actual) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$relations = [
    ['id' => 101],
    ['id' => 102],
];

$suppliers = [
    ['id' => 201],
    ['id' => 202],
];

$link = [
    'relation_id' => 101,
    'supplier_id' => 201,
    'verified' => true,
    'evidence_ref' => 'TEST-FIXTURE-001',
];

$link2 = [
    'relation_id' => 102,
    'supplier_id' => 202,
    'verified' => true,
    'evidence_ref' => 'TEST-FIXTURE-002',
];

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$link, $link2]
);

supplierCheck(
    [101 => 201, 102 => 202],
    $r['supplier_map'],
    'Verified supplier identities mapped'
);

supplierCheck(
    true,
    $r['mapping_complete'],
    'Complete supplier mapping'
);

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$link]
);

supplierCheck(
    false,
    $r['mapping_complete'],
    'Missing mapping blocks completeness'
);

$unverified = $link;
$unverified['verified'] = false;

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$unverified]
);

supplierCheck(
    [],
    $r['supplier_map'],
    'Unverified supplier rejected'
);

$missingEvidence = $link;
$missingEvidence['evidence_ref'] = '';

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$missingEvidence]
);

supplierCheck(
    [],
    $r['supplier_map'],
    'Missing evidence rejected'
);

$conflict = $link;
$conflict['supplier_id'] = 202;

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$link, $conflict]
);

supplierCheck(
    [],
    $r['supplier_map'],
    'Ambiguous supplier mapping rejected'
);

$conflict = $link2;
$conflict['supplier_id'] = 201;

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$link, $conflict]
);

supplierCheck(
    [],
    $r['supplier_map'],
    'Conflicting relation identities rejected'
);

$unknown = $link;
$unknown['supplier_id'] = 999;

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$unknown]
);

supplierCheck(
    [],
    $r['supplier_map'],
    'Unknown supplier rejected'
);

$r = PurchaseInvoiceSupplierMapping::project(
    $relations,
    $suppliers,
    [$link, $link, $link2]
);

supplierCheck(
    [101 => 201, 102 => 202],
    $r['supplier_map'],
    'Repeated identical mapping is idempotent'
);

echo "SUPPLIER_MAPPING_TEST=PASS\n";
