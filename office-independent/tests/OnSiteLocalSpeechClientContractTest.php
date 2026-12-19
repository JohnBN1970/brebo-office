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
if($result['status']!=='translated')throw new RuntimeException('translated_status');
if($result['source_text']!==$transcription['source_text'])throw new RuntimeException('source_preserved');
if($result['translated_text']!==$translation['translated_text'])throw new RuntimeException('translation_preserved');
if($result['detected_languages']!==['pl'])throw new RuntimeException('language_preserved');
if($result['human_review_required']!==true)throw new RuntimeException('review_required');

$uncertain=$transcription;
$uncertain['status']='uncertain';
$uncertainResult=OnSiteLocalSpeechClient::translatedResult($uncertain,$translation,'nl');
if($uncertainResult['status']!=='uncertain')throw new RuntimeException('uncertain_status');
if($uncertainResult['translated_text']!==null)throw new RuntimeException('uncertain_translation_hidden');

$mismatch=$translation;
$mismatch['source_text']='Different source';
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($transcription,$mismatch,'nl');}
catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('expected_rejection');

$invalidStatus=$transcription;
$invalidStatus['status']='transcribed_with_review_reasons';
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($invalidStatus,$translation,'nl');}
catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('invalid_transcription_status_rejected');

$invalidLanguages=$transcription;
$invalidLanguages['detected_languages']=['source'=>'pl'];
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($invalidLanguages,$translation,'nl');}
catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('invalid_detected_languages_rejected');

$emptyLanguages=$transcription;
$emptyLanguages['detected_languages']=[];
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($emptyLanguages,$translation,'nl');}
catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('empty_detected_languages_rejected');

$wrongTarget=$translation;
$wrongTarget['target_language']='pl';
$rejected=false;
try{OnSiteLocalSpeechClient::translatedResult($transcription,$wrongTarget,'nl');}
catch(RuntimeException){$rejected=true;}
if(!$rejected)throw new RuntimeException('expected_rejection');

echo "ONSITE_LOCAL_SPEECH_CLIENT_CONTRACT=PASS\n";
