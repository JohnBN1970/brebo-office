<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceMigration.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceMigration as Migration;

function migrationIntegrationCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$plan = [
    'state'=>'create_candidate',
    'blockers'=>[],
];

$r = Migration::combine($plan,null);

migrationIntegrationCheck(
    $r['state'] === 'ready_for_review',
    'Clean schema produces migration proposal'
);

migrationIntegrationCheck(
    count($r['proposed_statements']) === 3,
    'Only three additive evidence tables proposed'
);

migrationIntegrationCheck(
    $r['execution_authorized'] === false,
    'Proposal never authorizes execution'
);

migrationIntegrationCheck(
    $r['database_changed'] === false,
    'Proposal does not change database'
);

migrationIntegrationCheck(
    $r['migration_registered'] === false,
    'Proposed migration not reported as installed'
);

$plan = [
    'state'=>'registered_requires_structure_check',
    'blockers'=>[],
];

$r = Migration::combine($plan,null);

migrationIntegrationCheck(
    $r['state'] === 'blocked',
    'Missing structure verification blocks migration'
);

$r = Migration::combine($plan,[
    'structure_verified'=>false,
    'blockers'=>['missing_unique'],
]);

migrationIntegrationCheck(
    $r['state'] === 'blocked',
    'Invalid registered schema rejected'
);

migrationIntegrationCheck(
    in_array('missing_unique',$r['blockers'],true),
    'Structural blocker retained'
);

$r = Migration::combine($plan,[
    'structure_verified'=>true,
    'blockers'=>[],
]);

migrationIntegrationCheck(
    $r['state'] === 'verified',
    'Registered and structurally valid schema accepted'
);

migrationIntegrationCheck(
    $r['migration_registered'] === true,
    'Registration status retained'
);

migrationIntegrationCheck(
    $r['execution_authorized'] === false,
    'Verified schema does not authorize changes'
);

$r = Migration::combine([
    'state'=>'create_candidate',
    'blockers'=>['missing_source_table'],
],null);

migrationIntegrationCheck(
    $r['state'] === 'blocked',
    'Missing prerequisite blocks proposal'
);

$r = Migration::combine([
    'state'=>'unexpected',
    'blockers'=>[],
],null);

migrationIntegrationCheck(
    $r['state'] === 'blocked',
    'Unknown state fails closed'
);

echo "PURCHASE_INVOICE_MIGRATION_TEST=PASS\n";
