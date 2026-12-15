<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

require_once __DIR__.'/OfficeFinanceDraftExtraction.php';

/** Durable per-concept state in the existing private draft store. No new invoice register. */
final class OfficeFinanceExtractionQueue {
    public const MAX_SELECTION=20;
    public const WORK_LIMIT=2;
    public static function enabled():bool {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            &&getenv('OFFICE_FINANCE_ENABLED')==='enabled'
            &&getenv('OFFICE_FINANCE_SCHEMA_VERIFIED')==='enabled'
            &&getenv('OFFICE_TEST_FINANCE_EXTRACTION_QUEUE_ENABLED')==='enabled';
    }
    public static function root():string {
        $raw=(string)(getenv('OFFICE_FINANCE_UPLOAD_PRIVATE_ROOT')?:'');
        $root=realpath($raw);$web=realpath($_SERVER['DOCUMENT_ROOT']??'/nonexistent');
        if($raw===''||!str_starts_with($raw,'/')||$root===false||$root==='/'||is_link($raw)||!is_dir($root)||!is_writable($root)
          ||($web!==false&&($root===$web||str_starts_with($root,rtrim($web,'/').'/'))))throw new \RuntimeException('Private conceptopslag niet beschikbaar.');
        return $root;
    }
    private static function selection(array $ids):array {
        if(!array_is_list($ids)||count($ids)<1||count($ids)>self::MAX_SELECTION)throw new \InvalidArgumentException('Selecteer 1 tot 20 concepten.');
        $seen=[];foreach($ids as $id){if(!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||isset($seen[$id]))throw new \InvalidArgumentException('Ongeldige conceptselectie.');$seen[$id]=true;}
        return $ids;
    }
    private static function currentExtraction(array $record):bool {
        return ($record['extraction']['status']??'')==='extracted'
            &&is_string($record['sha256']??null)&&($record['extraction']['source_sha256']??null)===$record['sha256'];
    }
    public static function enqueue(string $root,string $actor,array $ids):array {
        $results=[];
        foreach(self::selection($ids) as $id){
            $lock=null;$row=['name'=>'Concept '.substr($id,0,12),'status'=>'error','message'=>'Concept niet beschikbaar of niet toegestaan.'];
            try{
                OfficeFinanceDraftExtraction::record($root,$id,$actor);
                $lock=OfficeFinanceDraftExtraction::lock($root,$id,false);
                if($lock===null){$row['status']='busy';$row['message']='Concept wordt verwerkt; probeer later opnieuw.';$results[]=$row;continue;}
                $record=OfficeFinanceDraftExtraction::record($root,$id,$actor);$row['id']=$id;
                $state=$record['extraction_queue']['state']??'';
                if(self::currentExtraction($record)){
                    $row['status']='already_extracted';$row['message']='Al uitgelezen; bestaande gegevens behouden.';
                }elseif(in_array($state,['queued','running'],true)){
                    $row['status']=$state;$row['message']='Concept staat al in de wachtrij.';
                }else{
                    $record['extraction_queue']=['state'=>'queued','requested_at'=>gmdate('c'),'requested_by'=>$actor,
                        'source_sha256'=>$record['sha256']??'','attempts'=>(int)($record['extraction_queue']['attempts']??0)];
                    OfficeFinanceDraftExtraction::saveLocked($root,$record);
                    $row['status']='queued';$row['message']='In wachtrij geplaatst.';
                }
            }catch(\OutOfBoundsException){}catch(\Throwable){$row['message']='Wachtrijregistratie mislukt; concept behouden.';}
            finally{if(is_resource($lock))fclose($lock);}
            $results[]=$row;
        }
        return $results;
    }
    /** Re-check live authorization immediately before any provider request.
     * A killed worker leaves running state behind; never automatically repeat an uncertain external request.
     */
    public static function work(string $root,callable $authorize,callable $transport,int $limit=self::WORK_LIMIT):array {
        if($limit<1||$limit>self::WORK_LIMIT)throw new \InvalidArgumentException('Ongeldige workerlimiet.');
        $jobs=[];foreach(glob($root.'/*.json')?:[] as $path){
            if(is_link($path)||!is_file($path))continue;
            $id=basename($path,'.json');if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;
            $record=json_decode((string)file_get_contents($path),true);
            if(!is_array($record)||($record['id']??null)!==$id||!in_array($record['extraction_queue']['state']??'', ['queued','running'],true))continue;
            $actor=(string)($record['operator_id']??'');
            if(!preg_match('/^[1-9][0-9]{0,18}$/D',$actor))continue;
            $jobs[]=['id'=>$id,'actor'=>$actor,'at'=>(string)($record['extraction_queue']['requested_at']??'')];
        }
        usort($jobs,static fn(array $a,array $b):int=>strcmp($a['at'],$b['at'])?:strcmp($a['id'],$b['id']));
        $counts=['processed'=>0,'extracted'=>0,'no_text'=>0,'failed'=>0,'interrupted'=>0,'denied'=>0,'busy'=>0];
        foreach($jobs as $job){
            if($counts['processed']>=$limit)break;
            $lock=null;$state=null;$id=$job['id'];$actor=$job['actor'];
            try{
                $lock=OfficeFinanceDraftExtraction::lock($root,$id,false);
                if($lock===null){$counts['busy']++;continue;}
                $record=OfficeFinanceDraftExtraction::record($root,$id,$actor);
                $queue=$record['extraction_queue']??[];
                if(!in_array($queue['state']??'', ['queued','running'],true))continue;
                $counts['processed']++;
                if(($queue['requested_by']??null)!==$actor||!is_string($record['sha256']??null)||($queue['source_sha256']??null)!==$record['sha256']||!$authorize($actor,$record)){
                    $state='denied';
                }elseif(self::currentExtraction($record)){
                    $state='extracted';
                }elseif($queue['state']==='running'){
                    // Lock is ours: the previous process ended without finalizing its outcome.
                    $state='interrupted';
                }else{
                    $record['extraction_queue']['state']='running';
                    $record['extraction_queue']['started_at']=gmdate('c');
                    $record['extraction_queue']['attempts']=(int)($queue['attempts']??0)+1;
                    OfficeFinanceDraftExtraction::saveLocked($root,$record);
                    try{
                        $result=OfficeFinanceDraftExtraction::extractLocked($root,$record,$transport,true);
                        $state=$result==='no_text'?'no_text':'extracted';
                    }catch(\Throwable){$state='failed';}
                }
                $record=OfficeFinanceDraftExtraction::record($root,$id,$actor);
                $record['extraction_queue']['state']=$state;
                $record['extraction_queue']['finished_at']=gmdate('c');
                OfficeFinanceDraftExtraction::saveLocked($root,$record);
                $counts[$state]++;
            }catch(\Throwable){$counts['failed']++;}
            finally{if(is_resource($lock))fclose($lock);}
        }
        return $counts;
    }
}
