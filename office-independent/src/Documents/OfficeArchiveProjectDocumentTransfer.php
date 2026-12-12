<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use Brebo\Office\Project\OfficeProjectDossier;
use Brebo\Office\Project\OfficeNativeProjectAccess;
use DomainException;
use PDO;

require_once __DIR__.'/OfficeArchiveBuildingApply.php';
require_once __DIR__.'/../Project/OfficeProjectDossier.php';

/** Exact prepared original -> existing immutable document registry. */
final class OfficeArchiveProjectDocumentTransfer
{
    public function __construct(private readonly PDO $db,private readonly OfficePrivateFileStorage $storage) {}

    public static function enabled(): bool
    {
        return OfficeArchiveBuildingApply::projectEnabled()
            && getenv('OFFICE_TEST_ARCHIVE_DOCUMENT_TRANSFER_ENABLED')==='enabled'
            && getenv('OFFICE_DOCUMENT_STORAGE_ROOT')!==false
            && getenv('OFFICE_DOCUMENT_STORAGE_ROOT')!=='';
    }

    /** Caller holds the source lock and the associated project/manage transaction. */
    public function transfer(int $actor,int $project,array $context): array
    {
        if (!self::enabled()||!$this->db->inTransaction()
            ||!(new OfficeNativeProjectAccess($this->db))->canManage($actor,$project))
            throw new DomainException('archive_document_transfer_forbidden');
        $doc=$context['document']??null;
        if (!is_array($doc)||($doc['candidate_id']??null)!==($context['dossier']['candidate_id']??null)
            ||!is_string($doc['path']??null)||!is_string($doc['filename']??null)||!is_string($doc['sha256']??null)
            ||!preg_match('/^[a-f0-9]{64}$/D',$doc['sha256'])||!is_file($doc['path'])||is_link($doc['path'])
            ||filesize($doc['path'])!==($doc['bytes']??null)||$doc['bytes']<1||$doc['bytes']>25*1024**2
            ||!hash_equals($doc['sha256'],(string)hash_file('sha256',$doc['path'])))
            throw new DomainException('archive_document_source_changed');
        $filename=$doc['filename'];
        $extension=strtolower(pathinfo($filename,PATHINFO_EXTENSION));
        $allowed=['pdf'=>'application/pdf','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png',
            'txt'=>'text/plain','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation','eml'=>'message/rfc822'];
        $mime=(new \finfo(FILEINFO_MIME_TYPE))->file($doc['path']);
        if ($filename===''||strlen($filename)>255||preg_match('/[\/\\\\\x00-\x1f\x7f]/',$filename)
            ||!isset($allowed[$extension])||$mime!==$allowed[$extension]||!OfficeProjectDossier::accepts('document',$mime))
            throw new DomainException('archive_document_format_not_supported');
        // One exact occurrence in one source archive. Different folder occurrences
        // preserve separate document identities while sharing immutable bytes.
        $source='v1:'.$context['archive_sha256'].':'.$doc['id'];
        $lock=$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=$this->db->prepare("SELECT d.id,d.original_filename,d.mime_type,d.lifecycle_status,o.sha256,o.byte_size,o.storage_key,o.storage_provider
            FROM office_document_sources s JOIN office_documents d ON d.id=s.document_id
            JOIN office_document_originals o ON o.id=d.original_id
            WHERE s.source_system='office_archive_project' AND s.source_external_id=? ORDER BY d.id LIMIT 2".$lock);
        $q->execute([$source]);$existing=$q->fetchAll(PDO::FETCH_ASSOC);
        if (count($existing)>1) throw new DomainException('archive_document_receipt_conflict');
        if ($existing!==[]) {
            $r=$existing[0];
            $q=$this->db->prepare('SELECT context_type,context_id FROM office_document_contexts WHERE document_id=?'.$lock);
            $q->execute([$r['id']]);$contexts=$q->fetchAll(PDO::FETCH_ASSOC);
            if ($r['lifecycle_status']!=='active'||$r['sha256']!==$doc['sha256']
                ||(int)$r['byte_size']!==$doc['bytes']||$r['mime_type']!==$mime||$r['original_filename']!==$filename
                ||$r['storage_provider']!=='office_private'||$contexts!==[['context_type'=>'project','context_id'=>(string)$project]])
                throw new DomainException('archive_document_receipt_conflict');
            $this->storage->authorizedPath($r['storage_key']);
            return ['state'=>'already_transferred','document_id'=>(string)$r['id'],'filename'=>$filename,'sha256'=>$doc['sha256']];
        }
        $stored=$this->storage->put($doc['path']);
        if ($stored['sha256']!==$doc['sha256']||$stored['size']!==$doc['bytes'])
            throw new DomainException('archive_document_source_changed');
        $registry=new OfficeDocumentRegistry($this->db);
        $id=$registry->register($stored,$filename,$filename,$mime,'office_archive_project',$source);
        $registry->attachContext($id,'project',(string)$project,'origin');
        return ['state'=>'transferred','document_id'=>(string)$id,'filename'=>$filename,'sha256'=>$doc['sha256']];
    }
}
