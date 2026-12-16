<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportPhotoFactory
{
    public static function create(
        \PDO $db,
        OfficeReportContextGate $gate,
        string $storageRoot
    ): OfficeReportPhotoResolver {
        $storage=new OfficePrivateFileStorage($storageRoot);

        $documents=new OfficeProjectDocumentService(
            $db,
            $storage,
            new OfficeDocumentRegistry($db),
            new \Brebo\Office\Project\OfficeNativeProjectAccess($db)
        );

        return new OfficeReportPhotoResolver(
            $gate,
            \Closure::fromCallable(
                [$documents,'authorizedDownload']
            )
        );
    }

    public static function requiresPhotos(array $draft): bool
    {
        foreach ($draft['chapters']??[] as $chapter) {
            foreach ($chapter['blocks']??[] as $block) {
                if (in_array(
                    $block['type']??'',
                    ['photo','annotation'],
                    true
                )) {
                    return true;
                }
            }
        }

        return false;
    }
}
