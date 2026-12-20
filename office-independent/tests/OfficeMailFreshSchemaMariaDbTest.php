<?php
declare(strict_types=1);
// Optional isolated integration fixture, never accepts a real Office database.
require_once __DIR__.'/OfficeMailFreshSchemaContractTest.php';
require_once __DIR__.'/../src/Mail/OfficeNativeMailboxRepository.php';
require_once __DIR__.'/../src/Mail/OfficeFunctionalMailIngest.php';
require_once __DIR__.'/../src/Documents/OfficePrivateFileStorage.php';
use Brebo\Office\Mail\OfficeMailFreshSchema;
use Brebo\Office\Mail\OfficeNativeMailboxRepository;
use Brebo\Office\Mail\OfficeFunctionalMailIngest;
use Brebo\Office\Documents\OfficePrivateFileStorage;

if(PHP_SAPI!=='cli')exit(2);
$dsn=getenv('MAIL_SCHEMA_FIXTURE_DSN');
if(!is_string($dsn)||$dsn===''){echo "MAIL_FRESH_SCHEMA_FIXTURE=NOT_RUN\n";exit(0);}
$db=new PDO($dsn,(string)getenv('MAIL_SCHEMA_FIXTURE_USER'),(string)getenv('MAIL_SCHEMA_FIXTURE_PASSWORD'),[
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
if($db->query('SELECT DATABASE()')->fetchColumn()!=='office_mail_fresh_schema_fixture'
    || OfficeMailFreshSchema::preflight($db)!=='FRESH')throw new RuntimeException('EMPTY_DISPOSABLE_SCHEMA_REQUIRED');
$assert=static function(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);};
$parts=OfficeMailFreshSchema::statements();
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_NOT_COMPLETE','Empty core accepted');
$db->exec($parts[0]);
$assert(OfficeMailFreshSchema::preflight($db)==='PARTIAL_BLOCKED','Partial schema accepted');
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_NOT_COMPLETE','Partial core accepted');
foreach(array_slice($parts,1) as $sql)$db->exec($sql);
$assert(OfficeMailFreshSchema::preflight($db)==='EXISTING_REQUIRES_VERIFY','Existing schema accepted as fresh');
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Fresh core rejected');
$db->exec("ALTER TABLE office_mail_board_moves MODIFY id BIGINT UNSIGNED NOT NULL");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_MISMATCH','Missing auto-increment accepted');
$db->exec("ALTER TABLE office_mail_board_moves MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Restored auto-increment rejected');
$db->exec("ALTER TABLE office_mail_mailboxes ALTER COLUMN active SET DEFAULT 1");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_ACTIVATION_DEFAULT_MISMATCH','Unsafe activation accepted');
$db->exec("ALTER TABLE office_mail_mailboxes ALTER COLUMN active SET DEFAULT 0");
// All mutations below remain inside the empty, named disposable fixture.
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN created_at DROP DEFAULT");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_DEFAULT_MISMATCH','Missing message timestamp default accepted');
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN created_at SET DEFAULT CURRENT_TIMESTAMP");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Restored timestamp default rejected');
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN sender DROP DEFAULT");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_DEFAULT_MISMATCH','Missing empty string default accepted');
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN sender SET DEFAULT ''");
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN classification_status SET DEFAULT 'approved'");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_DEFAULT_MISMATCH','Changed classification default accepted');
$db->exec("ALTER TABLE office_mail_messages ALTER COLUMN classification_status SET DEFAULT 'unprocessed'");
$db->exec("ALTER TABLE office_mail_sync_cursors ALTER COLUMN last_uid SET DEFAULT 1");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_DEFAULT_MISMATCH','Changed cursor default accepted');
$db->exec("ALTER TABLE office_mail_sync_cursors ALTER COLUMN last_uid SET DEFAULT 0");
$db->exec("ALTER TABLE office_mail_mailboxes MODIFY updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_DEFAULT_MISMATCH','Missing timestamp update accepted');
$db->exec("ALTER TABLE office_mail_mailboxes MODIFY updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Restored canonical defaults rejected');
$db->exec("ALTER TABLE office_mail_mailbox_access MODIFY operator_id VARCHAR(127) NOT NULL");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_COLUMN_MISMATCH','Operator identity drift accepted');
$db->exec("ALTER TABLE office_mail_mailbox_access MODIFY operator_id VARCHAR(128) NOT NULL");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Restored core rejected');
$db->exec("INSERT INTO office_mail_mailboxes(address,label,mailbox_type,credential_ref,gateway_ref)
 VALUES('inbox@example.invalid','Fixture','functional','','fixture-ref')");
$id=(int)$db->lastInsertId();
$repo=new OfficeNativeMailboxRepository($db);
$ingest=new OfficeFunctionalMailIngest($db,$repo);
$assert($repo->visibleMailboxes('operator-fixture')===[],'Inactive mailbox visible');
$db->exec("UPDATE office_mail_mailboxes SET active=1 WHERE id=$id");
$assert($repo->visibleMailboxes('operator-fixture')===[],'Missing ACL accepted');
$db->exec("INSERT INTO office_mail_mailbox_access(mailbox_id,operator_id,can_read) VALUES($id,'operator-fixture',1)");
$assert(count($repo->visibleMailboxes('operator-fixture'))===1,'Explicit ACL failed');
$assert($repo->inbox($id,'other-operator')===[],'Unauthorized inbox visible');
$input=['source_id'=>'fixture:one','sender'=>'sender@example.invalid','recipient'=>'inbox@example.invalid',
'subject'=>'Fictieve proef','received_at'=>'2026-01-01 09:00:00','body_text'=>'Fixture'];
$root=sys_get_temp_dir().'/mail-fresh-fixture-'.bin2hex(random_bytes(8));
if(!mkdir($root,0700))throw new RuntimeException('Fixture storage unavailable');
$storage=new OfficePrivateFileStorage($root);
$a=[['filename'=>'fixture.pdf','content_type'=>'application/pdf','bytes'=>"%PDF-1.4\n%%EOF\n"]];
$first=$ingest->storeWithAttachments($id,$input,$a,$storage);
$again=$ingest->storeWithAttachments($id,$input,$a,$storage);
$assert($first===$again,'Replay identity changed');
$assert((int)$db->query('SELECT COUNT(*) FROM office_mail_messages')->fetchColumn()===1,'Message duplicate');
$assert((int)$db->query('SELECT COUNT(*) FROM office_mail_attachments')->fetchColumn()===1,'Attachment duplicate');
$assert(count($repo->inbox($id,'operator-fixture'))===1 && $repo->inbox($id,'other-operator')===[],'Mailbox ACL not preserved');
$db->exec("ALTER TABLE office_mail_messages DROP INDEX uq_office_mail_message_identity");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_UNIQUE_KEY_MISMATCH','Missing deduplication index accepted');
$db->exec("ALTER TABLE office_mail_messages ADD UNIQUE KEY uq_office_mail_message_identity (mailbox_id,source_hash)");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_SCHEMA_VERIFIED','Restored deduplication rejected');
$db->exec("ALTER TABLE office_mail_attachments DROP FOREIGN KEY fk_office_mail_attachment_message");
$assert(OfficeMailFreshSchema::verifyExistingCore($db)==='CORE_FOREIGN_KEY_MISMATCH','Missing attachment FK accepted');
echo "OFFICE_MAIL_FRESH_SCHEMA_MARIADB=PASS\n";
echo "DISPOSABLE_FIXTURE_ONLY=1\n";
