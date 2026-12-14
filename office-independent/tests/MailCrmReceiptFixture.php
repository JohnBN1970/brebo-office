<?php
declare(strict_types=1);

use Brebo\Office\Crm\OfficeCrmMailRelationCandidates;
use Brebo\Office\Mail\OfficeFunctionalMailIngest;
use Brebo\Office\Mail\OfficeNativeMailboxRepository;
use Brebo\Office\Documents\OfficePrivateFileStorage;

function mailCrmReceiptFixture(PDO $db,string $root,Closure $expect):void
{
    require_once __DIR__.'/../src/Mail/OfficeFunctionalMailIngest.php';
    require_once __DIR__.'/../src/Mail/OfficeNativeMailboxRepository.php';
    require_once __DIR__.'/../src/Crm/OfficeCrmMailRelationCandidates.php';
    require_once __DIR__.'/../deployment/vps/mail-crm-receipt-migrate.php';
    $env=['OFFICE_BASE_PATH'=>'/office-test','OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_CRM_ENABLED'=>'enabled',
        'OFFICE_CRM_AUTH_MODE'=>'session_only','OFFICE_CRM_RELATIONS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED'=>'enabled','OFFICE_MAIL_BOARD_SCHEMA_VERIFIED'=>'enabled'];
    $prior=[];foreach($env as$key=>$value){$prior[$key]=getenv($key);putenv($key.'='.$value);}
    $factory=static fn():OfficeFunctionalMailIngest=>new OfficeFunctionalMailIngest($db,new OfficeNativeMailboxRepository($db));
    $input=static fn(string $id,string $sender,string $subject='Gewone mail',string $body='Zonder bijlage'):array=>[
        'source_id'=>'receipt-ci-'.$id,'sender'=>$sender,'subject'=>$subject,'body_text'=>$body,
        'recipient'=>'catalogues@fixture.test','received_at'=>'2026-12-14 08:00:00','suggested_module'=>'finance'];
    $count=static fn(string $table):int=>(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    $snapshot=static fn():array=>array_map($count,['office_crm_relations','office_crm_relation_roles',
        'office_crm_relation_contacts','office_crm_external_identities','brebo_supplier','brebo_article',
        'brebo_article_price','office_mail_classification_proposals','office_mail_board_moves']);
    $businessBefore=$snapshot();
    $before=$count('office_mail_messages');
    try{
        $ingest=$factory();
        $old=$ingest->store(21,$input('before-schema','Leverancier A <orders@ci-supplier.example>'));
        $expect($old>0&&$count('office_mail_messages')===$before+1&&$ingest->crmReceiptMetrics()['status']==='DEFERRED','missing recognition schema must not lose incoming mail');
        $expect(mailCrmReceiptMigrate($db,false)==='PENDING_MAIL_CRM_RECEIPT','receipt migration read-only plan');
        $expect((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_mail_messages' AND COLUMN_NAME IN ('crm_receipt_json','crm_receipt_checked_at')")->fetchColumn()===0,'plan never changes mail schema');
        // Existing unregistered schema must not be adopted silently.
        $db->exec('ALTER TABLE office_mail_messages ADD COLUMN crm_receipt_checked_at DATETIME NULL');
        $rejected=false;
        try{mailCrmReceiptMigrate($db,false);}catch(RuntimeException $e){$rejected=$e->getMessage()==='MAIL_CRM_RECEIPT_UNREGISTERED_OR_PARTIAL_SCHEMA';}
        $expect($rejected,'partial existing schema denied');
        $db->exec('ALTER TABLE office_mail_messages DROP COLUMN crm_receipt_checked_at');
        $expect(mailCrmReceiptMigrate($db,true)==='CREATED_REQUIRES_ACTIVATION','additive receipt schema installed');
        $expect(mailCrmReceiptMigrate($db,true)==='ALREADY_REGISTERED','migration repeat is idempotent');
        $expect((int)$db->query("SELECT COUNT(*) FROM office_development_migrations WHERE migration_id='office-mail-crm-receipt-20261214-v1'")->fetchColumn()===1,'migration recorded');
        $installer=file_get_contents(__DIR__.'/../deployment/vps/mail-crm-receipt-install.sh');
        $helper=file_get_contents(__DIR__.'/../deployment/vps/mail-crm-receipt-migrate.php');
        $expect(is_string($installer)&&is_string($helper)&&str_contains($installer,sha1('blob '.strlen($helper)."\0".$helper))
            &&str_contains($installer,'CONFIRM-OFFICE-TEST-MAIL-CRM-RECEIPT')
            &&strpos($installer,'gzip -t "$backup"')<strpos($installer,'php "$stage/run.php" --apply')
            &&str_contains($installer,'MAIL_CRM_RECEIPT_ACTIVATION=NOT_PERFORMED'),'migration installer checks reviewed blob and backup before apply');
        $row=static function(int $id)use($db):array{
            $q=$db->prepare('SELECT crm_receipt_json,crm_receipt_checked_at,source_hash FROM office_mail_messages WHERE id=?');
            $q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:[];
        };
        $read=static function(int $id)use($row,$expect):array{
            $r=$row($id);$expect(is_string($r['crm_receipt_checked_at'])&&is_string($r['crm_receipt_json']),'receipt timestamp and evidence persisted');
            $v=json_decode($r['crm_receipt_json'],true,16,JSON_THROW_ON_ERROR);
            $expect($v['proposal_only']===true&&$v['version']===1&&hash_equals($r['source_hash'],$v['source_hash']),'receipt evidence bound to original, proposal only');
            $expect(!str_contains($r['crm_receipt_json'],'@')&&!isset($v['sender'],$v['body'],$v['address']),'receipt evidence minimizes personal data');
            return $v;
        };
        $expect($row($old)['crm_receipt_json']===null,'migration leaves existing originals untouched');
        putenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED=disabled');
        $off=$factory();$offId=$off->store(21,$input('disabled','orders@ci-supplier.example'));
        $expect($row($offId)['crm_receipt_json']===null&&$off->crmReceiptMetrics()['status']==='DISABLED','separate receipt feature flag defaults to no writes');
        putenv('OFFICE_TEST_MAIL_CRM_RECEIPT_ENABLED=enabled');
        $ingest=$factory();$knownInput=$input('known','Leverancier A <orders@ci-supplier.example>');
        $known=$ingest->store(21,$knownInput);$knownResult=$read($known);
        $expect($knownResult['status']==='known_supplier'&&$knownResult['candidates'][0]===['relation_id'=>'11','score'=>3],'regular email recognized immediately, before any UI request');
        $unknown=$ingest->store(21,$input('unknown','New business <unknown@other-ci.example>'));
        $expect($read($unknown)['status']==='unknown','unknown sender detected at import without CRM creation');
        $forward=$ingest->store(21,$input('forward','catalogues@fixture.test','FW: gewone mail',"---------- Doorgestuurd bericht ----------\nVan: Leverancier A <orders@ci-supplier.example>\nOnderwerp: Bericht"));
        $expect($read($forward)['status']==='review'&&$read($forward)['forwarded']===true,'forwarded original remains an unconfirmed candidate');
        $domain=$ingest->store(21,$input('domain','support@ci-supplier.example'));
        $expect($read($domain)['status']==='review','domain hint is not an exact match');
        $internal=$ingest->store(21,$input('internal','catalogues@fixture.test'));
        $expect($read($internal)['status']==='internal','internal message not proposed as new supplier');
        $contact=$ingest->store(21,$input('contact','contact@ci-customer.example'));
        $expect($read($contact)['candidates'][0]['relation_id']==='13','existing CRM contact recognized on receipt');
        $attachment=$ingest->storeWithAttachments(21,$input('attachment','orders@ci-supplier.example'),[
            ['filename'=>'receipt-fixture.txt','content_type'=>'text/plain','bytes'=>'Fictieve tekst']
        ],new OfficePrivateFileStorage($root.'/mail-storage'));
        $expect($read($attachment)['status']==='known_supplier','message with attachment uses the same recognition after commit');
        $q=$db->prepare('SELECT module_key,suggested_module FROM office_mail_board_routes WHERE message_id=?');
        $q->execute([$known]);$expect($q->fetch(PDO::FETCH_ASSOC)===['module_key'=>'finance','suggested_module'=>'finance'],'existing functional mail route unaffected');
        $db->exec("UPDATE office_mail_board_routes SET module_key='projecten' WHERE message_id=".$known);
        $first=$row($known);
        $expect($ingest->store(21,array_replace($knownInput,['sender'=>'different@other-ci.example']))===$known&&$row($known)===$first,'replay never replaces original recognition evidence');
        $q->execute([$known]);$expect($q->fetch(PDO::FETCH_ASSOC)['module_key']==='projecten','replay preserves manual route');
        $svc=new OfficeCrmMailRelationCandidates($db);
        $expect($svc->forMessages([$known],'22',static fn(string $id):bool=>true)===[],'receipt evidence is not exposed outside mailbox ACL');
        $fresh=$svc->forMessages([$known],'21',static fn(string $id):bool=>true)[$known];
        $expect($fresh['status']==='known_supplier'&&$fresh['receipt_checked_at']===$first['crm_receipt_checked_at'],'authorized UI shows original receipt timestamp plus fresh recognition');
        $hidden=$svc->forMessages([$known],'21',static fn(string $id):bool=>false)[$known];
        $expect($hidden['status']==='review'&&!$hidden['may_create']&&$hidden['candidates']===[],'hidden possible relation is not leaked or treated as unknown');
        $db->exec("UPDATE office_crm_relations SET email=NULL WHERE id=11");
        try{
            $fresh=$svc->forMessages([$known],'21',static fn(string $id):bool=>true)[$known];
            $expect($fresh['status']!=='known_supplier'&&$row($known)===$first,'current CRM overrides historical receipt proposal');
        }finally{$db->exec("UPDATE office_crm_relations SET email='orders@ci-supplier.example' WHERE id=11");}
        $beforePending=(int)$db->query("SELECT COUNT(*) FROM office_mail_messages WHERE mailbox_id=21 AND crm_receipt_checked_at IS NOT NULL")->fetchColumn();
        $ingest->reconcileCrmReceipts(21,1);
        $expect((int)$db->query("SELECT COUNT(*) FROM office_mail_messages WHERE mailbox_id=21 AND crm_receipt_checked_at IS NOT NULL")->fetchColumn()===$beforePending+1,'bounded retry processes only one pending original');
        $ingest->reconcileCrmReceipts(21);
        $expect($read($old)['status']==='known_supplier'&&$read($offId)['status']==='known_supplier','existing pending originals recovered without a separate timer');
        $ingest->reconcileCrmReceipts(23);$ingest->reconcileCrmReceipts(24);
        $expect((int)$db->query('SELECT COUNT(*) FROM office_mail_messages WHERE mailbox_id IN (23,24) AND crm_receipt_json IS NOT NULL')->fetchColumn()===0,'personal and inactive mail excluded from background processing');
        $expect($svc->forIngestedMessage(22,$known)===null,'trusted CLI receipt matching cannot cross mailbox identity');
        // Simulate recognition failure after successful mail persistence; later run recovers.
        $db->exec("CREATE TRIGGER fixture_receipt_failure BEFORE UPDATE ON office_mail_messages FOR EACH ROW
            BEGIN IF NEW.crm_receipt_json IS NOT NULL AND OLD.crm_receipt_json IS NULL THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CI receipt failure'; END IF; END");
        try{
            $failed=$ingest->store(21,$input('deferred','orders@ci-supplier.example'));
            $expect($row($failed)['crm_receipt_json']===null&&$ingest->crmReceiptMetrics()['status']==='DEFERRED','recognition failure preserves imported original');
        }finally{$db->exec('DROP TRIGGER fixture_receipt_failure');}
        $retry=$factory();$retry->reconcileCrmReceipts(21);
        $expect($read($failed)['status']==='known_supplier','next import run retries deferred recognition');
        $mailBefore=$count('office_mail_messages');$attachmentsBefore=$count('office_mail_attachments');
        $db->exec("CREATE TRIGGER fixture_receipt_attachment_failure BEFORE INSERT ON office_mail_attachments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='CI attachment failure'");
        try{
            $failedAttachment=false;
            try{$retry->storeWithAttachments(21,$input('rollback','orders@ci-supplier.example'),[
                ['filename'=>'receipt-rollback.txt','content_type'=>'text/plain','bytes'=>'Fictieve rollback']
            ],new OfficePrivateFileStorage($root.'/mail-storage'));}catch(Throwable){$failedAttachment=true;}
            $expect($failedAttachment&&$count('office_mail_messages')===$mailBefore&&$count('office_mail_attachments')===$attachmentsBefore,'failed attachment transaction cannot leave receipt evidence');
        }finally{$db->exec('DROP TRIGGER fixture_receipt_attachment_failure');}
        $expect($snapshot()===$businessBefore,'receipt recognition never creates or modifies CRM, articles, prices, classification decisions or routing moves');
        echo "OFFICE_MAIL_CRM_RECEIPT_MIGRATION=PASS\nOFFICE_MAIL_CRM_RECEIPT_IMPORT=PASS\n";
    }finally{foreach($prior as$key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}}
}
