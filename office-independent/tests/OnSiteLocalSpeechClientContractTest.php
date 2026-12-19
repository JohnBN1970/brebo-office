<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteLocalSpeechClient;

require_once __DIR__.'/../src/Inzet/OnSiteEmployeeLanguageClient.php';
require_once __DIR__.'/../src/Inzet/OnSiteLocalSpeechClient.php';

$transcription=[
    'status'=>'transcribed','source_text'=>'Dwa okna bez wymiarów.',
    'detected_languages'=>['pl'],'human_review_required'=>true,
];
$translation=[
    'status'=>'translated','source_text'=>'Dwa okna bez wymiarów.',
    'translated_text'=>'Twee ramen zonder afmetingen.',
    'target_language'=>'nl','human_review_required'=>true,
];
$result=OnSiteLocalSpeechClient::translatedResult($transcription,$translation,'nl');
assert($result['status']==='translated');
assert($result['source_text']===$transcription['source_text']);
assert($result['translated_text']===$translation['translated_text']);
assert($result['detected_languages']===['pl']);
assert($result['human_review_required']===true);

$uncertain=$transcription;
$uncertain['status']='uncertain';
$uncertainResult=OnSiteLocalSpeechClient::translatedResult($uncertain,$translation,'nl');
assert($uncertainResult['status']==='uncertain');
assert($uncertainResult['translated_text']===null);

$mismatch=$translation;
$mismatch['source_text']='Different source';
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($transcription,$mismatch,'nl');}
catch(RuntimeException){$rejected=true;}
assert($rejected);

$wrongTarget=$translation;
$wrongTarget['target_language']='pl';
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($transcription,$wrongTarget,'nl');}
catch(RuntimeException){$rejected=true;}
assert($rejected);

echo "ONSITE_LOCAL_SPEECH_CLIENT_CONTRACT=PASS\n";
