<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use RuntimeException;

/** Isolated, read-only loopback transport. No direct CLI document-store access. */
final class OnSiteLanguageVoiceBridge
{
    public const PATH='/office-test/api/onsite/v1/language-voice';
    public const CONTRACT='onsite-voice-worker-v1';
    private const HOST='office-test.brebobv.nl';
    private const MAX_RESPONSE=1300000;

    private static function secret(): string {
        $secret=getenv('OFFICE_TEST_ONSITE_LANGUAGE_VOICE_READER_SECRET');
        // Dedicated random 32-byte key (hex), never reuse the external provider HMAC.
        $external=getenv('OFFICE_INTEGRATION_SHARED_SECRET');
        if(!is_string($secret)||!preg_match('/^[a-f0-9]{64}$/D',$secret)
            ||(is_string($external)&&hash_equals($external,$secret)))
            throw new RuntimeException('voice_bridge_not_configured');
        return $secret;
    }

    private static function signature(string $body,string $timestamp): string {
        return hash_hmac('sha256',implode("\n",['POST',self::PATH,hash('sha256',$body),$timestamp]),self::secret());
    }

    /** Do not trust forwarded IP headers, client IDs, or a browser session. */
    public static function authenticated(string $body,array $server,?int $now=null): bool {
        if(($server['REMOTE_ADDR']??'')!=='127.0.0.1'||($server['HTTP_HOST']??'')!==self::HOST
            ||($server['HTTPS']??'')!=='on'||($server['REQUEST_METHOD']??'')!=='POST'
            ||($server['REQUEST_URI']??'')!==self::PATH||strlen($body)>512)return false;
        $timestamp=$server['HTTP_X_BREBO_VOICE_TIMESTAMP']??'';
        $signature=$server['HTTP_X_BREBO_VOICE_SIGNATURE']??'';
        if(!is_string($timestamp)||!preg_match('/^[1-9][0-9]{9,10}$/D',$timestamp)
            ||abs(($now??time())-(int)$timestamp)>30
            ||!is_string($signature)||!preg_match('/^[a-f0-9]{64}$/D',$signature))return false;
        try{return hash_equals(self::signature($body,$timestamp),$signature);}
        catch(RuntimeException){return false;}
    }

    /** Strict small request; never accepts a project, document ID, filename or path. */
    public static function input(string $body): array {
        if(strlen($body)>512)throw new RuntimeException('invalid_voice_bridge_request');
        $data=json_decode($body,true,4,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['contract']??null)!==self::CONTRACT)
            throw new RuntimeException('invalid_voice_bridge_request');
        if(($data['action']??null)==='check'&&count($data)===2)return $data;
        if(($data['action']??null)!=='read'||count($data)!==4)
            throw new RuntimeException('invalid_voice_bridge_request');
        foreach(['job_id','lock_owner'] as $key){
            $v=$data[$key]??null;
            if(!is_string($v)||!preg_match('/^[1-9][0-9]{0,18}$/D',$v)||(string)(int)$v!==$v)
                throw new RuntimeException('invalid_voice_bridge_request');
        }
        return $data;
    }

    public function check(): void {
        $result=$this->request(['contract'=>self::CONTRACT,'action'=>'check']);
        if($result!==['contract'=>self::CONTRACT,'status'=>'ready'])
            throw new RuntimeException('voice_bridge_unavailable');
    }

    public function read(int $jobId,string $lockOwner): ?string {
        $result=$this->request(['contract'=>self::CONTRACT,'action'=>'read','job_id'=>(string)$jobId,'lock_owner'=>$lockOwner]);
        if($result===['contract'=>self::CONTRACT,'status'=>'denied'])return null;
        if(($result['contract']??null)!==self::CONTRACT||($result['status']??null)!=='ok'
            ||count($result)!==3||!is_string($result['audio_base64']??null))
            throw new RuntimeException('voice_bridge_invalid_response');
        return OnSiteEmployeeLanguageClient::wave($result['audio_base64']);
    }

    private function request(array $payload): array {
        $body=json_encode($payload,JSON_THROW_ON_ERROR);
        $timestamp=(string)time();
        $signature=self::signature($body,$timestamp);
        if(!function_exists('curl_init'))throw new RuntimeException('voice_bridge_unavailable');
        $curl=curl_init('https://'.self::HOST.self::PATH);
        if($curl===false)throw new RuntimeException('voice_bridge_unavailable');
        $response='';
        try{
            curl_setopt_array($curl,[
                CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,
                CURLOPT_RESOLVE=>[self::HOST.':443:127.0.0.1'],
                CURLOPT_PROXY=>'',CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,
                CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json',
                    'X-BREBO-Voice-Timestamp: '.$timestamp,'X-BREBO-Voice-Signature: '.$signature],
                CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response):int{
                    if(strlen($response)+strlen($chunk)>self::MAX_RESPONSE)return 0;
                    $response.=$chunk;return strlen($chunk);
                }
            ]);
            $ok=curl_exec($curl);
            $status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);
            if($ok===false||!in_array($status,[200,403],true))throw new RuntimeException('voice_bridge_unavailable');
            $result=json_decode($response,true,8,JSON_THROW_ON_ERROR);
            if(!is_array($result)||($status===403&&$result!==['contract'=>self::CONTRACT,'status'=>'denied'])
                ||($status===200&&($result['status']??null)==='denied'))
                throw new RuntimeException('voice_bridge_invalid_response');
            return $result;
        }finally{curl_close($curl);}
    }
}
