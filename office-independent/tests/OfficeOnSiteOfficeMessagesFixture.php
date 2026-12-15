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
        verifyOnSiteAutomaticLanguage($db,$root,$storage,$tokens);
    }finally{
        if($flag===false)putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED');
        else putenv('OFFICE_TEST_ONSITE_OFFICE_MESSAGE_AUDIO_ENABLED='.$flag);
    }
}


/** Real isolated MariaDB projection/receipt/ACL tests with a synthetic provider, never external employee content. */
function verifyOnSiteAutomaticLanguage(PDO $db,string $root,OfficePrivateFileStorage $storage,array $tokens): void {
    require_once $root.'/src/Inzet/OnSiteAutomaticLanguage.php';
    require_once $root.'/src/Inzet/OnSiteLanguageVoiceBridge.php';
    require_once $root.'/deployment/vps/OfficeOnSiteAutomaticLanguageSchema.php';
    $autoClass=\Brebo\Office\Inzet\OnSiteAutomaticLanguage::class;
    $reports=new \Brebo\Office\Inzet\OnSiteProjectReports($db,$storage);
    $messages=new OnSiteOfficeMessages($db,$storage);
    $auto=new $autoClass($db);
    $checks=0;
    $check=static function(bool $ok,string $label)use(&$checks):void{
        if(!$ok)throw new RuntimeException('FAIL automatic language '.$label);$checks++;
    };
    $check(OfficeOnSiteAutomaticLanguageSchema::plan($db,$root)['status']==='PENDING','registered additive migration pending');
    OfficeOnSiteAutomaticLanguageSchema::install($db,$root);
    OfficeOnSiteAutomaticLanguageSchema::install($db,$root);
    $check(OfficeOnSiteAutomaticLanguageSchema::plan($db,$root)['status']==='VERIFIED','migration idempotent');
    $flags=['OFFICE_BASE_PATH'=>'/office-test',
        'OFFICE_ONSITE_SCHEMA_VERIFIED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_WORKPACKAGES_SCHEMA_VERIFIED'=>'enabled','OFFICE_TEST_ONSITE_REPORTS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_REPORTS_ENABLED'=>'enabled','OFFICE_TEST_ONSITE_OFFICE_MESSAGES_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_OFFICE_MESSAGES_ENABLED'=>'enabled','OFFICE_TEST_PERSONNEL_DETAILS_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_LANGUAGE_ENABLED'=>'enabled','OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_ENABLED'=>'enabled','OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED'=>'enabled'];
    $previous=[];
    $scopeKey=\Brebo\Office\Inzet\OnSiteEmployeeLanguageClient::SYNTHETIC_SCOPE;
    $previous[$scopeKey]=getenv($scopeKey);putenv($scopeKey);
    foreach($flags as $key=>$value){$previous[$key]=getenv($key);putenv($key.'='.$value);}
    try{
        $db->exec('UPDATE office_onsite_device_tokens SET revoked_at=NULL WHERE person_id=101');
        $db->exec('INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(10,102)');
        $db->exec("UPDATE office_inzet_personnel_details SET preferred_language='pl' WHERE person_id=101");
        $db->exec("INSERT INTO office_inzet_personnel_details(person_id,preferred_language) VALUES(102,'en') ON DUPLICATE KEY UPDATE preferred_language='en'");
        $check($autoClass::enabled(),'all policy gates present');
        putenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED');
        $off=OnSiteOfficeMessages::newId();
        $check(!$messages->send(1,10,$off,'Origineel zonder automatische vrijgave',[101],[])['duplicate'],'delivery while policy off');
        $check((int)$db->query('SELECT COUNT(*) FROM office_onsite_language_jobs')->fetchColumn()===0,'no automatic processing or backfill when policy absent');
        putenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED=enabled');

        $id=OnSiteOfficeMessages::newId();
        $messages->send(1,10,$id,'Maat 1200 mm',[101,102],[]);
        $check($messages->send(1,10,$id,'Maat 1200 mm',[102,101],[])['duplicate'],'original send retry remains idempotent');
        $check((int)$db->query('SELECT COUNT(*) FROM office_onsite_language_jobs')->fetchColumn()===2,'one job per recipient language, no backfill or duplicate');
        $find=static fn(array $rows,string $id):array=>array_column($rows,null,'message_id')[$id];
        $a=$find($messages->forDevice($tokens[101]),$id);
        $check($a['body']==='Maat 1200 mm'&&$a['automatic_translation']===['status'=>'pending','language'=>'pl','text'=>null],'original arrives immediately while translation pending');
        $messages->acknowledge($tokens[101],[$id],'read');
        $check($find($messages->forDevice($tokens[101]),$id)['read_at']!==null,'read receipt independent of translation');
        $check($auto->forMessage($id,'103')===null,'no projection for unassigned nonrecipient');

        $event=OnSiteOfficeMessages::newId();
        $samples=str_repeat(chr(0),6400);
        $wave='RIFF'.pack('V',strlen($samples)+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,16000,32000,2,16)
            .'data'.pack('V',strlen($samples)).$samples;
        $input=['contract'=>'onsite-project-report-v1','event_id'=>$event,'project_id'=>'10','wbs_node_id'=>null,
            'release_revision'=>null,'kind'=>'progress','source_language'=>null,'original_text'=>'I need 10 tubes',
            'material_request'=>null,'photos'=>[],'voice'=>base64_encode($wave)];
        $check(!$reports->submit($tokens[101],$input)['duplicate'],'report with text and original WAV delivered before AI');
        $check($reports->submit($tokens[101],$input)['duplicate'],'report retry no duplicate processing');
        $check((int)$db->query('SELECT COUNT(*) FROM office_onsite_language_jobs')->fetchColumn()===4,'two independent report projections');
        // Exercise the runtime's separate reader connection, not direct storage
        // access from the worker. Requests are bound to an active DB lock and job.
        $readerDb=new PDO((string)getenv('OFFICE_ONSITE_REPORT_TEST_DSN'),
            (string)getenv('OFFICE_ONSITE_REPORT_TEST_USER'),(string)getenv('OFFICE_ONSITE_REPORT_TEST_PASSWORD'),
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
        $readerDb->exec("SET time_zone='+00:00'");
        $readerAuto=new $autoClass($readerDb);
        $readerReports=new \Brebo\Office\Inzet\OnSiteProjectReports($readerDb,$storage);
        $voiceJob=(int)$db->query("SELECT id FROM office_onsite_language_jobs WHERE kind='report_voice'")->fetchColumn();
        $textJob=(int)$db->query("SELECT id FROM office_onsite_language_jobs WHERE kind='report_text'")->fetchColumn();
        $owner=(string)$db->query('SELECT CONNECTION_ID()')->fetchColumn();
        $check($readerAuto->voiceForWorker($voiceJob,$owner,$readerReports)===null,'no WAV read outside worker lock');
        $bridgeClass=\Brebo\Office\Inzet\OnSiteLanguageVoiceBridge::class;
        $oldSecret=getenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET');
        try{
            $secret=hash('sha256','synthetic voice bridge key');
            putenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET='.$secret);
            $body=json_encode(['contract'=>$bridgeClass::CONTRACT,'action'=>'read',
                'job_id'=>(string)$voiceJob,'lock_owner'=>$owner],JSON_THROW_ON_ERROR);
            $now=time();$timestamp=(string)$now;
            $server=['REMOTE_ADDR'=>'127.0.0.1','HTTP_HOST'=>'office-test.brebobv.nl','HTTPS'=>'on',
                'REQUEST_METHOD'=>'POST','REQUEST_URI'=>$bridgeClass::PATH,
                'HTTP_X_BREBO_VOICE_TIMESTAMP'=>$timestamp,
                'HTTP_X_BREBO_VOICE_SIGNATURE'=>hash_hmac('sha256',implode("\n",['POST',$bridgeClass::PATH,
                    hash('sha256',$body),$timestamp]),$secret)];
            $check($bridgeClass::authenticated($body,$server,$now),'valid dedicated loopback signature');
            $check($bridgeClass::input($body)['job_id']===(string)$voiceJob,'strict job contract');
            $check(!$bridgeClass::authenticated($body.' ',$server,$now),'tampered body denied');
            $check(!$bridgeClass::authenticated($body,array_replace($server,['REMOTE_ADDR'=>'192.0.2.1','HTTP_X_FORWARDED_FOR'=>'127.0.0.1']),$now),'forwarded address cannot grant access');
            $check(!$bridgeClass::authenticated($body,array_replace($server,['HTTP_HOST'=>'office.brebobv.nl']),$now),'production host denied');
            $check(!$bridgeClass::authenticated($body,$server,$now+31),'expired signature denied');
            $bad=false;try{$bridgeClass::input(json_encode(['contract'=>$bridgeClass::CONTRACT,'action'=>'read',
                'job_id'=>(string)$voiceJob,'lock_owner'=>$owner,'path'=>'originals/anything']));}catch(Throwable){$bad=true;}
            $check($bad,'arbitrary path not accepted');
            putenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET');
            $check(!$bridgeClass::authenticated($body,$server,$now),'missing local secret fails closed');
        }finally{if($oldSecret===false)putenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET');
            else putenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET='.$oldSecret);}
        $readCalls=0;
        $reader=static function(int $id,string $lease)use($check,$readerAuto,$readerReports,$owner,$textJob,$wave,$db,$storage,&$readCalls):?string{
            $check($lease===$owner,'exact worker connection lease');
            $check($readerAuto->voiceForWorker($id,(string)((int)$owner+1),$readerReports)===null,'wrong connection lease denied');
            $check($readerAuto->voiceForWorker($textJob,$owner,$readerReports)===null,'nonvoice job denied');
            if($readCalls===0){
                $db->exec('UPDATE office_inzet_people SET active=0 WHERE id=101');
                try{$check($readerAuto->voiceForWorker($id,$lease,$readerReports)===null,'inactive employee denies WAV even under active lock');}
                finally{$db->exec('UPDATE office_inzet_people SET active=1 WHERE id=101');}
                $tmp=tempnam(sys_get_temp_dir(),'onsite-unrelated-');
                if($tmp===false)throw new RuntimeException('fixture_temp_failed');
                try{
                    file_put_contents($tmp,'Unrelated private document');
                    $storage->put($tmp);
                }finally{unlink($tmp);}
            }
            $audio=$readerAuto->voiceForWorker($id,$lease,$readerReports);
            $check($audio===base64_encode($wave),'exact authorized immutable WAV after ordinary private upload');
            $readCalls++;
            return $audio;
        };
        $calls=[];
        $provider=static function(string $kind,string $value,string $target)use(&$calls):array{
            $calls[]=[$kind,$target];
            $original=$kind==='speech'?'I need 10 tubes':$value;
            $translation=match($target){'pl'=>'Wymiar 1200 mm','en'=>'Size 1200 mm',default=>'Ik heb 10 kokers nodig'};
            return ['status'=>'translated','target_language'=>$target,'detected_languages'=>[$target==='nl'?'en':'nl'],
                'source_text'=>$original,'translated_text'=>$translation,'human_review_required'=>true];
        };
        $check($auto->work(null,$provider,3,$reader)['processed']===3&&$auto->work(null,$provider,3,$reader)['processed']===1,'bounded separate worker processes all four synthetic jobs');
        $check($readCalls===2,'bridge reads before and after provider');
        $check($readerAuto->voiceForWorker($voiceJob,$owner,$readerReports)===null,'completed WAV no longer readable via bridge');
        $check(count($calls)===4&&in_array(['speech','nl'],$calls,true),'speech is processed from original attachment once');
        $a=$find($messages->forDevice($tokens[101]),$id);$b=$find($messages->forDevice($tokens[102]),$id);
        $check($a['body']==='Maat 1200 mm'&&$a['automatic_translation']['text']==='Wymiar 1200 mm'&&$a['read_at']!==null,'Polish preference and original/receipt retained');
        $check($b['automatic_translation']['language']==='en'&&$b['automatic_translation']['text']==='Size 1200 mm'&&$b['read_at']===null,'English recipient receives independent projection and receipt');
        $r=array_column($reports->forManager(1,10),null,'event_id')[$event];
        $projections=array_column($r['automatic_language'],null,'kind');
        $check($r['original_text']==='I need 10 tubes'&&count($r['voice'])===1
            &&$projections['report_voice']['transcript']==='I need 10 tubes'
            &&$projections['report_voice']['translated_text']==='Ik heb 10 kokers nodig','original report and separate transcript/translation retained');
        $check(!isset(array_column($reports->forManager(3,20),null,'event_id')[$event]),'cross-project report projection excluded');

        $failure=OnSiteOfficeMessages::newId();
        $messages->send(1,10,$failure,'Provider unavailable fixture',[101],[]);
        $failing=static function():never{throw new RuntimeException('synthetic unavailable');};
        for($i=0;$i<3;$i++){
            $q=$db->prepare('UPDATE office_onsite_language_jobs SET next_attempt_at=UTC_TIMESTAMP() WHERE office_message_id=?');
            $q->execute([$failure]);$auto->work($reports,$failing);
        }
        $a=$find($messages->forDevice($tokens[101]),$failure);
        $check($a['body']==='Provider unavailable fixture'&&$a['automatic_translation']['status']==='failed','bounded retry failure delivers original');
        $messages->acknowledge($tokens[101],[$failure],'read');
        $check($find($messages->forDevice($tokens[101]),$failure)['read_at']!==null,'failed translation does not block read');

        $revoked=OnSiteOfficeMessages::newId();$messages->send(1,10,$revoked,'Revoked fixture',[102],[]);
        $db->exec('DELETE FROM office_inzet_project_team WHERE project_id=10 AND person_id=102');
        $before=count($calls);
        $check($auto->work($reports,$provider)['denied']===1&&count($calls)===$before,'removed recipient denies provider call');
        $check($auto->forMessage($revoked,'102')===null,'removed recipient denies projection');
        putenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED');
        $check(!isset($find($messages->forDevice($tokens[101]),$id)['automatic_translation']),'policy withdrawal hides projection without altering original');
        // Synthetic acceptance must never enable general employee processing.
        $clientClass=\Brebo\Office\Inzet\OnSiteEmployeeLanguageClient::class;
        putenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED=enabled');
        $outside=OnSiteOfficeMessages::newId();
        $messages->send(3,20,$outside,'Outside acceptance scope fixture',[103],[]);
        $q=$db->prepare('SELECT status,attempts FROM office_onsite_language_jobs WHERE office_message_id=?');
        $q->execute([$outside]);$outsideBefore=$q->fetch(PDO::FETCH_ASSOC);
        $check($outsideBefore!==false&&$outsideBefore['status']==='pending','existing outside job is pending');
        $policyFlags=['OFFICE_TEST_ONSITE_LANGUAGE_ENABLED','OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED',
            'OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_ENABLED','OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED'];
        foreach($policyFlags as $flag)putenv($flag.'=disabled');
        putenv($scopeKey.'=10:101');
        $check($autoClass::enabled()&&!$clientClass::enabled(),'synthetic automatic scope leaves manual provider disabled');
        $check($clientClass::readiness()==='disabled','manual readiness remains disabled');
        putenv($scopeKey.'=10:101,101');
        $check(!$autoClass::enabled()&&!$clientClass::enabled(),'duplicate synthetic IDs fail closed');
        putenv($scopeKey.'=10:101 OR 1=1');
        $check(!$autoClass::enabled(),'malformed scope fails closed');
        putenv($scopeKey.'=10:101');
        putenv('OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED=enabled');
        $check(!$autoClass::enabled(),'synthetic and real flags cannot be combined');
        putenv('OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED=disabled');
        $db->exec('INSERT INTO office_inzet_project_team(project_id,person_id) VALUES(10,102)');
        $mixed=OnSiteOfficeMessages::newId();
        $messages->send(1,10,$mixed,'Mixed recipient fixture',[101,102],[]);
        $other=OnSiteOfficeMessages::newId();
        $messages->send(3,20,$other,'Outside project fixture',[103],[]);
        $q->execute([$mixed]);$check($q->fetch()===false,'mixed recipients never queued');
        $q->execute([$other]);$check($q->fetch()===false,'other project never queued');
        $outEvent=OnSiteOfficeMessages::newId();
        $reports->submit($tokens[103],array_replace($input,['event_id'=>$outEvent,'project_id'=>'20']));
        $eventJobs=$db->prepare('SELECT COUNT(*) FROM office_onsite_language_jobs WHERE report_event_id=?');
        $eventJobs->execute([$outEvent]);$check((int)$eventJobs->fetchColumn()===0,'other project voice and text never queued');
        $allowed=OnSiteOfficeMessages::newId();
        $messages->send(1,10,$allowed,'Maat 1200 mm',[101],[]);
        $fixtureEvent=OnSiteOfficeMessages::newId();
        $reports->submit($tokens[101],array_replace($input,['event_id'=>$fixtureEvent]));
        $eventJobs->execute([$fixtureEvent]);$check((int)$eventJobs->fetchColumn()===2,'explicit synthetic report queued');
        $before=count($calls);
        $scopedReader=static fn(int $id,string $lease):?string=>$readerAuto->voiceForWorker($id,$lease,$readerReports);
        $check($auto->work(null,$provider,3,$scopedReader)['processed']===3&&count($calls)===$before+3,
            'only explicit synthetic message, text and WAV reach provider');
        $q->execute([$outside]);$check($q->fetch(PDO::FETCH_ASSOC)===$outsideBefore,'existing outside queue untouched');
        $check($auto->forMessage($outside,'103')===null&&$auto->forReport($outEvent)===[],'outside projections not exposed');
        $check($find($messages->forDevice($tokens[101]),$allowed)['automatic_translation']['status']==='translated'
            &&count($auto->forReport($fixtureEvent))===2,'synthetic projections visible through native receipt and Office report');
        putenv($scopeKey);
        $check(!$autoClass::enabled()&&!$clientClass::enabled(),'removing synthetic scope restores disabled policy');
        echo "ONSITE_AUTOMATIC_LANGUAGE_MARIADB_PASS checks=".$checks."\n";
    }finally{
        foreach($previous as $key=>$value){if($value===false)putenv($key);else putenv($key.'='.$value);}
    }
}
