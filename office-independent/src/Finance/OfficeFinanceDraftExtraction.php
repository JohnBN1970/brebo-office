<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

require_once __DIR__.'/OfficeInvoiceLayout.php';

/** Bounded, explicit extraction of existing private drafts, never posting or replacing reviewed fields. */
final class OfficeFinanceDraftExtraction {
    public const BATCH_LIMIT=2;
    public static function lock(string $root,string $id,bool $wait=true) {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \OutOfBoundsException();
        $path=$root.'/.draft-'.$id.'.lock';
        if(is_link($path))throw new \RuntimeException('Conceptslot ongeldig.');
        $handle=fopen($path,'c+b');
        if($handle===false)throw new \RuntimeException('Conceptslot niet beschikbaar.');
        if(!chmod($path,0600)){fclose($handle);throw new \RuntimeException('Conceptslot niet beschikbaar.');}
        if(!flock($handle,LOCK_EX|($wait?0:LOCK_NB))){fclose($handle);if(!$wait)return null;throw new \RuntimeException('Conceptslot niet beschikbaar.');}
        return $handle;
    }
    public static function ids(array $ids):array {
        if(!array_is_list($ids)||count($ids)<1||count($ids)>self::BATCH_LIMIT)throw new \InvalidArgumentException('Selecteer 1 of 2 concepten per uitleesronde.');
        $seen=[];foreach($ids as $id){if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||isset($seen[$id]))throw new \InvalidArgumentException('Ongeldige conceptselectie.');$seen[$id]=true;}
        return $ids;
    }
    public static function record(string $root,string $id,string $actor):array {
        if(!preg_match('/^[a-f0-9]{32}$/D',$id))throw new \OutOfBoundsException();
        $path=$root.'/'.$id.'.json';
        if(!is_file($path)||is_link($path))throw new \OutOfBoundsException();
        $record=json_decode((string)file_get_contents($path),true);
        if(!is_array($record)||($record['id']??null)!==$id||(string)($record['operator_id']??'')!==$actor)throw new \OutOfBoundsException();
        return $record;
    }
    /** Caller holds the same draft lock used by manual review. */
    public static function extractLocked(string $root,array $record,callable $transport,bool $skipExisting=false):string {
        $filename=$record['file']??'';$mime=$record['mime']??'';$sha=$record['sha256']??'';
        if(!is_string($filename)||!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D',$filename)||!in_array($mime,['application/pdf','image/jpeg','image/png'],true)||!is_string($sha)||!preg_match('/^[a-f0-9]{64}$/D',$sha))throw new \OutOfBoundsException();
        $path=$root.'/'.$filename;
        if(!is_file($path)||is_link($path)||filesize($path)<1||filesize($path)>10485760||!hash_equals($sha,(string)hash_file('sha256',$path)))throw new \OutOfBoundsException();
        if($skipExisting&&($record['extraction']['status']??'')==='extracted'&&($record['extraction']['source_sha256']??'')===$sha)return 'already_extracted';
        $decoded=$transport($path,$mime,$filename);
        if(!is_array($decoded)||!in_array($decoded['status']??'', ['extracted','no_text'],true)||!is_string($decoded['text']??null)||strlen($decoded['text'])>1000000)throw new \RuntimeException('Documentextractie mislukt.');
        $layout=OfficeInvoiceLayout::sanitize($decoded['blocks']??null);
        $record['extraction']=['status'=>$decoded['status'],'text'=>$decoded['text'],'extractor'=>is_string($decoded['extractor']??null)?substr($decoded['extractor'],0,120):'brebo_managed_extraction_v1','at'=>gmdate('c'),'source_sha256'=>$sha];
        if($layout!==[])$record['extraction']['blocks']=$layout;
        self::saveLocked($root,$record);
        return $decoded['status'];
    }
    /** Caller holds the draft lock; publish the complete metadata atomically. */
    public static function saveLocked(string $root,array $record):void {
        if(!is_string($record['id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$record['id']))throw new \OutOfBoundsException();
        $tmp=tempnam($root,'.extract-');
        if($tmp===false)throw new \RuntimeException('Opslaan mislukt');
        try {
            if(!chmod($tmp,0600)||file_put_contents($tmp,json_encode($record,JSON_THROW_ON_ERROR),LOCK_EX)===false||!rename($tmp,$root.'/'.$record['id'].'.json'))throw new \RuntimeException('Opslaan mislukt');
        }finally{if(is_file($tmp))unlink($tmp);}
    }
    public static function transport(string $path,string $mime,string $filename,int $timeout=35):array {
        $endpoint=trim((string)(getenv('OFFICE_FINANCE_EXTRACTION_ENDPOINT')?:''));
        $token=trim((string)(getenv('OFFICE_FINANCE_EXTRACTION_TOKEN')?:''));
        $expected='https://brebo-integration-api.john-boon.workers.dev/v1/internal/document-extraction';
        if(!hash_equals($expected,$endpoint)||$token===''||!function_exists('curl_init'))throw new \RuntimeException('Documentextractie niet geconfigureerd.');
        $ch=curl_init($endpoint);
        curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>['document'=>new \CURLFile($path,$mime,'factuur.'.pathinfo($filename,PATHINFO_EXTENSION))],CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$token,'X-BREBO-Extraction-Contract: v1'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>$timeout,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0]);
        try{$response=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);}finally{curl_close($ch);}
        $decoded=is_string($response)&&strlen($response)<=1048576?json_decode($response,true):null;
        if($code!==200||!is_array($decoded))throw new \RuntimeException('Documentextractie mislukt.');
        return $decoded;
    }
    public static function batch(string $root,string $actor,array $ids,callable $transport):array {
        $results=[];
        foreach(self::ids($ids) as $id){
            $handle=null;$row=['name'=>'Concept '.substr($id,0,12),'status'=>'error','message'=>'Concept niet beschikbaar of niet toegestaan.'];
            try{
                self::record($root,$id,$actor);
                $handle=self::lock($root,$id);$record=self::record($root,$id,$actor);
                $row['id']=$id;
                $status=self::extractLocked($root,$record,$transport,true);
                $row['status']=$status;$row['message']=match($status){'extracted'=>'Uitgelezen; handmatige controle vereist.','already_extracted'=>'Al uitgelezen; bestaande gegevens behouden.',default=>'Geen tekst gevonden; handmatige controle vereist.'};
            }catch(\OutOfBoundsException $e){}catch(\Throwable $e){$row['message']='Uitlezen mislukt; concept ongewijzigd. Probeer opnieuw.';}
            finally{if(is_resource($handle))fclose($handle);}
            $results[]=$row;
        }
        return $results;
    }
}
