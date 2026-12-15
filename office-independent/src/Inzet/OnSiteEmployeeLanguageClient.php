<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;
use InvalidArgumentException;

/** Server-to-server transport; never forwards device tokens, names or project IDs. */
final class OnSiteEmployeeLanguageClient
{
    /** Separate acceptance-only configuration: one explicitly fictitious project,
     * one to four fictitious people. Never silently fall back on invalid input.
     */
    public const SYNTHETIC_SCOPE='OFFICE_TEST_ONSITE_LANGUAGE_SYNTHETIC_SCOPE';

    public static function syntheticScope(): ?array {
        $scope=getenv(self::SYNTHETIC_SCOPE);
        if($scope===false)return null;
        if(!preg_match('/^([1-9][0-9]{0,18}):([1-9][0-9]{0,18}(?:,[1-9][0-9]{0,18}){0,3})$/D',$scope,$m))
            throw new RuntimeException('invalid_synthetic_language_scope');
        $people=explode(',',$m[2]);
        foreach(array_merge([$m[1]],$people) as $id)
            if((string)(int)$id!==$id)throw new RuntimeException('invalid_synthetic_language_scope');
        if(count(array_unique($people))!==count($people))throw new RuntimeException('invalid_synthetic_language_scope');
        return ['project'=>$m[1],'people'=>$people];
    }
    public static function enabled(): bool {
        return getenv(self::SYNTHETIC_SCOPE)===false
            && getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_TEST_ONSITE_LANGUAGE_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED')==='enabled';
    }
    /** Real processing keeps the separate organizational policy gates.
     * Synthetic acceptance never asserts real-data privacy approval.
     */
    public static function automaticEnabled(): bool {
        if(getenv(self::SYNTHETIC_SCOPE)!==false){
            if(getenv('OFFICE_BASE_PATH')!=='/office-test')return false;
            foreach(['OFFICE_TEST_ONSITE_LANGUAGE_ENABLED','OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED',
                'OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_ENABLED','OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED'] as $flag)
                if(!in_array(getenv($flag),[false,'disabled'],true))return false;
            try{return self::syntheticScope()!==null;}catch(RuntimeException){return false;}
        }
        return self::enabled()
            && getenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_ONSITE_AUTOMATIC_LANGUAGE_POLICY_VERIFIED')==='enabled';
    }
    /** Local configuration only; never probes the provider or exposes credentials. */
    public static function readiness(bool $automatic=false): string {
        if($automatic){
            if(!self::automaticEnabled())return 'disabled';
            $secret=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
            return function_exists('curl_init')&&is_string($secret)&&strlen($secret)>=24?'configured':'transport_not_configured';
        }
        if(getenv(self::SYNTHETIC_SCOPE)!==false)return 'disabled';
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_TEST_ONSITE_LANGUAGE_ENABLED')!=='enabled')
            return 'disabled';
        if(getenv('OFFICE_TEST_ONSITE_LANGUAGE_PRIVACY_VERIFIED')!=='enabled')return 'privacy_not_verified';
        $secret=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
        return function_exists('curl_init')&&is_string($secret)&&strlen($secret)>=24?'configured':'transport_not_configured';
    }
    public static function wave(string $encoded): string {
        if(strlen($encoded)>1280060)throw new InvalidArgumentException('audio_too_large');
        $audio=base64_decode($encoded,true);
        if(!is_string($audio)||strlen($audio)<6444||strlen($audio)>960044||base64_encode($audio)!==$encoded
            ||substr($audio,0,4)!=='RIFF'||substr($audio,8,8)!=='WAVEfmt '||substr($audio,36,4)!=='data')
            throw new InvalidArgumentException('invalid_audio');
        $fmt=unpack('Vriff',substr($audio,4,4));
        $head=unpack('Vsize/vformat/vchannels/Vrate/Vbyte_rate/valign/vbits',substr($audio,16,20));
        $len=unpack('Vlength',substr($audio,40,4));
        if($fmt['riff']!==strlen($audio)-8||$head!==['size'=>16,'format'=>1,'channels'=>1,'rate'=>16000,'byte_rate'=>32000,'align'=>2,'bits'=>16]
            ||$len['length']!==strlen($audio)-44||$len['length']%2!==0)throw new InvalidArgumentException('invalid_audio_format');
        return $encoded;
    }
    public function speech(string $encoded): array {
        return $this->send(['kind'=>'speech','target_language'=>'nl','audio_base64'=>self::wave($encoded)]);
    }
    public function automaticSpeech(string $encoded,string $target): array {
        if(!self::language($target))throw new InvalidArgumentException('invalid_target_language');
        return $this->send(['kind'=>'speech','target_language'=>$target,'audio_base64'=>self::wave($encoded)],true);
    }
    public function automaticTranslate(string $text,string $target): array {
        return $this->translate($text,null,$target,true);
    }
    public function translate(string $text,?string $source,string $target,bool $automatic=false): array {
        if(trim($text)===''||strlen($text)>16000||preg_match('//u',$text)!==1
            ||!self::language($target)||($source!==null&&!self::language($source)))throw new InvalidArgumentException('invalid_language_content');
        return $this->send(['kind'=>'text','text'=>$text,'source_language'=>$source,'target_language'=>$target],$automatic);
    }
    private static function language(string $tag): bool {
        return strlen($tag)<=64&&preg_match('/^[A-Za-z]{2,8}(?:-[A-Za-z0-9]{1,8})*$/D',$tag)===1;
    }
    private function send(array $payload,bool $automatic=false): array {
        if(!($automatic?self::automaticEnabled():self::enabled())||!function_exists('curl_init'))throw new RuntimeException('employee_language_disabled');
        $secret=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
        if(!is_string($secret)||strlen($secret)<24)throw new RuntimeException('language_transport_unavailable');
        $path='/v1/onsite/employee/language';
        $authority=$automatic?['processing_policy'=>'office-automatic-v1']:['processing_consent'=>true];
        $body=json_encode(['contract'=>'onsite-employee-language-v1']+$authority+$payload,
            JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
        if(strlen($body)>1300000)throw new InvalidArgumentException('language_request_too_large');
        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
        $uuid=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));$timestamp=(string)time();
        $signature=hash_hmac('sha256',implode("\n",['POST',$path,hash('sha256',$body),$timestamp,$uuid]),$secret);
        $curl=curl_init('https://brebo-integration-api.john-boon.workers.dev'.$path);$response='';
        if($curl===false)throw new RuntimeException('language_transport_unavailable');
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>90,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-BREBO-Request-Id: '.$uuid,
                'X-BREBO-Timestamp: '.$timestamp,'X-BREBO-Signature: v1='.$signature],
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk)use(&$response):int{
                if(strlen($response)+strlen($chunk)>65536)return 0;$response.=$chunk;return strlen($chunk);
            }]);
        try{$ok=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);}
        finally{curl_close($curl);}
        if($ok===false||$code!==200){
            // Only fixed transport categories; never log provider bodies, audio, text,
            // signatures, credentials or project/employee identifiers.
            $reason=$ok===false?'transport':match($code){
                400,422=>'contract',401,403=>'authentication',404=>'route_missing',
                429=>'budget_or_rate_limit',502=>'provider_error',503=>'service_disabled_or_unavailable',
                504=>'provider_timeout',default=>'unexpected_http_status'
            };
            error_log('OnSite language transport: '.$reason);
            throw new RuntimeException('language_provider_unavailable');
        }
        $r=json_decode($response,true,16,JSON_THROW_ON_ERROR);
        if(!is_array($r)||($r['contract']??null)!=='onsite-employee-language-v1'||($r['request_id']??null)!==$uuid
            ||($r['kind']??null)!==$payload['kind']||($r['human_review_required']??null)!==true
            ||($r['sent']??null)!==false||($r['stored']??null)!==false
            ||!is_string($r['target_language']??null)||strcasecmp($r['target_language'],$payload['target_language'])!==0
            ||!in_array($r['status']??null,['translated','uncertain','unsupported'],true))throw new RuntimeException('invalid_language_response');
        $original=$r['source_text']??null;$translation=$r['translated_text']??null;
        if(($original!==null&&(!is_string($original)||strlen($original)>16000))
            ||($translation!==null&&(!is_string($translation)||strlen($translation)>16000))
            ||($payload['kind']==='text'&&$original!==$payload['text'])
            ||($r['status']==='translated'&&($original===null||$translation===null)))
            throw new RuntimeException('invalid_language_response_text');
        $detected=$r['detected_languages']??(isset($r['detected_language'])?[$r['detected_language']]:[]);
        if(!is_array($detected)||!array_is_list($detected)||count($detected)>32)throw new RuntimeException('invalid_detected_languages');
        foreach($detected as $tag)if(!is_string($tag)||!self::language($tag))throw new RuntimeException('invalid_detected_language');
        return ['source_text'=>$original,'detected_languages'=>$detected,'target_language'=>$r['target_language'],
            'translated_text'=>$r['status']==='translated'?$translation:null,'status'=>$r['status'],'human_review_required'=>true];
    }
}
