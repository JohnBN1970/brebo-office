<?php
declare(strict_types=1);

use Brebo\Office\Inzet\OnSiteLocalSpeechClient;
require_once __DIR__.'/../src/Inzet/OnSiteLocalSpeechClient.php';

function check(bool $condition,string $message): void {
    if(!$condition)throw new RuntimeException($message);
}
$calls=0;
$translate=static function(string $text,string $target,string $source)use(&$calls):array{
    $calls++;
    check($text==='okno'&&$target==='nl'&&$source==='pl','translation arguments');
    return ['status'=>'translated','translated_text'=>'raam','human_review_required'=>true];
};
$original='Raam 1200 mm niet monteren';
$identity=OnSiteLocalSpeechClient::translateDetectedTranscript($original,'nl','nl',$translate);
check($calls===0,'same-language transcript must not call a translator');
check($identity['status']==='translated'&&$identity['translated_text']===$original,'same-language transcript is retained exactly');
check($identity['human_review_required']===true,'human review remains mandatory');
$empty=OnSiteLocalSpeechClient::translateDetectedTranscript('   ','nl','nl',$translate);
check($empty['status']==='uncertain'&&$empty['translated_text']===null&&$calls===0,'empty transcript remains uncertain');
$cross=OnSiteLocalSpeechClient::translateDetectedTranscript('okno','pl','nl',$translate);
check($calls===1&&$cross['translated_text']==='raam','cross-language translation still runs');
echo "ONSITE_LOCAL_SPEECH_TRANSLATION=PASS\n";
