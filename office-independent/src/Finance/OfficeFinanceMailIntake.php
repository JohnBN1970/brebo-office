<?php
declare(strict_types=1);
namespace Brebo\Office\Finance;

use PDO;
use Brebo\Office\Documents\OfficePrivateFileStorage;
require_once __DIR__.'/OfficeFinanceAccess.php';
require_once __DIR__.'/OfficeFinanceUploadBatch.php';
require_once __DIR__.'/OfficeFinanceNativeSourceSchema.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';

/** Explicit handoff from authorized functional mail to existing private finance drafts. */
final class OfficeFinanceMailIntake {
  public function __construct(private readonly PDO $db){}
  private function requireAccess(string $actor):void {
    $access=new OfficeFinanceAccess($this->db,$actor);
    if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')!=='enabled'||!$access->allows()||!$access->allows('draft_edit'))throw new \DomainException('Zakelijke mailintake niet beschikbaar.');
  }
  private function query(string $actor,?int $id=null):array {
    $this->requireAccess($actor);
    $sql="SELECT att.id,att.message_id,att.filename,att.byte_size,att.sha256,att.private_storage_key,m.received_at,m.subject
      FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
      JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
      WHERE b.active=1 AND b.mailbox_type='functional'
      AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)
      AND att.content_type IN ('application/pdf','image/jpeg','image/png') AND att.byte_size BETWEEN 1 AND 10485760";
    $q=$this->db->prepare($sql.($id===null?' ORDER BY m.received_at DESC,att.id DESC LIMIT 50':' AND att.id=? LIMIT 1'));
    $q->execute($id===null?[$actor]:[$actor,$id]);return $q->fetchAll(PDO::FETCH_ASSOC);
  }
  public function candidates(string $actor):array {
    $rows=$this->query($actor);
    foreach($rows as &$row)unset($row['private_storage_key'],$row['sha256']);unset($row);
    return $rows;
  }
  public function import(string $actor,array $ids,string $root,?callable $automaticSourceCheck=null):array {
    $this->requireAccess($actor);
    if(!array_is_list($ids)||count($ids)<1||count($ids)>OfficeFinanceUploadBatch::LIMIT)throw new \InvalidArgumentException('Selecteer 1 tot 20 mailbijlagen.');
    $selected=[];
    foreach($ids as $raw){$id=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!is_int($id)||isset($selected[$id]))throw new \InvalidArgumentException('Ongeldige selectie van mailbijlagen.');$selected[$id]=true;}
    $storage=new OfficePrivateFileStorage((string)(getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT')?:''));
    $results=[];
    foreach(array_keys($selected) as $id){
      $rows=$this->query($actor,$id);
      if(count($rows)!==1){$results[]=['name'=>'Bijlage #'.$id,'status'=>'error','message'=>'Niet beschikbaar of niet toegestaan.'];continue;}
      $row=$rows[0];$name=(string)$row['filename'];
      try{
        if($automaticSourceCheck!==null&&!$automaticSourceCheck($id)){$results[]=['name'=>$name,'status'=>'error','message'=>'Automatische bronselectie niet meer geldig.'];continue;}
        if($automaticSourceCheck!==null||OfficeFinanceNativeSourceSchema::available($this->db)){
          // Do not create another private concept if this original is already registered.
          $known=$this->db->prepare('SELECT 1 FROM office_finance_invoice_documents WHERE sha256=? LIMIT 1');
          $known->execute([$row['sha256']]);
          if($known->fetchColumn()!==false){$results[]=['name'=>$name,'status'=>'duplicate_registered','message'=>'Document reeds geregistreerd.'];continue;}
        }
        $file=$storage->authorizedPath((string)$row['private_storage_key']);$size=(int)$row['byte_size'];$sha=(string)$row['sha256'];
        if(filesize($file)!==$size||!hash_equals($sha,(string)hash_file('sha256',$file)))throw new \RuntimeException('Mailbijlage-integriteit');
        $source=['kind'=>'functional_mail_attachment','attachment_id'=>$id,'message_id'=>(int)$row['message_id'],'sha256'=>$sha];
        if($automaticSourceCheck!==null)$source['automatic_intake']=true;
        $result=OfficeFinanceUploadBatch::store([['name'=>$name,'tmp_name'=>$file,'error'=>UPLOAD_ERR_OK,'size'=>$size,'source'=>$source]],$root,$actor,static fn(string $path):bool=>$path===$file&&is_file($path)&&!is_link($path),copy(...),$automaticSourceCheck!==null);
        $results[]=$result[0];
      }catch(\RuntimeException|\InvalidArgumentException $e){$results[]=['name'=>$name,'status'=>'error','message'=>'Bijlage niet opgeslagen; controleer bron en toegang.'];}
    }
    return $results;
  }
}
