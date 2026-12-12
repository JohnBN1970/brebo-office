<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceSchema.php';
use Brebo\Office\Maintenance\OfficeMaintenanceSchema;

$dsn = (string)(getenv('MJOP_SCHEMA_CI_DSN') ?: '');
if (!str_starts_with($dsn, 'mysql:host=127.0.0.1;port=3306;dbname=brebo_office_test;')
    || getenv('MJOP_SCHEMA_CI_USER') !== 'root') {
    throw new RuntimeException('Dedicated disposable MJOP MariaDB fixture required');
}
$admin = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root',
    (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$admin->exec('CREATE DATABASE brebo_office_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db = new PDO($dsn, 'root', (string)getenv('MJOP_SCHEMA_CI_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$db->exec("CREATE TABLE office_buildings (
 id BIGINT UNSIGNED NOT NULL PRIMARY KEY, building_name VARCHAR(200) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO office_buildings VALUES (10,'CI fictief onderhoudsgebouw')");
$assert = static function(bool $truth, string $reason): void {
    if (!$truth) throw new RuntimeException('MJOP_MARIADB: '.$reason);
};
$assert(!OfficeMaintenanceSchema::ready($db), 'maintenance must start uninstalled');
OfficeMaintenanceSchema::migrate($db);
$assert(OfficeMaintenanceSchema::ready($db), 'real database migration applies');
OfficeMaintenanceSchema::migrate($db);
$assert(count(OfficeMaintenanceSchema::COLUMNS) === 3, 'exactly three additive tables');
$expected = [
  'office_maintenance_dossiers'=>'office_buildings',
  'office_maintenance_revisions'=>'office_maintenance_dossiers',
  'office_maintenance_reports'=>'office_maintenance_dossiers',
];
foreach ($expected as $child=>$parent) {
    $q=$db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME=?");
    $q->execute([$child,$parent]);
    $assert((int)$q->fetchColumn() === 1, 'FK from '.$child.' to '.$parent);
}
$db->exec("INSERT INTO office_maintenance_dossiers
 (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
 VALUES (10,1,'{}',1,1)");
$db->exec("INSERT INTO office_maintenance_revisions
 (building_id,revision,payload,action,actor_operator_id)
 VALUES (10,1,'{}','initial',1)");
$rejected=false;
try {
    $db->exec("INSERT INTO office_maintenance_dossiers
        (building_id,revision,payload,created_by_operator_id,updated_by_operator_id)
        VALUES (999,1,'{}',1,1)");
} catch (PDOException $e) { $rejected=true; }
$assert($rejected, 'foreign key prevents orphan maintenance dossier');
$expectedHash=hash('sha256',implode(";\n",OfficeMaintenanceSchema::statements()));
$q=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
$q->execute([OfficeMaintenanceSchema::MIGRATION]);
$assert(hash_equals($expectedHash,(string)$q->fetchColumn()),'migration ledger checksum');
$db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64)
    WHERE migration_id='building-maintenance-v1'");
$rejected=false;
try { OfficeMaintenanceSchema::migrate($db); }
catch (RuntimeException $e) { $rejected=str_contains($e->getMessage(),'MAINTENANCE_MIGRATION_CHECKSUM_CHANGED'); }
$assert($rejected,'changed migration checksum must fail closed');
echo "MJOP_MARIADB_SCHEMA_LEDGER_FK=PASS\n";


// The existing disposable MariaDB fixture also exercises the real document registry.
// No changes to the immutable schema migration checksum or runtime installer.
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceRepository.php';
require_once dirname(__DIR__).'/src/Documents/OfficeDocumentRegistry.php';
use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenanceRepository;
use Brebo\Office\Documents\OfficeDocumentRegistry;

$db->exec("ALTER TABLE office_buildings ADD street_address VARCHAR(200) NOT NULL DEFAULT '',
    ADD postal_code VARCHAR(20) NOT NULL DEFAULT '',ADD city VARCHAR(100) NOT NULL DEFAULT '',ADD active INTEGER NOT NULL DEFAULT 1");
$db->exec("INSERT INTO office_buildings (id,building_name) VALUES (20,'CI PDF archiefgebouw')");
foreach([
    'CREATE TABLE office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active INTEGER NOT NULL,can_edit_crm INTEGER NOT NULL)',
    'CREATE TABLE office_projects (id BIGINT UNSIGNED PRIMARY KEY)',
    'CREATE TABLE office_project_buildings (project_id BIGINT UNSIGNED NOT NULL,building_id BIGINT UNSIGNED NOT NULL)',
    'CREATE TABLE office_project_memberships (project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,permission VARCHAR(20) NOT NULL)',
] as $statement)$db->exec($statement);
$db->exec("INSERT INTO office_operator_accounts VALUES (1,1,1),(2,1,0),(3,1,0)");
$db->exec("INSERT INTO office_projects VALUES (100),(200)");
$db->exec("INSERT INTO office_project_buildings VALUES (100,10),(200,20)");
$db->exec("INSERT INTO office_project_memberships VALUES (200,1,'manage'),(200,2,'read'),(100,3,'read')");
foreach(OfficeDocumentRegistry::schema() as $statement)$db->exec($statement);

$env=['OFFICE_BASE_PATH','OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED','OFFICE_DOCUMENT_STORAGE_ROOT','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'];
$old=[];foreach($env as $name)$old[$name]=getenv($name);
$root=sys_get_temp_dir().'/mjop-archive-ci-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
    putenv('OFFICE_BASE_PATH=/office-test');putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled');
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);putenv('OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED');
    $repo=new OfficeMaintenanceRepository($db);
    $d=OfficeMaintenanceInput::defaults(2027);$d['settings']['horizon']=3;
    $assert($repo->save(1,20,$d,0,'save_settings')===1,'archive fixture revision');
    $report=$repo->issue(1,20,1,'basis');$snapshot=$repo->report(2,20,$report);$archive=$snapshot['pdf_archive'];
    $bytes=$repo->reportPdf(2,20,$report);
    $assert(str_starts_with($bytes,'%PDF-')&&hash('sha256',$bytes)===$archive['sha256']&&strlen($bytes)===$archive['byte_size'],'exact archived PDF retrieved');
    $q=$db->prepare("SELECT COUNT(*) FROM office_document_contexts WHERE document_id=? AND context_type='building' AND context_id='20' AND relation_role='durable'");$q->execute([$archive['document_id']]);
    $assert((int)$q->fetchColumn()===1,'canonical building document registered');
    $assert((int)$db->query("SELECT COUNT(*) FROM office_document_sources WHERE source_system='maintenance_report_pdf'")->fetchColumn()===1,'single immutable source');
    $blocked=false;try{$repo->reportPdf(3,20,$report);}catch(DomainException $e){$blocked=true;}$assert($blocked,'cross-building read rejected');
    $blocked=false;try{$repo->issue(2,20,1,'basis');}catch(DomainException $e){$blocked=true;}$assert($blocked,'reader cannot archive reports');
    putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=disabled');
    $assert($repo->reportPdf(2,20,$report)===$bytes,'read exact PDF after flag disabled');
    $legacy=$repo->issue(1,20,1,'basis');$assert(!isset($repo->report(2,20,$legacy)['pdf_archive'])&&str_starts_with($repo->reportPdf(2,20,$legacy),'%PDF-'),'historical snapshot-only path preserved');
    putenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED=enabled');
    $q=$db->prepare("INSERT INTO office_document_contexts(document_id,context_type,context_id,relation_role) VALUES (?,'building','10','durable')");$q->execute([$archive['document_id']]);
    $blocked=false;try{$repo->reportPdf(2,20,$report);}catch(RuntimeException $e){$blocked=true;}$assert($blocked,'unexpected additional document context fails closed');
    $q=$db->prepare("DELETE FROM office_document_contexts WHERE document_id=? AND context_id='10'");$q->execute([$archive['document_id']]);
    $path=$root.'/originals/'.substr($archive['sha256'],0,2).'/'.$archive['sha256'];
    file_put_contents($path,'altered');$blocked=false;try{$repo->reportPdf(2,20,$report);}catch(RuntimeException $e){$blocked=true;}$assert($blocked,'altered PDF refused, never regenerated');
    file_put_contents($path,$bytes);clearstatcache(true,$path);
    $assert($repo->reportPdf(2,20,$report)===$bytes,'fixture restoration exact');
    $before=(int)$db->query('SELECT COUNT(*) FROM office_maintenance_reports')->fetchColumn();
    $docBefore=(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn();
    putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root.'/missing');
    $blocked=false;try{$repo->issue(1,20,1,'basis');}catch(RuntimeException $e){$blocked=true;}
    $assert($blocked&&(int)$db->query('SELECT COUNT(*) FROM office_maintenance_reports')->fetchColumn()===$before
        &&(int)$db->query('SELECT COUNT(*) FROM office_documents')->fetchColumn()===$docBefore,'storage failure rolls back report and registry');
    echo "MJOP_MARIADB_IMMUTABLE_PDF_ARCHIVE=PASS\n";
}finally{
    foreach($old as $name=>$value)putenv($value===false?$name:$name.'='.$value);
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($items as $item){if($item->isDir())rmdir($item->getPathname());else unlink($item->getPathname());}rmdir($root);
}
