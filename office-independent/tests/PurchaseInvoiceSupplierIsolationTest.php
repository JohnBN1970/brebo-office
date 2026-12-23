<?php
declare(strict_types=1);

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceEvidenceSchema.php';

require_once __DIR__.
    '/../src/WorkingBudget/PurchaseInvoiceSupplierRegistry.php';

use Brebo\Office\WorkingBudget\PurchaseInvoiceEvidenceSchema;
use Brebo\Office\WorkingBudget\PurchaseInvoiceSupplierRegistry;

function isolationCheck(bool $ok,string $name): void
{
    if (!$ok) {
        throw new RuntimeException($name);
    }

    echo "PASS: ".$name.PHP_EOL;
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(
    PDO::ATTR_ERRMODE,
    PDO::ERRMODE_EXCEPTION
);

foreach (
    PurchaseInvoiceEvidenceSchema::statements(true)
    as $sql
) {
    $db->exec($sql);
}

$table = PurchaseInvoiceEvidenceSchema::SUPPLIERS;

$q = $db->prepare(
    "INSERT INTO $table (
        project_id,relation_id,supplier_id,
        source_document_id,source_sha256,
        source_reference,verified_by,
        verified_at,revision
    ) VALUES (?,?,?,?,?,?,?,?,?)"
);

$hash = str_repeat('a',64);
$date = '2026-12-23T12:00:00Z';

$q->execute([
    4,70,7,100,$hash,'fixture-4','1',$date,1
]);

$q->execute([
    5,70,7,200,$hash,'fixture-5','1',$date,1
]);

isolationCheck(
    (int)$db->query(
        "SELECT COUNT(*) FROM $table"
    )->fetchColumn() === 2,
    'Same supplier allowed in separate projects'
);

foreach ([
    [4,70,8,300],
    [4,71,7,301],
] as $duplicate) {
    $blocked = false;

    try {
        $q->execute(array_merge(
            $duplicate,
            [$hash,'duplicate','1',$date,1]
        ));
    } catch (PDOException $error) {
        $blocked = true;
    }

    isolationCheck(
        $blocked,
        'Conflicting mapping in same project blocked'
    );
}

$row = $db->query(
    "SELECT * FROM $table
     WHERE project_id=4 AND relation_id=70"
)->fetch(PDO::FETCH_ASSOC);

isolationCheck(
    (int)$row['source_document_id'] === 100,
    'Project-specific evidence retained'
);

$event = [
    'entity_type'=>'supplier_link',
    'entity_id'=>70,
    'project_id'=>4,
    'event_type'=>'verified',
    'operator_id'=>'1',
    'reason'=>'Fixture approval',
    'previous_json'=>null,
    'snapshot_json'=>json_encode(
        $row,JSON_THROW_ON_ERROR
    ),
    'created_at'=>$date,
];

isolationCheck(
    PurchaseInvoiceSupplierRegistry::auditMatches(
        $row,[$event]
    ),
    'Correct project audit accepted'
);

$event['project_id'] = 5;

isolationCheck(
    !PurchaseInvoiceSupplierRegistry::auditMatches(
        $row,[$event]
    ),
    'Foreign project audit rejected'
);

$event['project_id'] = 4;
$snapshot = $row;
$snapshot['project_id'] = 5;
$event['snapshot_json'] = json_encode(
    $snapshot,JSON_THROW_ON_ERROR
);

isolationCheck(
    !PurchaseInvoiceSupplierRegistry::auditMatches(
        $row,[$event]
    ),
    'Foreign project approval snapshot rejected'
);

echo "SUPPLIER_ISOLATION_TEST=PASS".PHP_EOL;
