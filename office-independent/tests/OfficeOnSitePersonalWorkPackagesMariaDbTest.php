<?php
declare(strict_types=1);

$root=dirname(__DIR__);
foreach (['Inzet/OfficeInzetSchema','Inzet/OnSiteDeviceTokenSchema','Inzet/OnSiteDeviceTokenRepository',
    'Inzet/OnSiteWorkPackageRepository','Documents/OfficeDocumentRegistry',
    'Project/OfficeProjectBreakdownWriter'] as $name) require_once $root.'/src/'.$name.'.php';

use Brebo\Office\Inzet\OfficeInzetSchema;
use Brebo\Office\Inzet\OnSiteDeviceTokenSchema;
use Brebo\Office\Inzet\OnSiteWorkPackageRepository;
use Brebo\Office\Documents\OfficeDocumentRegistry;

$dsn=getenv('OFFICE_ONSITE_PACKAGE_TEST_DSN');
if (!is_string($dsn)||!preg_match('/^mysql:host=127\.0\.0\.1;port=3306;dbname=onsite_work_packages_ci;charset=utf8mb4$/D',$dsn))
    throw new RuntimeException('fixture_database_required');
$db=new PDO($dsn,(string)getenv('OFFICE_ONSITE_PACKAGE_TEST_USER'),(string)getenv('OFFICE_ONSITE_PACKAGE_TEST_PASSWORD'),
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if ($db->query('SELECT DATABASE()')->fetchColumn()!=='onsite_work_packages_ci'
    || (int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0)
    throw new RuntimeException('fresh_fixture_database_required');
$db->exec('CREATE TABLE office_projects(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_risks(id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE office_project_memberships(project_id BIGINT UNSIGNED NOT NULL,operator_id BIGINT UNSIGNED NOT NULL,
    permission VARCHAR(16) NOT NULL,PRIMARY KEY(project_id,operator_id)) ENGINE=InnoDB');
foreach (OfficeInzetSchema::statements() as $sql) $db->exec($sql);
foreach (OnSiteDeviceTokenSchema::statements() as $sql) $db->exec($sql);
foreach (OfficeDocumentRegistry::schema() as $sql) $db->exec($sql);
foreach ([$root.'/deployment/hostinger/sql/office-project-wbs-rbs.sql'] as $file) {
    $source=file_get_contents($file);
    if (!is_string($source)) throw new RuntimeException('missing_fixture_schema');
    foreach (array_filter(array_map('trim',explode(';',preg_replace('/^--[^\n]*$/m','',$source)))) as $sql) $db->exec($sql);
}
// Run the same reviewed migration class that the privileged VPS CLI uses.
require_once $root.'/deployment/vps/OfficeOnSiteWorkPackageSchema.php';
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL,applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
if (OfficeOnSiteWorkPackageSchema::plan($db,$root)['status']!=='PENDING') throw new RuntimeException('fixture_plan_not_pending');
if ((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'office_onsite_package_%'")->fetchColumn()!==0) throw new RuntimeException('plan_must_not_write');
OfficeOnSiteWorkPackageSchema::install($db,$root);
OfficeOnSiteWorkPackageSchema::install($db,$root);
if(OfficeOnSiteWorkPackageSchema::plan($db,$root)['status']!=='VERIFIED')throw new RuntimeException('fixture_plan_not_verified');
if((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()!==1)throw new RuntimeException('migration_not_idempotent');
$db->exec("UPDATE office_development_migrations SET checksum=REPEAT('0',64)");
$blocked=false;
try { OfficeOnSiteWorkPackageSchema::plan($db,$root); } catch(RuntimeException $e) { $blocked=$e->getMessage()==='PACKAGE_MIGRATION_CHECKSUM_CHANGED'; }
if(!$blocked)throw new RuntimeException('checksum_mismatch_not_blocked');
$q=$db->prepare('UPDATE office_development_migrations SET checksum=?');
$q->execute([OfficeOnSiteWorkPackageSchema::source($root)['checksum']]);
echo "ONSITE_WORK_PACKAGE_MIGRATION_FIXTURE_PASS\n";
$db->exec("INSERT INTO office_projects VALUES(10),(20)");
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1),(2,1),(3,0)");
$db->exec("INSERT INTO office_project_memberships VALUES(10,1,'manage'),(10,2,'read'),(10,3,'manage'),(20,1,'manage')");
$db->exec("INSERT INTO office_inzet_people(id,display_name,active) VALUES(101,'Fixture A',1),(102,'Fixture B',1),(103,'Fixture C',1),(104,'Inactive',0)");
$db->exec("INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(10,101),(10,102),(10,104),(20,103)");
$db->exec("INSERT INTO office_project_wbs_nodes(id,project_id,code,title,description) VALUES(11,10,'WP-1','Kozijnen','Fixture'),(21,20,'WP-2','Glas','Fixture')");
$tokens=[101=>str_repeat('A',43),102=>str_repeat('B',43),103=>str_repeat('C',43),104=>str_repeat('D',43)];
foreach ($tokens as $person=>$token) {
    $stmt=$db->prepare('INSERT INTO office_onsite_device_tokens(token_hash,person_id) VALUES(?,?)');
    $stmt->execute([hash('sha256',$token),$person]);
}
for ($i=1;$i<=4;$i++) {
    $hash=hash('sha256','fixture-'.$i);
    $stmt=$db->prepare("INSERT INTO office_document_originals(id,sha256,storage_provider,storage_key,byte_size) VALUES(?,?,'office_private',?,100)");
    $stmt->execute([$i,$hash,'originals/'.substr($hash,0,2).'/'.$hash]);
    $stmt=$db->prepare("INSERT INTO office_documents(id,original_id,title,original_filename,mime_type) VALUES(?,?,?,?,'application/pdf')");
    $stmt->execute([$i,$i,'Fixture '.$i,'fixture-'.$i.'.pdf']);
}
$db->exec("INSERT INTO office_document_contexts(document_id,context_type,context_id,relation_role) VALUES
    (1,'project','10','origin'),(2,'project','20','origin'),(3,'project','10','origin'),(3,'personnel','101','supporting'),(4,'project','10','origin')");
$repo=new OnSiteWorkPackageRepository($db);
$checks=0;
$check=static function(bool $valid,string $label) use (&$checks): void {
    if (!$valid) throw new RuntimeException('FAIL '.$label); $checks++;
};
$reject=static function(callable $fn,string $label) use ($check): void {
    try { $fn(); } catch (DomainException|InvalidArgumentException $e) { $check(true,$label); return; }
    $check(false,$label);
};
$reject(fn()=>$repo->release(2,10,11,1,0,'Fixture',[101],[1=>'drawing']),'read-only operator');
$reject(fn()=>$repo->release(3,10,11,1,0,'Fixture',[101],[1=>'drawing']),'inactive operator');
$reject(fn()=>$repo->release(1,10,11,1,0,'Fixture',[103],[1=>'drawing']),'cross-project recipient');
$reject(fn()=>$repo->release(1,10,11,1,0,'Fixture',[104],[1=>'drawing']),'inactive recipient');
$reject(fn()=>$repo->release(1,10,11,1,0,'Fixture',[101],[2=>'drawing']),'cross-project document');
$reject(fn()=>$repo->release(1,10,11,1,0,'Fixture',[101],[3=>'drawing']),'multi-context document');
$check($repo->release(1,10,11,1,0,'Controleer woning 24.',[101],[1=>'drawing',4=>'product_sheet'])===1,'first release');
$check($repo->forDevice($tokens[102])===[],'same project other employee excluded');
$check($repo->forDevice($tokens[103])===[],'cross-project employee excluded');
$rows=$repo->forDevice($tokens[101]);
$check(count($rows)===1 && $rows[0]['project_id']==='10' && $rows[0]['wbs_node_id']==='11','personal package visible');
$check(count($rows[0]['documents'])===2 && !isset($rows[0]['documents'][0]['storage_key']),'only explicitly released document metadata');
$check($repo->authorizedDocument($tokens[101],10,11,1,1)['category']==='drawing','authorized document');
$reject(fn()=>$repo->authorizedDocument($tokens[102],10,11,1,1),'unassigned employee download');
$reject(fn()=>$repo->authorizedDocument($tokens[101],10,11,1,2),'unreleased document');
$reject(fn()=>$repo->acknowledge($tokens[102],10,11,1),'unassigned employee acknowledgement');
$repo->acknowledge($tokens[101],10,11,1);
$ack=$repo->forDevice($tokens[101])[0]['acknowledged_at'];
$repo->acknowledge($tokens[101],10,11,1);
$check($ack!==null && $repo->forDevice($tokens[101])[0]['acknowledged_at']===$ack,'idempotent acknowledgement');
$view=$repo->managementView(1,10);
$check(count($view['nodes'])===1 && count($view['people'])===2 && $view['nodes'][0]['recipients'][0]['acknowledged_at']===$ack,'manager sees acknowledgement');
$reject(fn()=>$repo->managementView(2,10),'manager view access');
$reject(fn()=>$repo->release(1,10,11,1,0,'Stale',[101],[]),'stale release');
$check($repo->release(1,10,11,1,1,'Nieuwe revisie',[102],[1=>'detail'])===2,'second release');
$check($repo->forDevice($tokens[101])===[] && $repo->forDevice($tokens[102])[0]['acknowledged_at']===null,'explicit reassignment resets visibility and confirmation');
$reject(fn()=>$repo->acknowledge($tokens[101],10,11,1),'old release not acknowledged');
$reject(fn()=>$repo->authorizedDocument($tokens[101],10,11,1,1),'old release download denied');
$db->exec("INSERT INTO office_document_contexts(document_id,context_type,context_id,relation_role) VALUES(1,'building','8','supporting')");
$check($repo->forDevice($tokens[102])[0]['documents']===[],'document context changes fail closed');
$reject(fn()=>$repo->authorizedDocument($tokens[102],10,11,2,1),'changed context download denied');
$writer=new \Brebo\Office\Project\OfficeProjectBreakdownWriter($db);
$reject(fn()=>$writer->updatePackage(10,21,1,1,'Ander project','Fixture'),'cross-project WBS edit');
$writer->updatePackage(10,11,1,1,'Kozijnen','Fixture');
$check(count($repo->forDevice($tokens[102]))===1,'unchanged WBS preserves existing release');
$writer->updatePackage(10,11,1,1,'Kozijnen – gewijzigd','Nieuwe instructiecontext');
$reject(fn()=>$writer->updatePackage(10,11,1,1,'Verouderde invoer','Fixture'),'stale WBS edit');
$check($repo->forDevice($tokens[102])===[],'changed WBS requires new release');
$reject(fn()=>$repo->release(1,10,11,1,2,'Stale WBS',[102],[]),'stale WBS revision');
$check($repo->release(1,10,11,2,2,'Actueel',[102],[4=>'product_sheet'])===3,'new WBS revision');
$check($repo->forDevice($tokens[102])[0]['title']==='Kozijnen – gewijzigd','released WBS shows the current title');
$db->exec('DELETE FROM office_inzet_project_team WHERE project_id=10 AND person_id=102');
$check($repo->forDevice($tokens[102])===[],'removed team access denied');
$db->exec('UPDATE office_onsite_device_tokens SET revoked_at=UTC_TIMESTAMP() WHERE person_id=102');
$reject(fn()=>$repo->forDevice($tokens[102]),'revoked device denied');
$check($repo->release(1,10,11,2,3,'',[],[])===4,'withdraw package');
$reject(fn()=>$repo->forDevice($tokens[104]),'inactive person device denied');
$check((int)$db->query('SELECT COUNT(*) FROM office_onsite_package_releases')->fetchColumn()===4,'history preserved');
echo "ONSITE_PERSONAL_WORK_PACKAGES_MARIADB_PASS checks=".$checks."\n";
