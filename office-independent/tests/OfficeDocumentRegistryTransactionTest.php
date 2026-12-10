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


// The existing isolated MariaDB registry fixture proves the actual dossier storage,
// category query, source/target isolation and protected download contract.
require_once __DIR__.'/../src/Project/OfficeProjectDossier.php';
use Brebo\Office\Project\OfficeProjectDossier;
use Brebo\Office\Documents\OfficePrivateFileStorage;
$db->exec('CREATE TABLE IF NOT EXISTS office_projects (id BIGINT PRIMARY KEY)');
$db->exec('CREATE TABLE IF NOT EXISTS office_operator_accounts (id BIGINT PRIMARY KEY,active TINYINT NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS office_project_memberships (project_id BIGINT,operator_id BIGINT,permission VARCHAR(20),PRIMARY KEY(project_id,operator_id))');
$db->exec("INSERT INTO office_projects VALUES(41001),(41002)");
$db->exec("INSERT INTO office_operator_accounts VALUES(41001,1),(41002,1),(41003,1)");
$db->exec("INSERT INTO office_project_memberships VALUES(41001,41001,'manage'),(41001,41002,'read'),(41002,41003,'manage')");
$root=sys_get_temp_dir().'/office-dossier-ci-'.bin2hex(random_bytes(8));
mkdir($root,0700);
try {
    $dossier=new OfficeProjectDossier($db,new OfficePrivateFileStorage($root));
    $docId=$dossier->note(41001,41001,'werkplan','Fictief werkplan','Kozijnen monteren.');
    $vgmId=$dossier->note(41001,41001,'toolbox','Fictieve toolbox','Veiligheidsinstructie.');
    $extraId=$dossier->note(41001,41001,'extra-werk','Fictief extra werk','Beoordeling vereist.');
    $otherId=$dossier->note(41003,41002,'werkplan','Ander project','Niet tonen.');
    $all=$dossier->list(41002,41001,'dossier');
    check('DOSSIER_THREE_RECORDS',count($all)===3);
    check('DOSSIER_VGM_FILTER',array_column($dossier->list(41002,41001,'vgm'),'id')===[(string)$vgmId] || array_map('intval',array_column($dossier->list(41002,41001,'vgm'),'id'))===[$vgmId]);
    check('DOSSIER_EXTRA_WORK_FILTER',array_map('intval',array_column($dossier->list(41001,41001,'extra-werk'),'id'))===[$extraId]);
    check('DOSSIER_TITLE_SEARCH',array_map('intval',array_column($dossier->list(41002,41001,'dossier','','werkplan'),'id'))===[$docId]);
    check('DOSSIER_DOWNLOAD',file_get_contents($dossier->download(41002,41001,$docId)['path'])==='Kozijnen monteren.');
    try { $dossier->note(41002,41001,'werkplan','Denied','Denied'); throw new LogicException('reader_wrote'); } catch (DomainException $expected) {}
    try { $dossier->list(41003,41001,'dossier'); throw new LogicException('cross_project_read'); } catch (DomainException $expected) {}
    try { $dossier->download(41002,41001,$otherId); throw new LogicException('cross_project_download'); } catch (RuntimeException $expected) {}
    $registry->attachContext($docId,'building','41004','supporting');
    check('DOSSIER_MULTI_CONTEXT_HIDDEN',count($dossier->list(41002,41001,'dossier'))===2);
    try { $dossier->download(41002,41001,$docId); throw new LogicException('extra_context_download'); } catch (RuntimeException $expected) {}
    echo "PROJECT_DOSSIER_MARIADB_PASS\n";
} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $entry){if($entry->isDir())rmdir($entry->getPathname());else unlink($entry->getPathname());}
    rmdir($root);
}
