<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

require_once __DIR__.'/OfficeFinanceDraftExtraction.php';
require_once __DIR__.'/OfficeFinanceExtractionQueue.php';

/** Test-only automatic provider proposals on the existing private mail draft.
 * A submission with an uncertain outcome is never automatically repeated.
 * No review fields, native invoice, payment or posting are changed. */
final class OfficeFinanceMoneybirdRoundTrip {
    private const LIMIT=2;
    private const ORIGIN='https://brebo-companycontrol-moneybird-roundtrip-acceptance.john-boon.workers.dev';
    public static function enabled():bool {
        return OfficeFinanceExtractionQueue::enabled() && getenv('OFFICE_TEST_FINANCE_AUTO_MAIL_ENABLED')==='enabled'
            && getenv('OFFICE_TEST_FINANCE_MONEYBIRD_ENABLED')==='enabled';
    }
    public static function configuration():array {
        $admin=(string)getenv('OFFICE_TEST_FINANCE_MONEYBIRD_ADMINISTRATION_ID');
        $from=(string)getenv('OFFICE_TEST_FINANCE_MONEYBIRD_FROM');
        $secret=(string)getenv('OFFICE_TEST_FINANCE_MONEYBIRD_SHARED_SECRET');
        // A controlled acceptance must never automatically forward unrelated business mail.
        $allowedSource=(string)getenv('OFFICE_TEST_FINANCE_MONEYBIRD_SOURCE_SHA256');
        if(!preg_match('/^\d{1,32}$/D',$admin)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$from)
          ||strtotime($from)===false||!preg_match('/^[a-f0-9]{64}$/D',$allowedSource)||strlen($secret)<24||!function_exists('curl_init'))throw new \RuntimeException('Moneybird-testconfiguratie ontbreekt.');
        return [$admin,strtotime($from),$secret,$allowedSource];
    }
    private static function eligible(array $r,int $from):bool {
        return ($r['source']['kind']??null)==='functional_mail_attachment'&&($r['source']['automatic_intake']??false)===true
            &&($r['status']??null)==='uploaded_not_processed'&&empty($r['review'])&&empty($r['review_lines'])
            &&is_string($r['created_at']??null)&&strtotime($r['created_at'])!==false&&strtotime($r['created_at'])>=$from;
    }
    private static function id(mixed $v):bool {return is_string($v)&&preg_match('/^\d{1,32}$/D',$v)===1;}
    private static function source(string $root,array $r):string {
        if(!is_string($r['file']??null)||!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D',$r['file'])
          ||!is_string($r['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['sha256'])
          ||($r['source']['sha256']??null)!==$r['sha256']||!in_array($r['mime']??null,['application/pdf','image/jpeg','image/png'],true))throw new \RuntimeException('Ongeldige factuurbron.');
        $p=$root.'/'.$r['file'];
        if(!is_file($p)||is_link($p)||filesize($p)<8||filesize($p)>10485760)throw new \RuntimeException('Ongeldige factuurbron.');
        $bytes=file_get_contents($p);
        if(!is_string($bytes)||!hash_equals($r['sha256'],hash('sha256',$bytes)))throw new \RuntimeException('Factuurbron gewijzigd.');
        return $bytes;
    }
    private static function receipt(array $payload,array $r,string $admin):array {
        $d=$payload['document']??null;
        if(($payload['status']??null)!=='ok'||($payload['provider']??null)!=='moneybird'||!is_array($d)
          ||($d['provider']??null)!=='moneybird'||($d['provider_administration_id']??null)!==$admin
          ||($d['source_sha256']??null)!==$r['sha256']||($d['status']??null)!=='uploaded_untyped'
          ||!self::id($d['provider_document_id']??null)||!self::id($d['provider_attachment_id']??null))
            throw new \RuntimeException('Ongeldig providerbewijs.');
        return ['state'=>'waiting','source_sha256'=>$r['sha256'],'administration_id'=>$admin,
          'document_id'=>$d['provider_document_id'],'attachment_id'=>$d['provider_attachment_id'],'at'=>gmdate('c'),'next_at'=>time()+300];
    }
    private static function proposal(array $payload,array $r,string $admin,array $state):?array {
        if(($payload['provider']??null)!=='moneybird'||($payload['source_sha256']??null)!==$r['sha256']
          ||($payload['provider_administration_id']??null)!==$admin||($payload['provider_document_id']??null)!==($state['document_id']??null))
            throw new \RuntimeException('Onjuiste provideridentiteit.');
        if(($payload['status']??null)==='waiting_for_purchase_invoice')return null;
        if(($payload['status']??null)!=='recognized'||($payload['source_bytes_verified']??null)!==true
          ||($payload['provider_attachment_id']??null)!==($state['attachment_id']??null)||!is_array($payload['proposal']??null))
            throw new \RuntimeException('Ongeldig herkenningsbewijs.');
        $p=$payload['proposal'];$out=[];
        foreach(['supplier_name','provider_contact_id','reference','date','due_date','currency','net','gross','provider_updated_at'] as $key){
            $v=$p[$key]??null;
            if($v!==null&&(!is_string($v)||strlen($v)>1000))throw new \RuntimeException('Ongeldige herkenningswaarde.');
            $out[$key]=$v;
        }
        foreach(['net','gross'] as $key)if($out[$key]!==null&&!preg_match('/^-?\d{1,18}(?:\.\d{1,8})?$/D',$out[$key]))throw new \RuntimeException('Ongeldig bedrag.');
        $incl=$p['prices_are_incl_tax']??null;
        if($incl!==null&&!is_bool($incl))throw new \RuntimeException('Ongeldige prijsmodus.');
        $out['prices_are_incl_tax']=$incl;
        if(!is_array($p['lines']??null)||!array_is_list($p['lines'])||count($p['lines'])>200)throw new \RuntimeException('Ongeldige factuurregels.');
        $out['lines']=[];$seen=[];
        foreach($p['lines'] as $line){
            if(!is_array($line)||!self::id($line['provider_line_id']??null)||isset($seen[$line['provider_line_id']]))throw new \RuntimeException('Ongeldige regelidentiteit.');
            $seen[$line['provider_line_id']]=true;$row=[];
            foreach(['provider_line_id','description','quantity','unit_price','net_amount','ledger_account_id','ledger_name','tax_rate_id','tax_percentage'] as $key){
                $v=$line[$key]??null;
                if($v!==null&&(!is_string($v)||strlen($v)>4000))throw new \RuntimeException('Ongeldige regelwaarde.');
                if(in_array($key,['quantity','unit_price','net_amount','tax_percentage'],true)&&$v!==null&&!preg_match('/^-?\d{1,18}(?:\.\d{1,8})?$/D',$v))throw new \RuntimeException('Ongeldige numerieke regelwaarde.');
                $row[$key]=$v;
            }
            foreach(['is_optional','is_selected'] as $key){$v=$line[$key]??null;if($v!==null&&!is_bool($v))throw new \RuntimeException('Ongeldige regelselectie.');$row[$key]=$v;}
            $out['lines'][]=$row;
        }
        return $out;
    }
    /** The worker provides the same live mailbox and Finance grant check used for extraction. */
    public static function work(string $root,string $admin,int $from,callable $authorize,callable $request,string $allowedSource):array {
        if(!self::id($admin)||!preg_match('/^[a-f0-9]{64}$/D',$allowedSource))throw new \InvalidArgumentException('Ongeldige administratie.');
        $jobs=[];foreach(glob($root.'/*.json')?:[] as $path){
            if(!is_file($path)||is_link($path))continue;
            $r=json_decode((string)file_get_contents($path),true);$id=basename($path,'.json');
            if(!is_array($r)||($r['id']??null)!==$id||!preg_match('/^[a-f0-9]{32}$/D',$id)||!self::eligible($r,$from)||($r['sha256']??null)!==$allowedSource)continue;
            $s=$r['moneybird_recognition']??[];$state=$s['state']??'new';
            if(!in_array($state,['new','submitting','waiting'],true)||($s['next_at']??0)>time())continue;
            $actor=(string)($r['operator_id']??'');if(!preg_match('/^[1-9]\d{0,18}$/D',$actor))continue;
            $jobs[]=['id'=>$id,'actor'=>$actor,'at'=>(int)($s['next_at']??0)];
        }
        usort($jobs,static fn($a,$b)=>$a['at']<=>$b['at']?:strcmp($a['id'],$b['id']));
        $counts=['processed'=>0,'waiting'=>0,'recognized'=>0,'reconciliation'=>0,'denied'=>0,'busy'=>0,'failed'=>0];
        foreach($jobs as $job){
            if($counts['processed']>=self::LIMIT)break;
            $lock=null;
            try{
                $lock=OfficeFinanceDraftExtraction::lock($root,$job['id'],false);
                if($lock===null){$counts['busy']++;continue;}
                $r=OfficeFinanceDraftExtraction::record($root,$job['id'],$job['actor']);
                if(!self::eligible($r,$from)||($r['sha256']??null)!==$allowedSource)continue;
                $s=$r['moneybird_recognition']??[];$state=$s['state']??'new';
                if(!in_array($state,['new','submitting','waiting'],true)||($s['next_at']??0)>time())continue;
                $counts['processed']++;
                if(!$authorize($job['actor'],$r)){
                    // Defer denied work so other eligible drafts are not starved.
                    $s['state']=$state;$s['source_sha256']=$r['sha256'];$s['next_at']=time()+300;
                    $r['moneybird_recognition']=$s;OfficeFinanceDraftExtraction::saveLocked($root,$r);
                    $counts['denied']++;continue;
                }
                try{$bytes=self::source($root,$r);}
                catch(\Throwable){
                    $s['state']='reconciliation';$s['source_sha256']=$r['sha256'];
                    $r['moneybird_recognition']=$s;OfficeFinanceDraftExtraction::saveLocked($root,$r);
                    $counts['reconciliation']++;continue;
                }
                if($state==='submitting'||($state==='waiting'&&(($s['source_sha256']??null)!==$r['sha256']||($s['administration_id']??null)!==$admin))){
                    $s['state']='reconciliation';$counts['reconciliation']++;
                }elseif($state==='new'){
                    $s=['state'=>'submitting','source_sha256'=>$r['sha256'],'administration_id'=>$admin,'at'=>gmdate('c')];
                    $r['moneybird_recognition']=$s;OfficeFinanceDraftExtraction::saveLocked($root,$r);
                    try {
                        $result=$request('POST','/v1/document-recognition/documents',[
                          'filename'=>'factuur.'.pathinfo($r['file'],PATHINFO_EXTENSION),'content_type'=>$r['mime'],
                          'content_base64'=>base64_encode($bytes),'expected_administration_id'=>$admin]);
                        $s=self::receipt($result,$r,$admin);$counts['waiting']++;
                    }catch(\Throwable){$s['state']='reconciliation';$counts['reconciliation']++;}
                }else{
                    $s['next_at']=time()+300;
                    try{
                        $result=$request('GET','/v1/document-recognition/documents/'.$r['sha256'].'/result',null);
                        if(in_array($result['error']['code']??null,['document_source_mismatch','document_reconciliation_required','document_download_host_unverified','document_result_too_large'],true)){
                            $s['state']='reconciliation';$counts['reconciliation']++;
                        }else{
                            $proposal=self::proposal($result,$r,$admin,$s);
                            if($proposal===null){$counts['waiting']++;}
                            else{
                                if(!$authorize($job['actor'],$r)){
                                    $r['moneybird_recognition']=$s;OfficeFinanceDraftExtraction::saveLocked($root,$r);
                                    $counts['denied']++;continue;
                                }
                                $s['state']='recognized';$s['source_bytes_verified']=true;$s['proposal']=$proposal;$s['recognized_at']=gmdate('c');$counts['recognized']++;
                            }
                        }
                    }catch(\Throwable){$counts['failed']++;}
                }
                $r['moneybird_recognition']=$s;OfficeFinanceDraftExtraction::saveLocked($root,$r);
            }catch(\Throwable){$counts['failed']++;}
            finally{if(is_resource($lock))fclose($lock);}
        }
        return $counts;
    }
    public static function request(string $method,string $path,?array $payload,string $secret):array {
        if(!(($method==='POST'&&$path==='/v1/document-recognition/documents')||
          ($method==='GET'&&preg_match('~^/v1/document-recognition/documents/[a-f0-9]{64}/result$~D',$path)))||strlen($secret)<24)
            throw new \RuntimeException('Ongeldige providerroute.');
        $body=$payload===null?'':json_encode($payload,JSON_THROW_ON_ERROR);
        $bytes=random_bytes(16);$bytes[6]=chr((ord($bytes[6])&15)|64);$bytes[8]=chr((ord($bytes[8])&63)|128);
        $hex=bin2hex($bytes);$id=substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20);
        $time=(string)time();$sig=hash_hmac('sha256',implode("\n",[$method,$path,hash('sha256',$body),$time,$id]),$secret);
        $ch=curl_init(self::ORIGIN.$path);$response='';
        $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>70,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json','X-BREBO-Request-Id: '.$id,'X-BREBO-Timestamp: '.$time,'X-BREBO-Signature: v1='.$sig],
            CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk)use(&$response):int{if(strlen($response)+strlen($chunk)>2097152)return 0;$response.=$chunk;return strlen($chunk);}];
        if($method==='POST')$opts[CURLOPT_POSTFIELDS]=$body;
        curl_setopt_array($ch,$opts);
        try{$ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);}finally{curl_close($ch);}
        if($ok===false||!in_array($status,[200,202,409],true))throw new \RuntimeException('Provider niet beschikbaar.');
        $result=json_decode($response,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if(!is_array($result))throw new \RuntimeException('Ongeldig providerantwoord.');
        return $result;
    }
}
