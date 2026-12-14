<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Finance/Center/PurchaseHourEvidenceSchema.php';
require_once dirname(__DIR__).'/src/Finance/Center/Ledger.php';
use Brebo\Office\Finance\Center\{PurchaseHourEvidenceSchema as Schema,PurchaseHourEvidence as Evidence,Ledger,Amounts};
use Brebo\Office\Documents\OfficePrivateFileStorage;

function check(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);}
function blocked(callable $fn):void {try{$fn();}catch(RuntimeException|DomainException|InvalidArgumentException $e){return;}throw new LogicException('Expected blocked operation');}
$dsn=getenv('OFFICE_HOUR_EVIDENCE_CI_DSN');
if($dsn!=='mysql:host=127.0.0.1;port=3306;dbname=finance_hour_evidence_ci;charset=utf8mb4')
    throw new RuntimeException('Dedicated disposable CI database required');
$db=new PDO($dsn,getenv('OFFICE_HOUR_EVIDENCE_CI_USER')?:null,getenv('OFFICE_HOUR_EVIDENCE_CI_PASSWORD')?:null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
check($db->query('SELECT DATABASE()')->fetchColumn()==='finance_hour_evidence_ci','Wrong DB');
check((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()===0,'Fresh disposable schema required');

$parents=[
 'office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL)',
 'office_finance_postings (id BIGINT UNSIGNED PRIMARY KEY,source_kind VARCHAR(24),status VARCHAR(24),booking_date DATE)',
 'office_finance_invoices (id BIGINT UNSIGNED PRIMARY KEY,supplier_id BIGINT UNSIGNED,supplier_name VARCHAR(255),invoice_date DATE,status VARCHAR(24))',
 'office_finance_invoice_lines (id BIGINT UNSIGNED PRIMARY KEY,invoice_id BIGINT UNSIGNED,office_project_id BIGINT UNSIGNED,line_number INT)',
 'office_finance_invoice_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,invoice_id BIGINT UNSIGNED,event_type VARCHAR(64),operator_id VARCHAR(128),event_data LONGTEXT)',
 'office_inzet_approved_hours (id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED,person_id BIGINT UNSIGNED,work_date DATE,approved_seconds INT,approved_at DATETIME)',
 'office_inzet_actual_labour_costs (approved_hours_id BIGINT UNSIGNED,project_id BIGINT UNSIGNED,person_id BIGINT UNSIGNED,work_date DATE,amount_cents BIGINT,approved_seconds INT)',
 'office_inzet_people (id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(255))',
 'office_operator_accounts (id BIGINT UNSIGNED PRIMARY KEY,active INT)',
 'office_project_memberships (operator_id BIGINT UNSIGNED,project_id BIGINT UNSIGNED,permission VARCHAR(24))',
 'office_module_permissions (operator_id BIGINT UNSIGNED,module VARCHAR(24),permission VARCHAR(24))',
 'office_test_site_administrators (operator_id BIGINT UNSIGNED PRIMARY KEY)',
 'office_documents (id BIGINT UNSIGNED PRIMARY KEY,original_id BIGINT UNSIGNED,original_filename VARCHAR(255),lifecycle_status VARCHAR(24))',
 'office_document_originals (id BIGINT UNSIGNED PRIMARY KEY,storage_key VARCHAR(255),sha256 CHAR(64),byte_size BIGINT,storage_provider VARCHAR(40))',
 'office_document_contexts (document_id BIGINT UNSIGNED,context_type VARCHAR(24),context_id VARCHAR(128))',
];
foreach($parents as $ddl)$db->exec('CREATE TABLE '.$ddl.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
check(Schema::plan($db)==='PENDING'&&!Schema::registered($db),'Clean plan read-only');
check(!Schema::tableExists($db,Schema::TABLE)&&!Schema::tableExists($db,Schema::ATTRIBUTIONS),'Plan did not create tables');
$db->exec(Schema::attribution());
blocked(fn()=>Schema::plan($db));
blocked(fn()=>Schema::install($db));
check(!Schema::tableExists($db,Schema::TABLE),'Partial schema not adopted');
$db->exec('DROP TABLE '.Schema::ATTRIBUTIONS); // disposable fixture only
Schema::install($db);
check(Schema::plan($db)==='VERIFIED'&&Schema::registered($db),'Installed and registered');
Schema::install($db);
check((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===1,'Idempotent registration');
$db->exec("UPDATE office_development_migrations SET checksum='".str_repeat('f',64)."'");
blocked(fn()=>Schema::plan($db));blocked(fn()=>Schema::registered($db));
$db->prepare('UPDATE office_development_migrations SET checksum=?')->execute([Schema::checksum()]);
$db->exec('ALTER TABLE '.Schema::ATTRIBUTIONS.' ADD COLUMN fixture_drift INT');
blocked(fn()=>Schema::plan($db));
$db->exec('ALTER TABLE '.Schema::ATTRIBUTIONS.' DROP COLUMN fixture_drift');
check(Schema::plan($db)==='VERIFIED','Drift restored');
$db->exec("INSERT INTO office_operator_accounts VALUES(1,1),(2,1);
 INSERT INTO office_module_permissions VALUES(1,'finance','read'),(1,'finance','draft_edit'),(2,'finance','read'),(2,'finance','draft_edit');
 INSERT INTO office_project_memberships VALUES(1,10,'manage'),(2,10,'read');
 INSERT INTO office_test_site_administrators VALUES(1);
 INSERT INTO office_inzet_people VALUES(7,'A'),(8,'B'),(9,'Eigen');
 INSERT INTO office_inzet_approved_hours VALUES(1,10,7,'2026-11-02',5400,'2026-11-03 10:00:00'),(2,10,8,'2026-11-02',3600,'2026-11-03 10:00:00'),(3,10,9,'2026-11-02',2700,'2026-11-03 10:00:00');
 INSERT INTO office_inzet_actual_labour_costs VALUES(1,10,7,'2026-11-02',6000,5400),(2,10,8,'2026-11-02',4500,3600),(3,10,9,'2026-11-02',3500,2700);
 INSERT INTO office_finance_invoices VALUES(91,91,'A BV','2026-11-18','draft'),(92,92,'B BV','2026-11-18','draft');
 INSERT INTO office_finance_invoice_lines VALUES(91,91,10,1),(92,92,10,1);
 INSERT INTO office_finance_postings VALUES(1,'purchase','booked','2026-11-18');
 INSERT INTO office_document_contexts VALUES(201,'project','10')");
putenv('OFFICE_BASE_PATH=/office-test');
$root=sys_get_temp_dir().'/finance-hour-schema-'.bin2hex(random_bytes(8));mkdir($root,0700);
register_shutdown_function(static function()use($root):void{
    if(!is_dir($root))return;
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}
    rmdir($root);
});
putenv('OFFICE_DOCUMENT_STORAGE_ROOT='.$root);
$file=$root.'/fixture.txt';file_put_contents($file,'Reviewed supplier A row 1');
$original=(new OfficePrivateFileStorage($root))->put($file);
$db->prepare('INSERT INTO office_document_originals VALUES(201,?,?,?,?)')->execute([$original['storage_key'],$original['sha256'],$original['size'],$original['storage_provider']]);
$db->exec("INSERT INTO office_documents VALUES(201,201,'fixture.txt','active')");
$e=Evidence::forActor($db,'1');$ledger=new Ledger($db,'1');$a=$ledger->purchase(91);$b=$ledger->purchase(92);
check($e->choices($a)===[],'No unverified hour offered');
$preview=$e->previewReview(91,1,201,'row 1');
blocked(fn()=>Evidence::forActor($db,'2')->confirmReview(91,1,201,'row 1',$preview['review_hash'],'No access'));
$e->confirmReview(91,1,201,'row 1',$preview['review_hash'],'Checked exact original row and identity');
$choices=$e->choices($a,'2026-W45');
check(count($choices)===1&&(int)$choices[0]['id']===1&&$e->choices($b)===[],'Only A selectable');
$db->beginTransaction();
try {
    blocked(fn()=>$e->verify($b,[$choices[0]['token']]));
    $proof=$e->verify($a,[$choices[0]['token']]);
    check(count($proof)===1&&$proof[0][6]['supplier_id']==='91','Locked proof exact');
    $e->record(1,$proof);
    $db->commit();
} catch(Throwable $err) {if($db->inTransaction())$db->rollBack();throw $err;}
$sum=fn()=>(int)$db->query('SELECT SUM(c.amount_cents) FROM office_inzet_actual_labour_costs c WHERE c.project_id=10'.Evidence::uncovered($db,'c.approved_hours_id'))->fetchColumn();
check($sum()===8000,'B and own costs intact');
$db->beginTransaction();
try{$e->release(1);$db->commit();}catch(Throwable $err){$db->rollBack();throw $err;}
check($sum()===14000,'Reversal releases only A');
echo "PURCHASE_HOUR_EVIDENCE_MIGRATION_MYSQL_PASS\n";
