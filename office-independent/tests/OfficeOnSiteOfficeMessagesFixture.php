<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteOfficeMessages;
use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficePrivateFileStorage;

/** Called only inside the existing isolated report fixture, after its original assertions. */
function verifyOnSiteOfficeMessages(PDO $db,string $root,OfficePrivateFileStorage $storage,array $tokens,int $photoId,string $reportEvent): void {
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='onsite_project_reports_ci')
        throw new RuntimeException('fixture_database_required');
    require_once $root.'/src/Inzet/OnSiteOfficeMessages.php';
    require_once $root.'/deployment/vps/OfficeOnSiteOfficeMessagesSchema.php';
    $checks=0;
    $check=static function(bool $ok,string $label)use(&$checks):void{
        if(!$ok)throw new RuntimeException('FAIL outbound '.$label);$checks++;
    };
    $reject=static function(callable $fn,string $label)use($check):void{
        try{$fn();}catch(DomainException|InvalidArgumentException $e){$check(true,$label);return;}
        $check(false,$label);
    };
    $check(!OnSiteOfficeMessages::enabled(),'runtime off without separate flags');
    $check(OfficeOnSiteOfficeMessagesSchema::plan($db,$root)['status']==='PENDING','registered migration pending');
    $check((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_onsite_office_messages'")->fetchColumn()===0,'plan no DDL');
    OfficeOnSiteOfficeMessagesSchema::install($db,$root);
    OfficeOnSiteOfficeMessagesSchema::install($db,$root);
    $check(OfficeOnSiteOfficeMessagesSchema::plan($db,$root)['status']==='VERIFIED','migration idempotent and verified');
    $db->exec('UPDATE office_onsite_device_tokens SET revoked_at=NULL WHERE person_id=101');
    $db->exec('INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(10,102)');
    $repo=new OnSiteOfficeMessages($db,$storage);
    $check($repo->forDevice($tokens[101])===[],'historical internal review not published');
    $register=static function(string $bytes,string $name,string $mime,int $project)use($db,$storage):int{
        $tmp=tempnam(sys_get_temp_dir(),'office-outbound-fixture-');
        if(!is_string($tmp))throw new RuntimeException('fixture_temp');
        try {
            file_put_contents($tmp,$bytes);
            $registry=new OfficeDocumentRegistry($db);
            $id=$registry->register($storage->put($tmp),$name,$name,$mime,'outbound_fixture');
            $registry->attachContext($id,'project',(string)$project,'origin');
            return $id;
        }finally{unlink($tmp);}
    };
    $pdf="%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
    $pdfId=$register($pdf,'Fixture.pdf','application/pdf',10);
    $otherId=$register($pdf,'Andere project.pdf','application/pdf',20);
    $samples=str_repeat(chr(0),6400);
    $wave='RIFF'.pack('V',strlen($samples)+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,16000,32000,2,16)
        .'data'.pack('V',strlen($samples)).$samples;
    $audioId=$register($wave,'Fixture.wav','audio/wav',10);
    $flag=getenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED');
    putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED');
    try{
        $id=OnSiteOfficeMessages::newId();
        $check(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$id)===1,'new stable message identifier');
        $reject(fn()=>$repo->send(2,10,$id,'OK',[101],[]),'read-only operator');
        $reject(fn()=>$repo->send(3,10,$id,'OK',[101],[]),'cross project manager');
        $reject(fn()=>$repo->send(4,10,$id,'OK',[101],[]),'inactive operator');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[103],[]),'wrong project employee');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[104],[]),'inactive employee');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[101],[$otherId]),'wrong project document');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[101],[$audioId]),'audio requires separate release');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[102],[],$reportEvent),'reply cannot go to another employee');
        $reject(fn()=>$repo->send(1,10,$id,'',[101],[]),'empty message');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[101,101],[]),'duplicate recipient');
        $reject(fn()=>$repo->send(1,10,$id,'OK',[101],[$pdfId,$pdfId]),'duplicate document');
        $sent=$repo->send(1,10,$id,'OK, controleer de tekening.',[101],[$pdfId,$photoId],$reportEvent);
        $check(!$sent['duplicate']&&$sent['message_id']===$id,'explicit send');
        $check($repo->send(1,10,$id,'OK, controleer de tekening.',[101],[$photoId,$pdfId],$reportEvent)['duplicate'],'same send retry');
        $reject(fn()=>$repo->send(1,10,$id,'Changed',[101],[$pdfId,$photoId],$reportEvent),'changed replay denied');
        $rows=$repo->forDevice($tokens[101]);
        $check(count($rows)===1&&$rows[0]['message_id']===$id&&$rows[0]['reply_event_id']===$reportEvent
            &&$rows[0]['project_id']==='10'&&$rows[0]['received_at']===null&&$rows[0]['read_at']===null,'personal message with no invented receipts');
        $check(count($rows[0]['documents'])===2&&!isset($rows[0]['documents'][0]['storage_key']),'private attachment metadata only');
        $check($repo->forDevice($tokens[102])===[]&&$repo->forDevice($tokens[103])===[],'other recipients excluded');
        $reject(fn()=>$repo->authorizedAttachment($tokens[102],$id,$pdfId),'same-project wrong recipient denied');
        $reject(fn()=>$repo->authorizedAttachment($tokens[103],$id,$pdfId),'cross-project document access denied');
        $reject(fn()=>$repo->authorizedAttachment($tokens[101],$id,$otherId),'unshared document denied');
        $file=$repo->authorizedAttachment($tokens[101],$id,$pdfId);
        $check($file['mime_type']==='application/pdf'&&file_get_contents($file['path'])===$pdf,'exact private PDF');
        $check($repo->authorizedAttachment($tokens[101],$id,$photoId)['mime_type']==='image/jpeg','photo can be opened');
        $reject(fn()=>$repo->acknowledge($tokens[102],[$id],'read'),'wrong receipt identity');
        $repo->acknowledge($tokens[101],[$id],'received');
        $rows=$repo->forDevice($tokens[101]);$received=$rows[0]['received_at'];
        $check($received!==null&&$rows[0]['read_at']===null,'received distinct from read');
        $repo->acknowledge($tokens[101],[$id],'read');
        $read=$repo->forDevice($tokens[101])[0]['read_at'];
        $repo->acknowledge($tokens[101],[$id],'read');
        $rows=$repo->forDevice($tokens[101]);
        $check($read!==null&&$rows[0]['read_at']===$read&&$rows[0]['received_at']===$received,'idempotent read receipt');
        $view=$repo->managementView(1,10);
        $check(count($view['sent'])===1&&$view['sent'][0]['recipients'][0]['read_at']===$read,'manager sees actual read status');
        $reject(fn()=>$repo->managementView(2,10),'manager inbox access');
        $group=OnSiteOfficeMessages::newId();
        $repo->send(1,10,$group,'Teambericht',[101,102],[]);
        $repo->acknowledge($tokens[101],[$group],'read');
        $check(count($repo->forDevice($tokens[102]))===1&&$repo->forDevice($tokens[102])[0]['read_at']===null,'separate group receipts');
        $registry=new OfficeDocumentRegistry($db);
        $registry->attachContext($pdfId,'project','20','supporting');
        $reject(fn()=>$repo->authorizedAttachment($tokens[101],$id,$pdfId),'additional context revokes download');
        $check(count(array_values(array_filter($repo->forDevice($tokens[101]),fn($m)=>$m['message_id']===$id))[0]['documents'])===1,'revoked metadata hidden');
        putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED=enabled');
        $audioMessage=OnSiteOfficeMessages::newId();
        $repo->send(1,10,$audioMessage,'',[101],[$audioId]);
        $file=$repo->authorizedAttachment($tokens[101],$audioMessage,$audioId);
        $check($file['mime_type']==='audio/wav'&&file_get_contents($file['path'])===$wave,'explicitly enabled private WAV');
        putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED');
        $reject(fn()=>$repo->authorizedAttachment($tokens[101],$audioMessage,$audioId),'audio gate rechecked on download');
        $db->exec('DELETE FROM office_inzet_project_team WHERE project_id=10 AND person_id=102');
        $check($repo->forDevice($tokens[102])===[],'removed assignment removes visibility');
        $reject(fn()=>$repo->acknowledge($tokens[102],[$group],'read'),'removed assignment cannot acknowledge');
        $db->exec('UPDATE office_onsite_device_tokens SET revoked_at=UTC_TIMESTAMP() WHERE person_id=101');
        $reject(fn()=>$repo->forDevice($tokens[101]),'revoked device denied');
        $reject(fn()=>$repo->authorizedAttachment($tokens[101],$id,$photoId),'revoked device document denied');
        $check((int)$db->query('SELECT COUNT(*) FROM office_onsite_office_messages')->fetchColumn()===3,'no duplicate or failed send persisted');
        echo "ONSITE_OFFICE_MESSAGES_MARIADB_PASS checks=".$checks."\n";
    }finally{
        if($flag===false)putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED');
        else putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED='.$flag);
    }
}
