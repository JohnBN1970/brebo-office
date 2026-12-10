<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeDocumentRegistry;

require_once __DIR__.'/../src/Documents/OfficeDocumentRegistry.php';

function check(string $label,bool $ok):void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$dsn=getenv('OFFICE_DOCUMENT_TEST_DSN');
$user=getenv('OFFICE_DOCUMENT_TEST_USER');
$password=getenv('OFFICE_DOCUMENT_TEST_PASSWORD');

if (!is_string($dsn)
    || !str_starts_with($dsn,'mysql:')
    || !is_string($user)
    || !is_string($password)) {
    throw new RuntimeException('isolated_configuration_required');
}

$db=new PDO($dsn,$user,$password,[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES=>false
]);

$name=$db->query('SELECT DATABASE()')->fetchColumn();

check('ISOLATED_DATABASE',
    is_string($name)
    && str_starts_with($name,'office_documents_ci_')
);

foreach (OfficeDocumentRegistry::schema() as $sql) {
    $db->exec($sql);
}

$registry=new OfficeDocumentRegistry($db);

$tables=[
    'office_document_originals',
    'office_documents',
    'office_document_contexts',
    'office_document_sources'
];

$count=static function() use ($db,$tables):array {
    $result=[];
    foreach ($tables as $table) {
        $result[$table]=(int)$db->query(
            'SELECT COUNT(*) FROM '.$table
        )->fetchColumn();
    }
    return $result;
};

$before=$count();

$bytes='report-test-'.bin2hex(random_bytes(16));
$hash=hash('sha256',$bytes);

$stored=[
    'storage_provider'=>'office_private',
    'storage_key'=>'originals/'.substr($hash,0,2).'/'.$hash,
    'sha256'=>$hash,
    'size'=>strlen($bytes)
];

$db->beginTransaction();

try {
    $id=$registry->register(
        $stored,
        'Definitief rapport',
        'rapport.pdf',
        'application/pdf',
        'report_studio',
        'TEST-REPORT'
    );

    check('DOCUMENT_REGISTERED',$id>0);

    check('OUTER_TRANSACTION_PRESERVED',
        $db->inTransaction()
    );

    $registry->attachContext(
        $id,'project','TEST-PROJECT','origin'
    );

    $during=$count();

    foreach ($tables as $table) {
        check(
            strtoupper($table).'_INSERTED',
            $during[$table]===$before[$table]+1
        );
    }

    $db->rollBack();

    check('TRANSACTION_CLOSED',
        !$db->inTransaction()
    );

    check('COMPLETE_ROLLBACK',
        $count()===$before
    );

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

$db->beginTransaction();

try {
    $id=$registry->register(
        $stored,
        'Definitief rapport',
        'rapport.pdf',
        'application/pdf',
        'report_studio',
        'TEST-REPORT-2'
    );

    $registry->attachContext(
        $id,'project','TEST-PROJECT','origin'
    );

    $db->commit();

    $after=$count();

    foreach ($tables as $table) {
        check(
            strtoupper($table).'_COMMITTED',
            $after[$table]===$before[$table]+1
        );
    }

} finally {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
}

echo "DOCUMENT_REGISTRY_TRANSACTION=PASS\n";
