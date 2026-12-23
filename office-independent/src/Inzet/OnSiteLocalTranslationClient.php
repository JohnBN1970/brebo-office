<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;
use InvalidArgumentException;

/** HMAC-authenticated PHP transport to the private local MADLAD Unix socket. */
final class OnSiteLocalTranslationClient
{
    private const SOCKET='/run/brebo-office-test-onsite-translation/engine.sock';
    private const SECRET='/var/lib/brebo/office-test-onsite-translation/secret.key';
    private const MAX_REQUEST=32768;
    private const MAX_RESPONSE=32768;

    public static function enabled(): bool
    {
        if(!OnSiteEmployeeLanguageClient::automaticEnabled()
            ||getenv('OFFICE_TEST_ONSITE_LOCAL_TRANSLATION_ENABLED')!=='enabled')return false;
        return is_readable(self::SECRET)
            &&file_exists(self::SOCKET)&&@filetype(self::SOCKET)==='socket'
            &&is_writable(self::SOCKET);
    }

    /** Convert a supported regional locale into its model language. */
    public static function modelLanguage(string $locale): ?string
    {
        $locale=strtolower($locale);
        return preg_match('/^(nl|pl|uk|cs|ro|tr|en)(?:-[a-z]{2})?$/D',$locale,$matches)===1
            ?$matches[1]:null;
    }

    public function translate(string $text,string $target,?string $source=null): array
    {
        if(!self::enabled())throw new RuntimeException('local_translation_disabled');
        if(trim($text)===''||strlen($text)>12000)throw new InvalidArgumentException('local_translation_text_invalid');
        $requestedTarget=$target;
        $target=self::modelLanguage($target);
        $sourceModel=$source===null?null:self::modelLanguage($source);
        if($target===null||($source!==null&&$sourceModel===null)||$sourceModel===$target)
            throw new InvalidArgumentException('local_translation_language_invalid');
        $source=$sourceModel;
        $secret=@file_get_contents(self::SECRET);
        if(!is_string($secret)||strlen(trim($secret))<32)throw new RuntimeException('local_translation_secret_unavailable');
        $secret=trim($secret);
        $timestamp=time();
        $nonce=bin2hex(random_bytes(16));
        $canonical=$timestamp."\n".$nonce."\n".($source??"\0")."\n".$target."\n".$text;
        $request=[
            'timestamp'=>$timestamp,'nonce'=>$nonce,'target_language'=>$target,
            'source_language'=>$source,'source_text'=>$text,
            'signature'=>hash_hmac('sha256',$canonical,$secret),
        ];
        $body=json_encode($request,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        if(strlen($body)>self::MAX_REQUEST)throw new InvalidArgumentException('local_translation_request_too_large');
        $socket=@stream_socket_client('unix://'.self::SOCKET,$errno,$error,2,STREAM_CLIENT_CONNECT);
        if($socket===false)throw new RuntimeException('local_translation_socket_unavailable');
        stream_set_timeout($socket,35);
        try{
            $written=0;$length=strlen($body);
            while($written<$length){
                $n=fwrite($socket,substr($body,$written));
                if($n===false||$n===0)throw new RuntimeException('local_translation_write_failed');
                $written+=$n;
            }
            $response='';
            while(!str_contains($response,"\n")&&strlen($response)<=self::MAX_RESPONSE){
                $chunk=fread($socket,4096);
                if($chunk===false||$chunk==='')break;
                $response.=$chunk;
            }
        }finally{fclose($socket);}
        if(strlen($response)>self::MAX_RESPONSE||!str_contains($response,"\n"))
            throw new RuntimeException('local_translation_response_invalid');
        $result=json_decode(strstr($response,"\n",true),true);
        if(!is_array($result))throw new RuntimeException('local_translation_response_invalid');
        if(($result['status']??null)!=='translated'
            ||($result['human_review_required']??true)!==false
            ||($result['numbers_preserved']??false)!==true
            ||($result['measurements_preserved']??false)!==true
            ||($result['negations_preserved']??false)!==true
            ||!is_string($result['translated_text']??null)
            ||trim($result['translated_text'])===''){
            return [
                'status'=>'uncertain','source_text'=>$text,'target_language'=>$requestedTarget,
                'translated_text'=>null,'human_review_required'=>true,
                'review_reasons'=>is_array($result['review_reasons']??null)
                    ?$result['review_reasons']:['local_translation_uncertain'],
            ];
        }
        return [
            'status'=>'translated','source_text'=>$text,'source_language'=>$source,'detected_languages'=>[],
            'target_language'=>$requestedTarget,'translated_text'=>$result['translated_text'],
            'human_review_required'=>true,'review_reasons'=>[],
            'numbers_preserved'=>true,'measurements_preserved'=>true,'negations_preserved'=>true,
            'model_sha256'=>$result['model_sha256']??null,
            'model_revision'=>$result['model_revision']??null,
        ];
    }
}
