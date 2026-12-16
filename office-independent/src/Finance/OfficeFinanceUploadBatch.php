<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

/** Private, operator-scoped intake. Never creates a financial booking. */
final class OfficeFinanceUploadBatch {
  public const LIMIT=20;
  public static function files(array $input): array {
    $fields=['name','tmp_name','error','size'];
    if(!is_array($input['name']??null))return [$input];
    foreach($fields as $field)if(!is_array($input[$field]??null)||!array_is_list($input[$field])||count($input[$field])!==count($input['name']))throw new \InvalidArgumentException('Ongeldige bestandslijst.');
    if(count($input['name'])<1||count($input['name'])>self::LIMIT)throw new \InvalidArgumentException('Selecteer maximaal 20 bestanden per keer.');
    $rows=[];foreach($input['name'] as $i=>$name){$row=[];foreach($fields as $field)$row[$field]=$input[$field][$i];$rows[]=$row;}
    return $rows;
  }
  public static function store(array $rows,string $root,string $actor,callable $isUploaded,callable $move,bool $exclusiveHash=false): array {
    if(count($rows)<1||count($rows)>self::LIMIT)throw new \InvalidArgumentException('Selecteer maximaal 20 bestanden per keer.');
    if($root===''||!is_dir($root)||!is_writable($root)||is_link($root))throw new \RuntimeException('Private opslag ontbreekt.');
    $lockPath=$root.'/.finance-upload.lock';
    if(is_link($lockPath)||file_exists($lockPath)&&!is_file($lockPath))throw new \RuntimeException('Uploadslot ongeldig.');
    $lock=fopen($lockPath,'c+b');if($lock===false)throw new \RuntimeException('Uploadslot niet beschikbaar.');
    try{
      if(!chmod($lockPath,0600)||!flock($lock,LOCK_EX))throw new \RuntimeException('Uploadslot niet beschikbaar.');
      $results=[];foreach($rows as $file){
        $name=is_string($file['name']??null)?substr(basename(str_replace('\\','/',$file['name'])),0,200):'Onbekend bestand';
        $tmp=$file['tmp_name']??null;$size=$file['size']??null;
        $result=['name'=>$name,'status'=>'error','message'=>'Ongeldig bestand (maximaal 10 MB).'];
        if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($tmp)||!is_int($size)||$size<1||$size>10*1024*1024||!$isUploaded($tmp)||filesize($tmp)!==$size){$results[]=$result;continue;}
        $types=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'];
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        if(!isset($types[$mime])){$result['message']='Alleen PDF, JPG en PNG toegestaan.';$results[]=$result;continue;}
        $hash=hash_file('sha256',$tmp);
        if($hash===false){$result['message']='Bestandscontrole mislukt.';$results[]=$result;continue;}
        $source=$file['source']??null;
        if($source!==null&&(!is_array($source)||!is_string($source['sha256']??null)||!hash_equals($hash,$source['sha256']))){$result['message']='Broncontrole mislukt.';$results[]=$result;continue;}
        $duplicate=self::duplicate($root,$actor,$hash);
        if($duplicate!==null){$results[]=['name'=>$name,'status'=>'duplicate','message'=>'Identiek privéconcept bestaat al.','id'=>$duplicate];continue;}
        if($exclusiveHash&&self::duplicate($root,null,$hash)!==null){$results[]=['name'=>$name,'status'=>'duplicate_other','message'=>'Document bestaat al in de verwerking.'];continue;}
        $filename=bin2hex(random_bytes(24)).'.'.$types[$mime];$destination=$root.'/'.$filename;
        $id=bin2hex(random_bytes(16));$meta=$root.'/'.$id.'.json';$temp=null;
        try{
          if(!$move($tmp,$destination)||!chmod($destination,0600)||!hash_equals($hash,(string)hash_file('sha256',$destination)))throw new \RuntimeException('Upload niet opgeslagen.');
          $record=['id'=>$id,'file'=>$filename,'mime'=>$mime,'sha256'=>$hash,'created_at'=>gmdate('c'),'operator_id'=>$actor,'status'=>'uploaded_not_processed','original_name'=>$name];
          if($source!==null)$record['source']=$source;
          $temp=tempnam($root,'.finance-meta-');
          if($temp===false||!chmod($temp,0600)||file_put_contents($temp,json_encode($record,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),LOCK_EX)===false||!rename($temp,$meta))throw new \RuntimeException('Conceptregistratie mislukt.');
          $results[]=['name'=>$name,'status'=>'stored','message'=>'Concept opgeslagen.','id'=>$id];
        }catch(\Throwable $error){
          if(is_string($temp)&&is_file($temp))unlink($temp);
          if(is_file($destination))unlink($destination);
          $result['message']='Niet opgeslagen; probeer dit bestand opnieuw.';$results[]=$result;
        }
      }
      return $results;
    }finally{fclose($lock);}
  }
  private static function duplicate(string $root,?string $actor,string $hash): ?string {
    foreach(glob($root.'/*.json')?:[] as $path){
      if(is_link($path)||!is_file($path))continue;
      $id=basename($path,'.json');if(!preg_match('/^[a-f0-9]{32}$/D',$id))continue;
      $row=json_decode((string)file_get_contents($path),true);
      if(!is_array($row)||($row['id']??null)!==$id||($actor!==null&&(string)($row['operator_id']??'')!==$actor)||!is_string($row['sha256']??null)||!hash_equals($hash,$row['sha256']))continue;
      $name=$row['file']??null;if(!is_string($name)||!preg_match('/^[a-f0-9]{48}\.(pdf|jpg|png)$/D',$name))continue;
      $file=$root.'/'.$name;if(is_link($file)||!is_file($file))continue;
      $stored=hash_file('sha256',$file);if($stored!==false&&hash_equals($hash,$stored))return $id;
    }
    return null;
  }
}
