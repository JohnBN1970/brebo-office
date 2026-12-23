<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSchemaVerifier.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceSchemaVerifier as Verify;
use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema as Schema;

function schemaCheck(
    bool $condition,
    string $name
): void {
    if (!$condition) {
        throw new RuntimeException($name);
    }

    echo "PASS: $name\n";
}

$catalog = [];

foreach (Verify::expected() as $table=>$spec) {
    $catalog[$table] = [
        'engine'=>'InnoDB',
        'columns'=>[],
        'keys'=>[
            'PRIMARY'=>$spec['primary'],
        ],
    ];

    foreach ($spec['columns'] as $column=>$type) {
        $catalog[$table]['columns'][$column] = [
            'type'=>$type,
            'nullable'=>in_array(
                $column,$spec['nullable'],true
            ),
            'extra'=>'',
        ];
    }

    foreach ($spec['unique'] as $i=>$key) {
        $catalog[$table]['keys']['unique_'.$i]=$key;
    }
}

$catalog[Schema::AUDIT]['columns']['id']['extra'] =
    'auto_increment';

schemaCheck(
    Verify::evaluate($catalog)['structure_verified'],
    'Complete schema verified'
);

$changed=$catalog;
unset($changed[Schema::SUPPLIERS]);

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Missing table rejected'
);

$changed=$catalog;
$changed[Schema::AUDIT]['engine']='MyISAM';

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Nontransactional audit rejected'
);

$changed=$catalog;
unset(
    $changed[Schema::ALLOCATIONS]['columns']
        ['posting_source_hash']
);

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Missing posting hash rejected'
);

$changed=$catalog;
$changed[Schema::ALLOCATIONS]['columns']
    ['amount_cents']['type']='varchar(255)';

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Incorrect monetary type rejected'
);

$changed=$catalog;
$changed[Schema::ALLOCATIONS]['columns']
    ['amount_cents']['nullable']=true;

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Nullable monetary value rejected'
);

$changed=$catalog;
$changed[Schema::ALLOCATIONS]['keys']['PRIMARY']=
    ['posting_id'];

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Incorrect allocation primary key rejected'
);

$changed=$catalog;
unset($changed[Schema::SUPPLIERS]['keys']['unique_0']);

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Duplicate supplier protection required'
);

$changed=$catalog;
unset($changed[Schema::ALLOCATIONS]['keys']['unique_0']);

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Duplicate evidence protection required'
);

$changed=$catalog;
$changed[Schema::AUDIT]['columns']['id']['extra']='';

schemaCheck(
    !Verify::evaluate($changed)['structure_verified'],
    'Audit sequence required'
);

$changed=$catalog;
$changed[Schema::ALLOCATIONS]['columns']
    ['amount_cents']['type']='bigint(20)';

schemaCheck(
    Verify::evaluate($changed)['structure_verified'],
    'MariaDB integer display width supported'
);

schemaCheck(
    Verify::evaluate($catalog)['database_changed']
        === false,
    'Verification does not modify database'
);

echo "PURCHASE_INVOICE_SCHEMA_VERIFIER_TEST=PASS\n";
