<?php
declare(strict_types=1);
namespace Brebo\Office\Materials;

use PDO;
use DomainException;
use Brebo\Office\Documents\{OfficePrivateFileStorage,OfficeCompressedSource};

require_once __DIR__.'/OfficeMaterialAccess.php';
require_once dirname(__DIR__).'/Documents/OfficePrivateFileStorage.php';
require_once dirname(__DIR__).'/Documents/OfficeCompressedSource.php';
require_once __DIR__.'/MaterialSalesCataloguePreview.php';

/** Read from the existing functional-mail original with both mailbox and
 * materials rights. A forwarded sender/name is not supplier authorization.
 */
final class MaterialMailCatalogueSource
{
    private const GENERIC_EXTENSIONS=['csv','tsv','txt','xlsx','docx','pdf','jpg','jpeg','png','webp','heic','heif'];
    public function __construct(private readonly PDO $db){}
    private function access(string $actor):void
    {
        if(getenv('OFFICE_BASE_PATH')!=='/office-test'||getenv('OFFICE_NATIVE_MAIL_SCHEMA_VERIFIED')!=='enabled'
            ||getenv('OFFICE_MATERIALS_ENABLED')!=='enabled'||!preg_match('/^[1-9][0-9]{0,18}$/D',$actor))throw new DomainException('Zakelijke mailbron niet beschikbaar.');
        (new OfficeMaterialAccess($this->db))->requireImport($actor);
    }
    private function query(string $actor,string $extra,array $args,string $limit):array
    {
        $this->access($actor);
        $extensions=array_merge(['xml','zip','gz','gzip'],self::GENERIC_EXTENSIONS);
        $formats=implode(' OR ',array_map(static fn(string $ext):string=>"LOWER(att.filename) LIKE '%.".$ext."'", $extensions));
        $q=$this->db->prepare("SELECT att.id,att.message_id,att.filename,att.byte_size,att.sha256,att.private_storage_key,m.received_at,m.subject
            FROM office_mail_attachments att JOIN office_mail_messages m ON m.id=att.message_id
            JOIN office_mail_mailboxes b ON b.id=m.mailbox_id
            WHERE b.active=1 AND b.mailbox_type='functional'
            AND EXISTS(SELECT 1 FROM office_mail_mailbox_access x WHERE x.mailbox_id=b.id AND x.operator_id=? AND x.can_read=1)
            AND (".$formats.")
            ".$extra." ORDER BY m.received_at DESC,att.id DESC LIMIT ".$limit);
        $q->execute(array_merge([$actor],$args));return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function candidates(string $actor):array
    {
        $rows=$this->query($actor,'',[],'50');
        foreach($rows as&$row)unset($row['private_storage_key'],$row['sha256']);unset($row);
        return $rows;
    }
    private function resolve(string $actor,int $attachment,?string $entry):array
    {
        if($attachment<1)throw new DomainException('Kies een zakelijke mailbijlage.');
        $rows=$this->query($actor,'AND att.id=?',[$attachment],'1');
        if(count($rows)!==1)throw new DomainException('Bijlage niet beschikbaar of niet toegestaan.');
        $row=$rows[0];$size=(int)$row['byte_size'];
        if($size<1||$size>OfficeCompressedSource::MAX_BYTES)throw new DomainException('Bronbestand is groter dan 20 MB of ontbreekt.');
        $storage=new OfficePrivateFileStorage((string)(getenv('OFFICE_MAIL_ATTACHMENT_STORAGE_ROOT')?:''));
        $file=$storage->authorizedPath((string)$row['private_storage_key']);
        if(filesize($file)!==$size)throw new DomainException('Bijlagegrootte wijkt af.');
        $bytes=file_get_contents($file,false,null,0,OfficeCompressedSource::MAX_BYTES+1);
        if(!is_string($bytes)||strlen($bytes)!==$size||!hash_equals((string)$row['sha256'],hash('sha256',$bytes)))throw new DomainException('Bijlage-integriteit niet bevestigd.');
        $extension=strtolower(pathinfo($row['filename'],PATHINFO_EXTENSION));
        if(!in_array($extension,['zip','gz','gzip'],true)){
            if($entry!==null&&$entry!==$row['filename'])throw new DomainException('Onbekend bronbestand.');
            $archive=['status'=>'read','format'=>$extension,'entry'=>$row['filename'],'entries'=>[['name'=>$row['filename'],'size'=>$size]],
                'expanded_bytes'=>$size,'archive_bytes'=>$size,'archive_sha256'=>$row['sha256'],'entry_sha256'=>$row['sha256']];
        }else{
            $archive=(new OfficeCompressedSource())->read($row['filename'],$bytes,$entry);
            $bytes=$archive['bytes']??'';unset($archive['bytes']);
        }
        $result=['attachment_id'=>$attachment,'message_id'=>(int)$row['message_id'],'filename'=>$row['filename'],'archive'=>$archive];
        return [$result,$bytes];
    }

    private static function genericExtension(array $archive):bool
    {
        return ($archive['status']??'')==='read'
            && in_array(strtolower(pathinfo((string)$archive['entry'],PATHINFO_EXTENSION)),self::GENERIC_EXTENSIONS,true);
    }

    public function read(string $actor,int $attachment,?string $entry,int $page,?\Closure $consume=null):array
    {
        [$result,$bytes]=$this->resolve($actor,$attachment,$entry);
        $archive=$result['archive'];
        if($archive['status']==='selection_required')return $result;
        if(strtolower(pathinfo($archive['entry'],PATHINFO_EXTENSION))==='xml')
            return $result+['catalogue'=>(new MaterialSalesCataloguePreview())->read($bytes,$page,$consume)];
        if(self::genericExtension($archive))return $result+['generic_preview'=>true];
        return $result+['unsupported'=>'Bestand gelezen; inhoudstype vraagt een eigen Office-adapter.'];
    }

    private static function identity(array $result):array
    {
        $archive=$result['archive'];
        if(!self::genericExtension($archive))throw new DomainException('Gebruik voor XML de specifieke SALES-broncontrole. Andere niet-ondersteunde formaten blijven geblokkeerd.');
        return ['kind'=>'mail_attachment_preview','attachment_id'=>$result['attachment_id'],'entry'=>$archive['entry'],
            'archive_sha256'=>$archive['archive_sha256'],'sha256'=>$archive['entry_sha256'],
            'reference'=>'office:mail:attachment:'.$result['attachment_id'].':'.$archive['entry_sha256']];
    }

    private static function mime(string $filename,string $bytes):string
    {
        $ext=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
        $actual=(new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $allowed=match($ext){
            'csv','tsv','txt'=>['text/plain','text/csv','text/tab-separated-values'],
            'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip','application/x-zip','application/x-zip-compressed','application/octet-stream'],
            'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip','application/x-zip','application/x-zip-compressed','application/octet-stream'],
            'pdf'=>['application/pdf'],
            'jpg','jpeg'=>['image/jpeg'],
            'png'=>['image/png'],
            'webp'=>['image/webp'],
            'heic','heif'=>['image/heic','image/heif'],
            default=>[],
        };
        if(!is_string($actual)||!in_array($actual,$allowed,true)
            ||(in_array($ext,['xlsx','docx'],true)&&!str_starts_with($bytes,"PK\x03\x04")))
            throw new DomainException('Bestandstype komt niet betrouwbaar overeen met de gekozen bron.');
        return $actual;
    }

    /** Explicit recognition only: never called from a GET, no duplicate original
     * and no generic writer for received mail sources. */
    public function propose(string $actor,int $attachment,string $entry,string $archiveHash,string $entryHash,MaterialSourceReader $reader):array
    {
        [$result,$bytes]=$this->resolve($actor,$attachment,$entry);
        $source=self::identity($result);
        if(!hash_equals($source['archive_sha256'],$archiveHash)||!hash_equals($source['sha256'],$entryHash))
            throw new DomainException('Bron is gewijzigd. Controleer de oorspronkelijke bijlage opnieuw.');
        $filename=basename($source['entry']);
        $proposal=$reader->read($filename,self::mime($filename,$bytes),$bytes);
        $proposal['source']=$source;
        return $proposal;
    }

    /** Recheck rights and exact bytes before returning an existing proposal. */
    public function verifyProposal(string $actor,array $source):void
    {
        [$result]=$this->resolve($actor,(int)($source['attachment_id']??0),is_string($source['entry']??null)?$source['entry']:null);
        if(self::identity($result)!==$source)throw new DomainException('Bron is gewijzigd. Controleer de oorspronkelijke bijlage opnieuw.');
    }
}
