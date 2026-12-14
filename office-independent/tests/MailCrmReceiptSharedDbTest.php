<?php
declare(strict_types=1);
// Only the disposable MariaDB service in the existing material CI job.
if(getenv('MAIL_CRM_SHARED_FIXTURE')!=='u213420663_office_test'||getenv('MATERIAL_TEST_PASSWORD')!=='stock_fixture_root')
    throw new RuntimeException('Disposable shared test fixture required');
$root=dirname(__DIR__);
require_once $root.'/src/Crm/OfficeCrmRelationsSchema.php';
require_once $root.'/src/Crm/OfficeCrmMailRelationCandidates.php';
require_once $root.'/src/Mail/OfficeFunctionalMailIngest.php';
require_once $root.'/src/Mail/OfficeNativeMailboxRepository.php';
require_once $root.'/deployment/vps/mail-crm-receipt-migrate.php';
require_once dirname($root).'/scripts/deployment/office_test_mail_crm_receipt_migration.php';
use Brebo\Office\Crm\OfficeCrmMailRelationCandidates;
use Brebo\Office\Crm\OfficeCrmRelationsSchema;
use Brebo\Office\Mail\OfficeFunctionalMailIngest;
use Brebo\Office\Mail\OfficeNativeMailboxRepository;
$connect=static fn(string $name):PDO=>new PDO('mysql:host=127.0.0.1;port=3306;dbname='.$name.';charset=utf8mb4','root',getenv('MATERIAL_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$expect=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$db=$connect('u213420663_office_test');
$expect($db->query('SELECT DATABASE()')->fetchColumn()==='u213420663_office_test','shared test identity');
$expect((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0,'new disposable fixture only');
$db->exec(file_get_contents($root.'/database/office_native_mail.sql'));
foreach(OfficeCrmRelationsSchema::statements()as$sql)$db->exec($sql);
$db->exec("CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB;
    CREATE TABLE office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT NOT NULL) ENGINE=InnoDB;
    INSERT INTO office_operator_accounts VALUES(1,1),(2,1);
    INSERT INTO office_mail_mailboxes(id,address,label,mailbox_type,owner_operator_id,credential_ref,active)
      VALUES(1,'inbox@company.example','CI shared','functional',NULL,'ci',1),(2,'private@company.example','CI private','personal',1,'ci',1);
    INSERT INTO office_mail_mailbox_access(mailbox_id,operator_id,can_read) VALUES(1,1,1);
    INSERT INTO office_crm_relations(id,relation_kind,display_name,email) VALUES(11,'company','CI supplier','orders@supplier.example');
    INSERT INTO office_crm_relation_roles(relation_id,role_code) VALUES(11,'supplier')");
foreach(['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled',
    'OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED'=>'enabled','OFFICE_MAIL_BOARD_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_TEST_MAIL_CRM_RECEIPT_SCHEMA_INSTALL'=>'disabled']as$k=>$v)putenv($k.'='.$v);
$factory=static fn()=>new OfficeFunctionalMailIngest($db,new OfficeNativeMailboxRepository($db));
$input=static fn(string $id,string $sender):array=>['source_id'=>'imap:Facturen:1:'.$id,'sender'=>$sender,'subject'=>'Gewone mail',
    'body_text'=>'Fictieve tekst','recipient'=>'inbox@company.example','received_at'=>'2026-12-14 08:00:00','suggested_module'=>'finance'];
$old=$factory()->store(1,$input('1','orders@supplier.example'));
$expect(mailCrmReceiptMigrate($db,false)==='PENDING_MAIL_CRM_RECEIPT','shared plan allowed, no schema writes');
try{officeTestMigrateMailCrmReceipt($db,$root);throw new LogicException('shared installer must be opt-in');}
catch(RuntimeException $e){$expect($e->getMessage()==='SHARED_MAIL_CRM_RECEIPT_TEST_SCOPE_REQUIRED','shared install disabled without explicit opt-in');}
$expect(mailCrmReceiptMigrate($db,false)==='PENDING_MAIL_CRM_RECEIPT','disabled installer made no changes');
putenv('OFFICE_TEST_MAIL_CRM_RECEIPT_SCHEMA_INSTALL=enabled');
officeTestMigrateMailCrmReceipt($db,$root);
officeTestMigrateMailCrmReceipt($db,$root);
$expect(mailCrmReceiptMigrate($db,false)==='ALREADY_REGISTERED','same checksum ledger verified');
$ingest=$factory();
$id=$ingest->store(1,$input('2','orders@supplier.example'));
$unknown=$ingest->store(1,$input('3','new@unknown.example'));
$read=static function(int $id)use($db):array{
    $q=$db->prepare('SELECT crm_receipt_json,crm_receipt_checked_at FROM office_mail_messages WHERE id=?');$q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC);
};
$first=$read($id);$result=json_decode($first['crm_receipt_json'],true,16,JSON_THROW_ON_ERROR);
$expect($result['status']==='known_supplier'&&$result['candidates'][0]===['relation_id'=>'11','score'=>3]&&$first['crm_receipt_checked_at']!==null,'shared IMAP-style mail recognized immediately');
$expect(json_decode($read($unknown)['crm_receipt_json'],true)['status']==='unknown','unknown remains proposal');
$expect($ingest->store(1,$input('2','different@unknown.example'))===$id&&$read($id)===$first,'replay preserves shared receipt');
$expect($read($old)['crm_receipt_json']===null,'unprocessed existing original');
$ingest->reconcileCrmReceipts(1);
$expect(json_decode($read($old)['crm_receipt_json'],true)['status']==='known_supplier','shared pending original reconciled');
$svc=new OfficeCrmMailRelationCandidates($db);
$expect($svc->forMessages([$id],'2',static fn(string $id):bool=>true)===[],'shared mailbox ACL');
$expect($svc->forMessages([$id],'1',static fn(string $id):bool=>true)[$id]['receipt_checked_at']===$first['crm_receipt_checked_at'],'shared live recognition sees timestamp');
$expect($svc->forIngestedMessage(2,$id)===null,'cross-mailbox source forbidden');
$expect((int)$db->query('SELECT COUNT(*) FROM office_crm_relations')->fetchColumn()===1,'no new CRM records');
$expect((int)$db->query('SELECT COUNT(*) FROM office_mail_classification_proposals')->fetchColumn()===0,'no automatic classifications');
$expect($ingest->crmReceiptMetrics()['failures']===0,'shared receipt not deferred');
$other=$connect('office_stock_ledger_ci');
try{mailCrmReceiptMigrate($other,false);throw new LogicException('unrelated database must be denied');}
catch(RuntimeException $e){$expect($e->getMessage()==='TEST_DATABASE_REQUIRED','other database rejected by migration');}
try{officeTestMigrateMailCrmReceipt($other,$root);throw new LogicException('unrelated database must be denied by shared installer');}
catch(RuntimeException $e){$expect($e->getMessage()==='SHARED_MAIL_CRM_RECEIPT_TEST_SCOPE_REQUIRED','shared installer exact database guard');}
$expect((new OfficeCrmMailRelationCandidates($other))->forIngestedMessage(1,$id)===null,'other database denied by matcher');
echo "OFFICE_MAIL_CRM_RECEIPT_SHARED_DATABASE=PASS\n";
