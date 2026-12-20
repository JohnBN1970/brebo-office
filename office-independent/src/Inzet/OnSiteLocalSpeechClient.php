<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;
use InvalidArgumentException;

/** HMAC-authenticated PHP-to-local-Whisper transport over a private Unix socket. */
final class OnSiteLocalSpeechClient
{
    private const PATH='/v1/transcribe';
    private const SOCKET='/run/brebo-office-test-onsite-speech/engine.sock';
    private const MAX_RESPONSE=65536;

    public static function enabled(): bool {
        return OnSiteEmployeeLanguageClient::automaticEnabled()
            && getenv('OFFICE_TEST_ONSITE_LOCAL_SPEECH_ENABLED')==='enabled';
    }

    /** Local socket readiness only; never runs inference or exposes credentials. */
    public static function readiness(): string {
        if(!self::enabled())return 'disabled';
        $secret=getenv('OFFICE_TEST_ONSITE_LOCAL_SPEECH_HMAC_SECRET');
        if(!function_exists('curl_init')||!defined('CURLOPT_UNIX_SOCKET_PATH')
            ||!is_string($secret)||!preg_match('/^[a-f0-9]{64}$/D',$secret))return 'transport_not_configured';
        return file_exists(self::SOCKET)&&@filetype(self::SOCKET)==='socket'&&is_writable(self::SOCKET)?'configured':'socket_unavailable';
    }

    /** Returns only a transcript proposal; measurements and model disagreements remain uncertain. */
    public function transcribe(string $encoded): array {
        if(!self::enabled())throw new RuntimeException('local_speech_disabled');
        $secret=(string)getenv('OFFICE_TEST_ONSITE_LOCAL_SPEECH_HMAC_SECRET');
        if(!function_exists('curl_init')||!defined('CURLOPT_UNIX_SOCKET_PATH')
            ||!preg_match('/^[a-f0-9]{64}$/D',$secret))
            throw new RuntimeException('local_speech_transport_not_configured');
        $encoded=OnSiteEmployeeLanguageClient::wave($encoded);
        $body=json_encode(['contract'=>'onsite-local-speech-v1','audio_base64'=>$encoded],
            JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(strlen($body)>1300000)throw new InvalidArgumentException('local_speech_request_too_large');

        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
        $requestId=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
        $timestamp=(string)time();
        $canonical=implode("\n",['POST',self::PATH,hash('sha256',$body),$timestamp,$requestId]);
        $signature=hash_hmac('sha256',$canonical,hex2bin($secret));

        $curl=curl_init('http://localhost'.self::PATH);
        if($curl===false)throw new RuntimeException('local_speech_unavailable');
        $response='';
        try{
            curl_setopt_array($curl,[
                CURLOPT_UNIX_SOCKET_PATH=>self::SOCKET,
                CURLOPT_PROXY=>'',
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTP,
                CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_MAXREDIRS=>0,
                CURLOPT_CONNECTTIMEOUT=>3,
                CURLOPT_TIMEOUT=>90,
                CURLOPT_POST=>true,
                CURLOPT_POSTFIELDS=>$body,
                CURLOPT_HTTPHEADER=>[
                    'Content-Type: application/json','Accept: application/json',
                    'X-BREBO-Request-Id: '.$requestId,
                    'X-BREBO-Timestamp: '.$timestamp,
                    'X-BREBO-Signature: '.$signature,
                ],
                CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response):int{
                    if(strlen($response)+strlen($chunk)>self::MAX_RESPONSE)return 0;
                    $response.=$chunk;return strlen($chunk);
                },
            ]);
            $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        }finally{curl_close($curl);}
        if($ok===false||$status!==200){
            $reason=$ok===false?'transport':match($status){
                401=>'authentication',409=>'replay',413,422=>'contract',
                429=>'local_queue_full',503=>'local_inference_unavailable',
                default=>'unexpected_status',
            };
            error_log('OnSite local speech: '.$reason);
            throw new RuntimeException('local_speech_unavailable');
        }

        try{$result=json_decode($response,true,16,JSON_THROW_ON_ERROR);}
        catch(\Throwable){throw new RuntimeException('local_speech_invalid_response');}
        if(!is_array($result)||($result['contract']??null)!=='onsite-local-speech-v1'
            ||($result['request_id']??null)!==$requestId
            ||!in_array($result['status']??null,['transcribed','uncertain'],true)
            ||!is_string($result['transcript']??null)||strlen($result['transcript'])>4000
            ||preg_match('//u',$result['transcript'])!==1
            ||!is_string($result['detected_language']??null)
            ||!in_array($result['detected_language'],['nl','pl','uk','cs','ro','tr','en','und'],true)
            ||!is_numeric($result['language_probability']??null)
            ||(float)$result['language_probability']<0||(float)$result['language_probability']>1
            ||!is_bool($result['review_required']??null)
            ||!is_bool($result['second_read']??null)
            ||!is_array($result['review_reasons']??null)||!array_is_list($result['review_reasons'])
            ||count($result['review_reasons'])>8
            ||array_diff($result['review_reasons'],['empty_transcript','numeric_content','construction_or_measurement_term','unsupported_language','model_language_disagreement','model_transcript_disagreement','second_model_low_language_confidence','second_model_unavailable'])
            ||($result['status']==='uncertain'&&!$result['review_required'])
            ||($result['status']==='transcribed'&&($result['review_required']||count($result['review_reasons'])>0)))
            throw new RuntimeException('local_speech_invalid_response');

        return [
            'status'=>$result['status'],
            'source_text'=>$result['transcript'],
            'detected_languages'=>[$result['detected_language']],
            'language_probability'=>(float)$result['language_probability'],
            'target_language'=>'nl',
            'human_review_required'=>true,
            'review_reasons'=>array_values(array_filter($result['review_reasons'],'is_string')),
            'second_read'=>$result['second_read']??false,
        ];
    }

    /** A validated transcript in the requested language does not need translation. */
    public static function translateDetectedTranscript(string $text,string $detected,string $target,callable $translate): array {
        if($detected!==OnSiteLocalTranslationClient::modelLanguage($target))return $translate($text,$target,$detected);
        $hasText=trim($text)!=='';
        return [
            'status'=>$hasText?'translated':'uncertain',
            'source_text'=>$text,'target_language'=>$target,
            'translated_text'=>$hasText?$text:null,
            'human_review_required'=>true,
            'review_reasons'=>$hasText?[]:['empty_transcript'],
        ];
    }

    /** Merge local transcription with the existing text-translation contract. */
    public static function translatedResult(array $transcription,array $translation,string $target): array {
        if(!in_array($target,['nl','pl','uk','cs','ro','tr','en'],true)
            ||!in_array($transcription['status']??null,['transcribed','uncertain'],true)
            ||($transcription['human_review_required']??null)!==true
            ||!is_string($transcription['source_text']??null)
            ||!is_array($transcription['detected_languages']??null)
            ||!array_is_list($transcription['detected_languages'])
            ||count($transcription['detected_languages'])<1
            ||count($transcription['detected_languages'])>32
            ||array_filter($transcription['detected_languages'],static fn($tag)=>!is_string($tag)||!in_array($tag,['nl','pl','uk','cs','ro','tr','en','und'],true))
            ||($translation['human_review_required']??null)!==true
            ||($translation['source_text']??null)!==$transcription['source_text']
            ||!in_array($translation['status']??null,['translated','uncertain','unsupported'],true)
            ||(($translation['status']??null)==='translated'&&!is_string($translation['translated_text']??null))
            ||strcasecmp((string)($translation['target_language']??''),$target)!==0)
            throw new RuntimeException('local_speech_translation_contract_invalid');
        $status=$transcription['status']==='uncertain'?'uncertain':$translation['status'];
        return [
            'source_text'=>$transcription['source_text'],
            'detected_languages'=>$transcription['detected_languages'],
            'target_language'=>$target,
            'translated_text'=>$status==='translated'&&is_string($translation['translated_text']??null)
                ?$translation['translated_text']:null,
            'status'=>$status,
            'human_review_required'=>true,
        ];
    }
}
