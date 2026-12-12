<?php
declare(strict_types=1);

namespace Brebo\Office\Maintenance;

use Brebo\Office\Documents\OfficeDocumentRegistry;
use Brebo\Office\Documents\OfficePrivateFileStorage;
use PDO;
use RuntimeException;

require_once __DIR__.'/OfficeMaintenanceAccess.php';
require_once dirname(__DIR__). '/Documents/OfficeDocumentRegistry.php';
require_once dirname(__DIR__). '/Documents/OfficePrivateFileStorage.php';

/** Byte-fixed copy of an internally recorded report, not external issuance or approval.
 * Canonical Office document registry, private original storage and the existing
 * building report snapshot are the only persistence paths.
 */
final class OfficeMaintenanceReportArchive
{
    private const SOURCE='maintenance_report_pdf';
    private const MAX_BYTES=32000000;

    public function __construct(private readonly PDO $db) {}

    public static function enabled():bool
    {
        return getenv('OFFICE_BASE_PATH')==='/office-test'
            && getenv('OFFICE_TEST_MJOP_PDF_ARCHIVE_ENABLED')==='enabled';
    }

    private static function storage():OfficePrivateFileStorage
    {
        return new OfficePrivateFileStorage((string)(getenv('OFFICE_DOCUMENT_STORAGE_ROOT')?:''));
    }

    private static function identity(array $snapshot,int $buildingId):string
    {
        $id=$snapshot['report_id']??null;
        if(!is_string($id)||!preg_match('/^MJOP-[0-9]{8}-[a-f0-9]{16}$/D',$id)
            ||(int)($snapshot['building']['id']??0)!==$buildingId
            ||($snapshot['status']??null)!=='vastgesteld'){
            throw new RuntimeException('Invalid recorded maintenance report identity.');
        }
        return $id;
    }

    /** Must run in the dossier issue transaction, after the building row is locked.
     * Failure rolls back both report snapshot and document registration. Private
     * content-addressed originals can remain unreferenced after rollback.
     */
    public function store(int $actor,int $buildingId,array $snapshot,string $bytes):array
    {
        if(!self::enabled()||!$this->db->inTransaction())throw new RuntimeException('Maintenance PDF archive unavailable.');
        (new OfficeMaintenanceAccess($this->db))->require($actor,$buildingId,true);
        $id=self::identity($snapshot,$buildingId);
        $size=strlen($bytes);
        if($size<8||$size>self::MAX_BYTES||!str_starts_with($bytes,'%PDF-'))throw new RuntimeException('Invalid maintenance PDF size or content.');
        $q=$this->db->prepare('SELECT 1 FROM office_document_sources WHERE source_system=? AND source_external_id=? LIMIT 1');
        $q->execute([self::SOURCE,$id]);
        if($q->fetchColumn()!==false)throw new RuntimeException('Maintenance PDF archive identity already exists.');
        $temporary=tempnam(sys_get_temp_dir(),'office-mjop-');
        if($temporary===false)throw new RuntimeException('Maintenance PDF temporary file unavailable.');
        try{
            if(!chmod($temporary,0600)||file_put_contents($temporary,$bytes,LOCK_EX)!==$size)throw new RuntimeException('Maintenance PDF write failed.');
            $stored=self::storage()->put($temporary);
            if(!hash_equals(hash('sha256',$bytes),$stored['sha256'])||$stored['size']!==$size)throw new RuntimeException('Maintenance PDF archive integrity failed.');
            $registry=new OfficeDocumentRegistry($this->db);
            $document=$registry->register($stored,'Onderhoudsrapport '.$id,$id.'.pdf','application/pdf',self::SOURCE,$id);
            $registry->attachContext($document,'building',(string)$buildingId,'durable');
            return ['version'=>1,'document_id'=>$document,'sha256'=>$stored['sha256'],'byte_size'=>$size];
        }finally{
            @unlink($temporary);
        }
    }

    /** Snapshot digest must already have been checked by the repository. Never
     * regenerate a missing or altered archived file, and never broaden its ACL.
     */
    public function read(int $actor,int $buildingId,array $snapshot):string
    {
        (new OfficeMaintenanceAccess($this->db))->require($actor,$buildingId);
        $id=self::identity($snapshot,$buildingId);
        $a=$snapshot['pdf_archive']??null;
        if(!is_array($a)||($a['version']??null)!==1||!is_int($a['document_id']??null)||$a['document_id']<1
            ||!is_string($a['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$a['sha256'])
            ||!is_int($a['byte_size']??null)||$a['byte_size']<8||$a['byte_size']>self::MAX_BYTES){
            throw new RuntimeException('Invalid maintenance PDF archive metadata.');
        }
        $q=$this->db->prepare("SELECT o.sha256,o.storage_provider,o.storage_key,o.byte_size
            FROM office_documents d
            JOIN office_document_originals o ON o.id=d.original_id
            JOIN office_document_sources s ON s.document_id=d.id
            WHERE d.id=? AND d.lifecycle_status='active' AND d.mime_type='application/pdf'
              AND d.original_filename=? AND s.source_system=? AND s.source_external_id=?
              AND EXISTS(SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                  AND c.context_type='building' AND c.context_id=? AND c.relation_role='durable')
              AND NOT EXISTS(SELECT 1 FROM office_document_contexts c WHERE c.document_id=d.id
                  AND NOT(c.context_type='building' AND c.context_id=?))");
        $q->execute([$a['document_id'],$id.'.pdf',self::SOURCE,$id,(string)$buildingId,(string)$buildingId]);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $key='originals/'.substr($a['sha256'],0,2).'/'.$a['sha256'];
        if(count($rows)!==1||$rows[0]['storage_provider']!=='office_private'
            ||$rows[0]['storage_key']!==$key||(int)$rows[0]['byte_size']!==$a['byte_size']
            ||!hash_equals($a['sha256'],$rows[0]['sha256']))throw new RuntimeException('Maintenance PDF archive link integrity failed.');
        $path=self::storage()->authorizedPath($key);
        if(filesize($path)!==$a['byte_size'])throw new RuntimeException('Maintenance PDF archive size changed.');
        $bytes=file_get_contents($path,false,null,0,self::MAX_BYTES+1);
        if(!is_string($bytes)||strlen($bytes)!==$a['byte_size']||!hash_equals($a['sha256'],hash('sha256',$bytes))
            ||!str_starts_with($bytes,'%PDF-'))throw new RuntimeException('Maintenance PDF archive bytes changed.');
        return $bytes;
    }
}
