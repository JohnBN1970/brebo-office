<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceAuditVerifier.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceAuditVerifier;

function auditCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$row = [
    'invoice_line_id' => 801,
    'posting_id' => 701,
    'project_id' => 4,
    'order_id' => 301,
    'order_ref' => 'TEST-ORDER-001',
    'supplier_id' => 201,
    'amount_cents' => 400000,
    'source_document_id' => 501,
    'source_sha256' => hash('sha256','invoice'),
    'source_reference' => 'invoice-line-1',
    'posting_source_hash' => hash('sha256','posting'),
    'verified_by' => 'reviewer',
    'verified_at' => '2026-12-23T09:00:00Z',
    'revision' => 1,
];

$event = [
    'entity_type' => 'invoice_allocation',
    'entity_id' => 801,
    'project_id' => 4,
    'event_type' => 'verified',
    'operator_id' => 'reviewer',
    'reason' => 'Factuur gecontroleerd',
    'previous_json' => null,
    'snapshot_json' => json_encode(
        $row,JSON_THROW_ON_ERROR
    ),
    'created_at' => $row['verified_at'],
];

auditCheck(
    PurchaseInvoiceAuditVerifier::matches(
        $row,[$event]
    ),
    'Original audit snapshot matches allocation'
);

auditCheck(
    !PurchaseInvoiceAuditVerifier::matches(
        $row,[]
    ),
    'Missing audit event rejected'
);

auditCheck(
    !PurchaseInvoiceAuditVerifier::matches(
        $row,[$event,$event]
    ),
    'Ambiguous audit history rejected'
);

foreach ([
    'invoice_line_id' => 999,
    'posting_id' => 999,
    'project_id' => 5,
    'order_id' => 999,
    'supplier_id' => 999,
    'amount_cents' => 300000,
    'source_document_id' => 999,
    'source_sha256' => str_repeat('a',64),
    'posting_source_hash' => str_repeat('b',64),
    'source_reference' => 'changed',
    'order_ref' => 'OTHER-ORDER',
    'verified_by' => 'other-user',
    'verified_at' => '2026-12-23T10:00:00Z',
    'revision' => 2,
] as $field => $value) {
    $changed = $row;
    $changed[$field] = $value;

    auditCheck(
        !PurchaseInvoiceAuditVerifier::matches(
            $changed,[$event]
        ),
        'Changed '.$field.' rejected'
    );
}

foreach ([
    'operator_id' => 'other-user',
    'event_type' => 'revoked',
    'entity_type' => 'other',
    'reason' => '',
    'snapshot_json' => '{invalid',
    'previous_json' => '{}',
    'created_at' => '2026-12-23T10:00:00Z',
] as $field => $value) {
    $changed = $event;
    $changed[$field] = $value;

    auditCheck(
        !PurchaseInvoiceAuditVerifier::matches(
            $row,[$changed]
        ),
        'Invalid audit '.$field.' rejected'
    );
}

echo "PURCHASE_INVOICE_AUDIT_VERIFIER_TEST=PASS\n";
