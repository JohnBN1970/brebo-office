<?php
declare(strict_types=1);

namespace Brebo\Office\Deployment;

/**
 * Read-only, Office-test-specific innovation AI activation preflight.
 * --check: local config only, no network. --probe: separately authorized,
 * signed deliberately INVALID request; never a search, dossier or write.
 * Never execute a deploy-writable script as root. Install the reviewed blob.
 */
final class InnovationAiPreflight
{
    public const FLAGS=[
        'OFFICE_TEST_INNOVATION_IDEAS_ENABLED',
        'OFFICE_TEST_AI_PROPOSALS_ENABLED',
        'OFFICE_TEST_AI_INNOVATION_ENABLED',
        'OFFICE_TEST_AI_INNOVATION_PRIVACY_VERIFIED',
        'OFFICE_TEST_AI_INNOVATION_WEB_ENABLED',
        'OFFICE_TEST_AI_INNOVATION_WEB_PRIVACY_VERIFIED',
    ];
    private const SECRET='OFFICE_INTEGRATION_SHARED_SECRET';
    private const PATH='/v1/agent/propose';
    private const URL='https://brebo-integration-api.john-boon.workers.dev';
    public const PROBE_BODY='{"kind":"innovation_web_research"}';

    /** Deliberately narrow parser: ambiguous or duplicate settings fail closed. */
    public static function pool(string $raw): array
    {
        if(preg_match_all('/^[ \t]*\[[^\]\r\n]+\][ \t]*\r?$/m',$raw,$sections)!==1
            ||trim($sections[0][0])!=='[brebo-office-test]') {
            throw new \RuntimeException('SINGLE_TEST_POOL_REQUIRED');
        }
        // Included or continued config is not unambiguously represented here.
        if(preg_match('/^[ \t]*include[ \t]*=/mi',$raw))throw new \RuntimeException('POOL_INCLUDE_REQUIRES_MANUAL_REVIEW');
        $settings=[];
        $keys=[...self::FLAGS,self::SECRET];
        foreach(explode("\n",$raw) as $line){
            if(!preg_match('/^[ \t]*env[ \t]*\[[ \t]*([A-Z_]+)[ \t]*\][ \t]*=[ \t]*(.*?)\r?$/D',$line,$m))continue;
            $key=$m[1];if(!in_array($key,$keys,true))continue;
            if(array_key_exists($key,$settings))throw new \RuntimeException('DUPLICATE_POOL_SETTING_'.$key);
            $value=trim($m[2]);
            if(strlen($value)>=2&&in_array($value[0],['"',"'"],true)&&substr($value,-1)===$value[0]){
                $value=substr($value,1,-1);
            }
            $settings[$key]=$value;
        }
        $flags=[];
        foreach(self::FLAGS as $flag){
            $value=$settings[$flag]??'unset';
            $flags[$flag]=in_array($value,['enabled','disabled','unset'],true)?$value:'unconfirmed';
        }
        $secret=$settings[self::SECRET]??null;
        $literal=is_string($secret)&&strlen($secret)>=24&&strlen($secret)<=512
            &&preg_match('/\A[\x21-\x7e]+\z/D',$secret)===1
            &&strpbrk($secret,"\$\\\"';#")===false;
        // Never attempt to resolve inherited variables, evaluate config or print a secret.
        return ['flags'=>$flags,'secret'=>$literal?$secret:null,
            'secret_status'=>$literal?'LITERAL_PRESENT':($secret===null?'UNSET':'MANUAL_RUNTIME_VERIFICATION_REQUIRED')];
    }

    /** The probe can never contain a question, consent, category or valid search request. */
    public static function signature(string $secret,string $id,string $timestamp):string
    {
        return hash_hmac('sha256',implode("\n",['POST',self::PATH,hash('sha256',self::PROBE_BODY),$timestamp,$id]),$secret);
    }

    /** Old generic agent handlers also return 400, so match the route-specific error AND request ID. */
    public static function classify(int $code,mixed $body,string $id):string
    {
        if(!is_array($body)||($body['status']??null)!=='error'||($body['request_id']??null)!==$id
            ||!is_array($body['error']??null))return 'UNCONFIRMED_RESPONSE';
        $error=$body['error'];
        if($code===400&&($error['code']??null)==='invalid_request'
            &&($error['message']??null)==='Invalid public research request.')return 'ROUTE_AND_WORKER_FLAGS_CONFIRMED';
        if($code===404&&($error['code']??null)==='not_found')return 'WORKER_ROUTE_OR_FLAGS_NOT_ENABLED';
        if($code===401&&($error['code']??null)==='invalid_signature')return 'SIGNATURE_OR_CLOCK_REJECTED';
        if($code===400&&($error['code']??null)==='invalid_request')return 'WEB_CONTRACT_NOT_CONFIRMED';
        return 'UNCONFIRMED_RESPONSE';
    }

    public static function probe(string $secret):string
    {
        if(!function_exists('curl_init'))return 'CURL_UNAVAILABLE';
        $b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);
        $id=vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
        $timestamp=(string)time();
        $response='';
        $curl=curl_init(self::URL.self::PATH);
        if($curl===false)return 'TRANSPORT_FAILED';
        curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>self::PROBE_BODY,
            CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','X-BREBO-Request-Id: '.$id,
                'X-BREBO-Timestamp: '.$timestamp,'X-BREBO-Signature: v1='.self::signature($secret,$id,$timestamp)],
            CURLOPT_WRITEFUNCTION=>static function($h,string $chunk)use(&$response):int{
                if(strlen($response)+strlen($chunk)>8192)return 0;
                $response.=$chunk;return strlen($chunk);
            }]);
        $ok=curl_exec($curl);$code=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
        if($ok===false)return 'TRANSPORT_FAILED';
        return self::classify($code,json_decode($response,true,8),$id);
    }

    private static function block(string $reason):never
    {
        fwrite(STDERR,"INNOVATION_AI_PREFLIGHT=BLOCKED ".$reason.PHP_EOL);exit(2);
    }

    public static function run(array $argv):never
    {
        if(PHP_SAPI!=='cli'||!function_exists('posix_geteuid')||posix_geteuid()!==0)self::block('ROOT_CLI_REQUIRED');
        $mode=$argv[1]??'';$sha=$argv[2]??'';
        if(!in_array($mode,['--check','--probe'],true)||!preg_match('/\A[a-f0-9]{40}\z/D',$sha)
            ||count($argv)!==($mode==='--probe'?4:3)
            ||($mode==='--probe'&&$argv[3]!=='CONFIRM-OFFICE-TEST-INNOVATION-ROUTE-PROBE'))self::block('USAGE_MODE_RELEASE_CONFIRMATION');
        $trusted='/usr/local/sbin/office-test-innovation-ai-preflight.php';
        if(realpath(__FILE__)!==$trusted||is_link($trusted)||fileowner($trusted)!==0||(fileperms($trusted)&0077)!==0)
            self::block('ROOT_OWNED_REVIEWED_SCRIPT_REQUIRED');
        $release=realpath('/srv/brebo/office-test/current');
        if($release!=='/srv/brebo/office-test/releases/'.$sha
            ||trim((string)@file_get_contents($release.'/.office-source-sha'))!==$sha)self::block('EXACT_ACTIVE_TEST_RELEASE_REQUIRED');
        foreach(['public/office-innovation-ideas.php','src/Approval/OfficeInnovationFeasibility.php',
            'src/Documents/OfficeAiProposalClient.php'] as $path){
            if(!is_file($release.'/'.$path)||is_link($release.'/'.$path))self::block('REQUIRED_RELEASE_FILES_MISSING');
        }
        echo 'INNOVATION_AI_RELEASE='.$sha.PHP_EOL;
        $pool='/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
        if(!is_file($pool)||is_link($pool)||fileowner($pool)!==0||(fileperms($pool)&0077)!==0)
            self::block('PRIVATE_ROOT_TEST_POOL_REQUIRED');
        $raw=@file_get_contents($pool);
        if(!is_string($raw))self::block('POOL_UNREADABLE');
        try{$config=self::pool($raw);}catch(\RuntimeException $e){self::block($e->getMessage());}
        foreach($config['flags'] as $flag=>$value)echo 'FPM_FLAG_'.$flag.'='.$value.PHP_EOL;
        echo 'FPM_SHARED_SECRET_STATUS='.$config['secret_status'].PHP_EOL;
        echo 'FPM_RUNTIME=NOT_VERIFIED'.PHP_EOL;
        $ready=count(array_filter($config['flags'],static fn($v)=>$v==='enabled'))===count(self::FLAGS);
        if($mode==='--check'){
            echo 'NETWORK=NOT_USED'.PHP_EOL;
            echo 'INNOVATION_AI_LOCAL_FLAGS='.($ready?'ENABLED_IN_CONFIG':'NOT_READY').PHP_EOL;
            echo 'INNOVATION_AI_PREFLIGHT=READ_ONLY_COMPLETE'.PHP_EOL;
            exit(0);
        }
        if($config['secret']===null)self::block('LITERAL_TEST_SHARED_SECRET_REQUIRED_FOR_PROBE');
        // This is a fixed invalid payload to the existing shared Worker. It is not a
        // live AI call and does not change or activate any Worker or FPM setting.
        $result=self::probe($config['secret']);
        echo 'WORKER_ROUTE_PROBE='.$result.PHP_EOL;
        echo 'AI_PROVIDER_LIVE=NOT_TESTED'.PHP_EOL;
        echo 'FPM_RUNTIME=REQUIRES_AUTHENTICATED_BROWSER_ACCEPTANCE'.PHP_EOL;
        if($result!=='ROUTE_AND_WORKER_FLAGS_CONFIRMED')self::block('WORKER_ROUTE_NOT_CONFIRMED');
        echo 'INNOVATION_AI_PREFLIGHT=ROUTE_CONFIRMED_NO_SEARCH'.PHP_EOL;
        exit(0);
    }
}

if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===realpath(__FILE__)){
    InnovationAiPreflight::run($argv);
}
