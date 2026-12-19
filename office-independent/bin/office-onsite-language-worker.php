<?php
declare(strict_types=1);

use Brebo\Office\Inzet\{OnSiteProjectReportRuntime,OnSiteOfficeMessages,OnSiteAutomaticLanguage,OnSiteEmployeeLanguageClient,OnSiteLanguageVoiceBridge,OnSiteLocalSpeechClient,OnSiteLocalTranslationClient};

if(PHP_SAPI!=='cli'||($argv[1]??'')!=='OFFICE-TEST'||count($argv)>3
    ||(count($argv)===3&&$argv[2]!=='--check')||!function_exists('posix_geteuid')||posix_geteuid()===0){
    fwrite(STDERR,"ONSITE_LANGUAGE_WORKER_TEST_NONROOT_REQUIRED\n");exit(1);
}
require_once __DIR__.'/../src/Inzet/OnSiteProjectReportRuntime.php';
require_once __DIR__.'/../src/Inzet/OnSiteOfficeMessages.php';
require_once __DIR__.'/../src/Inzet/OnSiteAutomaticLanguage.php';
require_once __DIR__.'/../src/Inzet/OnSiteLanguageVoiceBridge.php';
require_once __DIR__.'/../src/Inzet/OnSiteLocalSpeechClient.php';
require_once __DIR__.'/../src/Inzet/OnSiteLocalTranslationClient.php';
require_once __DIR__.'/../deployment/vps/OfficeOnSiteAutomaticLanguageSchema.php';
try{
    if(!OnSiteAutomaticLanguage::enabled()
        ||getenv('OFFICE_PUBLIC_HOST')!=='office-test.brebobv.nl'
        ||(OnSiteLocalSpeechClient::enabled()&&OnSiteLocalSpeechClient::readiness()!=='configured')
        ||(OnSiteLocalTranslationClient::enabled()!==true&&getenv('OFFICE_TEST_ONSITE_LOCAL_TRANSLATION_ENABLED')==='enabled'))
        throw new RuntimeException('worker_not_enabled');
    $dsn=getenv('OFFICE_INTAKE_PDO_DSN');$user=getenv('OFFICE_INTAKE_DB_USER');$pass=getenv('OFFICE_INTAKE_DB_PASSWORD');
    if(!is_string($dsn)||!preg_match('/^mysql:host=(?:localhost|127\.0\.0\.1);(?:port=3306;)?dbname=brebo_office_test;charset=utf8mb4$/D',$dsn)
        ||$user!=='brebo_office_test'||!is_string($pass)||$pass==='')throw new RuntimeException('test_config_required');
    $db=new PDO($dsn,$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($db->query('SELECT DATABASE()')->fetchColumn()!=='brebo_office_test')throw new RuntimeException('test_db_required');
    $db->exec("SET time_zone='+00:00'");
    if(OfficeOnSiteAutomaticLanguageSchema::plan($db,realpath(dirname(__DIR__)))['status']!=='VERIFIED')throw new RuntimeException('schema_not_verified');
    $bridge=new OnSiteLanguageVoiceBridge();
    $bridge->check();
    if(($argv[2]??'')==='--check'){echo "ONSITE_LANGUAGE_WORKER_PREFLIGHT=PASS\n";exit(0);}
    $localSpeech=new OnSiteLocalSpeechClient();
    $localTranslation=new OnSiteLocalTranslationClient();
    $provider=static function(string $kind,string $value,string $target,?string $hint=null)use($localSpeech,$localTranslation):array{
        if(!OnSiteLocalTranslationClient::enabled()){
            return [
                'status'=>'uncertain','source_text'=>$kind==='text'?$value:null,
                'detected_languages'=>[],'target_language'=>$target,'translated_text'=>null,
                'human_review_required'=>true,'review_reasons'=>['local_translation_not_ready'],
            ];
        }
        if($kind==='text'){
            return $localTranslation->translate($value,$target,null)+['detected_languages'=>[],'human_review_required'=>true,'source_text'=>$value,'target_language'=>$target];
        }
        if($kind==='speech'){
            if(!OnSiteLocalSpeechClient::enabled()){
                return [
                    'status'=>'uncertain','source_text'=>null,'detected_languages'=>[],
                    'target_language'=>$target,'translated_text'=>null,
                    'human_review_required'=>true,'review_reasons'=>['local_speech_not_ready'],
                ];
            }
            $transcription=$localSpeech->transcribe($value);
            $detected=$transcription['detected_languages'][0]??null;
            if(($transcription['status']??null)!=='transcribed'||!is_string($transcription['source_text']??null)
                ||!is_string($detected)||!in_array($detected,['nl','pl','uk','cs','ro','tr','en'],true)){
                return [
                    'status'=>'uncertain','source_text'=>$transcription['source_text']??null,
                    'detected_languages'=>$transcription['detected_languages']??[],
                    'target_language'=>$target,'translated_text'=>null,'human_review_required'=>true,
                    'review_reasons'=>array_values(array_unique(array_merge(
                        $transcription['review_reasons']??[],['local_speech_uncertain']
                    ))),
                ];
            }
            $translated=OnSiteLocalSpeechClient::translateDetectedTranscript(
                $transcription['source_text'],$detected,$target,[$localTranslation,'translate']);
            return [
                'status'=>$translated['status']??'uncertain',
                'source_text'=>$transcription['source_text'],
                'detected_languages'=>[$detected],
                'target_language'=>$target,
                'translated_text'=>$translated['translated_text']??null,
                'human_review_required'=>true,
                'review_reasons'=>array_values(array_unique(array_merge(
                    $transcription['review_reasons']??[],
                    $translated['review_reasons']??[]
                ))),
            ];
        }
        return [
            'status'=>'unsupported','source_text'=>null,'detected_languages'=>[],
            'target_language'=>$target,'translated_text'=>null,'human_review_required'=>true,
            'review_reasons'=>['unsupported_job_kind'],
        ];
    };
    $counts=(new OnSiteAutomaticLanguage($db))->work(null,$provider,
        3,static fn(int $id,string $owner):?string=>$bridge->read($id,$owner));
    foreach($counts as $key=>$count)echo 'ONSITE_LANGUAGE_'.strtoupper($key).'='.$count.PHP_EOL;
    exit($counts['failed']>0?2:0);
}catch(Throwable){fwrite(STDERR,"ONSITE_LANGUAGE_WORKER_UNAVAILABLE\n");exit(1);}
