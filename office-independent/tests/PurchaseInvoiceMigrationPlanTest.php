<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceMigrationPlan.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceMigrationPlan as Plan;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;

function migrationCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$catalog = [];

foreach (Plan::prerequisites() as $table=>$columns) {
    $catalog[$table] = [
        'engine'=>'InnoDB',
        'columns'=>$columns,
    ];
}

$r = Plan::evaluate(
    'brebo_office_test',$catalog,null
);

migrationCheck(
    $r['state'] === 'create_candidate',
    'Clean test schema recognized'
);

migrationCheck(
    $r['blockers'] === [],
    'Required source tables available'
);

migrationCheck(
    $r['execution_authorized'] === false,
    'Inspection never authorizes migration'
);

migrationCheck(
    $r['database_changed'] === false,
    'Inspection does not change database'
);

migrationCheck(
    !Plan::allowedDatabase('brebo_office'),
    'Production database excluded'
);

migrationCheck(
    !Plan::allowedDatabase('unknown_database'),
    'Unknown database excluded'
);

migrationCheck(
    Plan::allowedDatabase(
        'purchase_invoice_reconciliation_ci'
    ),
    'Dedicated CI database supported'
);

$changed = $catalog;

unset($changed['office_finance_postings']);

$r = Plan::evaluate(
    'brebo_office_test',$changed,null
);

migrationCheck(
    in_array(
        'missing_table:office_finance_postings',
        $r['blockers'],true
    ),
    'Missing finance table blocks migration'
);

$changed = $catalog;

$changed['office_finance_postings']['columns'] =
    ['id','status'];

$r = Plan::evaluate(
    'brebo_office_test',$changed,null
);

migrationCheck(
    in_array(
        'missing_column:office_finance_postings.source_hash',
        $r['blockers'],true
    ),
    'Missing posting hash blocks migration'
);

$changed = $catalog;

$changed['office_documents']['engine'] =
    'MyISAM';

$r = Plan::evaluate(
    'brebo_office_test',$changed,null
);

migrationCheck(
    in_array(
        'invalid_engine:office_documents',
        $r['blockers'],true
    ),
    'Unexpected table engine blocks migration'
);

$changed = $catalog;

$changed[Schema::SUPPLIERS] = [
    'engine'=>'InnoDB',
    'columns'=>[],
];

$r = Plan::evaluate(
    'brebo_office_test',$changed,null
);

migrationCheck(
    in_array(
        'partial_evidence_schema',
        $r['blockers'],true
    ),
    'Partial migration blocked'
);

migrationCheck(
    in_array(
        'unregistered_evidence_schema',
        $r['blockers'],true
    ),
    'Unregistered evidence tables blocked'
);

$r = Plan::evaluate(
    'brebo_office_test',
    $catalog,
    str_repeat('0',64)
);

migrationCheck(
    in_array(
        'checksum_mismatch',
        $r['blockers'],true
    ),
    'Wrong checksum blocked'
);

migrationCheck(
    in_array(
        'registered_tables_missing',
        $r['blockers'],true
    ),
    'Missing registered tables blocked'
);

$changed = $catalog;

foreach ([
    Schema::SUPPLIERS,
    Schema::ALLOCATIONS,
    Schema::AUDIT,
] as $table) {
    $changed[$table] = [
        'engine'=>'InnoDB',
        'columns'=>[],
    ];
}

$r = Plan::evaluate(
    'brebo_office_test',
    $changed,
    Schema::checksum()
);

migrationCheck(
    $r['state'] ===
        'registered_requires_structure_check',
    'Existing migration requires structural verification'
);

migrationCheck(
    $r['structure_verified'] === false,
    'Checksum alone cannot verify table structure'
);

echo "PURCHASE_INVOICE_MIGRATION_PLAN_TEST=PASS\n";
