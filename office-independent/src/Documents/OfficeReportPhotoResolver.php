<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportPhotoResolver
{
    public function __construct(
        private readonly OfficeReportContextGate $gate,
        private readonly \Closure $authorizedDownload
    ) {}

    public function resolve(
        string $actor,
        string $type,
        string $contextId,
        string $documentId
    ): array {
        $this->gate->requireAccess(
            $actor,$type,$contextId,'read'
        );

        if ($type!=='project') {
            throw new \RuntimeException(
                'report_photo_context_unsupported'
            );
        }

        if (!ctype_digit($documentId)
            || (int)$documentId<1
            || (string)(int)$documentId!==$documentId) {
            throw new \InvalidArgumentException(
                'invalid_report_document_id'
            );
        }

        $document=($this->authorizedDownload)(
            (int)$actor,
            (int)$contextId,
            (int)$documentId
        );

        if (!is_array($document)
            || !in_array(
                $document['mime_type']??null,
                ['image/jpeg','image/png'],
                true
            )) {
            throw new \RuntimeException(
                'report_photo_type_denied'
            );
        }

        $path=$document['path']??null;

        if (!is_string($path)
            || !is_file($path)
            || !is_readable($path)) {
            throw new \RuntimeException(
                'report_photo_unavailable'
            );
        }

        $size=filesize($path);

        if ($size===false || $size<1 || $size>16000000) {
            throw new \RuntimeException(
                'report_photo_size_denied'
            );
        }

        $bytes=file_get_contents(
            $path,false,null,0,16000001
        );

        if (!is_string($bytes)
            || strlen($bytes)>16000000) {
            throw new \RuntimeException(
                'report_photo_read_failed'
            );
        }

        $info=@getimagesizefromstring($bytes);

        if (!$info
            || $info['mime']!==$document['mime_type']
            || $info[0]*$info[1]>12000000) {
            throw new \RuntimeException(
                'report_photo_invalid'
            );
        }

        return [
            'document_id'=>$documentId,
            'mime_type'=>$info['mime'],
            'width'=>$info[0],
            'height'=>$info[1],
            'sha256'=>hash('sha256',$bytes),
            'bytes'=>$bytes
        ];
    }
}
