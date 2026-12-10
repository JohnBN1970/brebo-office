<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportPhotoHandler
{
    public function __construct(
        private readonly OfficeReportPhotoResolver $resolver
    ) {}

    public function handle(
        string $actor,
        string $type,
        string $contextId,
        string $documentId
    ): array {
        try {
            $photo=$this->resolver->resolve(
                $actor,$type,$contextId,$documentId
            );

            return [
                'status'=>200,
                'headers'=>[
                    'Content-Type'=>$photo['mime_type'],
                    'Content-Length'=>(string)strlen($photo['bytes']),
                    'Cache-Control'=>'private, no-store',
                    'X-Content-Type-Options'=>'nosniff',
                    'Content-Disposition'=>'inline'
                ],
                'body'=>$photo['bytes']
            ];
        } catch (\RuntimeException|\InvalidArgumentException $error) {
            return [
                'status'=>404,
                'headers'=>[
                    'Cache-Control'=>'private, no-store'
                ],
                'body'=>''
            ];
        }
    }
}
