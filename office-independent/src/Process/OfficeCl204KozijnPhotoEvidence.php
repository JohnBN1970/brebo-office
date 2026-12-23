<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

use Brebo\Office\Documents\OfficeDocumentContextLinks;
use InvalidArgumentException;

final class OfficeCl204KozijnPhotoEvidence
{
    public static function categories(): array
    {
        return [
            'buitenzijde' => 'Buitenzijde kozijn',
            'binnenzijde' => 'Binnenzijde kozijn',
            'detail_onderhoek' => 'Detail onderhoek',
            'bereikbaarheid' => 'Bereikbaarheid en aanvoer',
        ];
    }

    public static function title(
        int $opnameId,
        string $position,
        string $category
    ): string {
        $position = trim($position);

        if (
            $opnameId < 1
            || $position === ''
            || strlen($position) > 80
            || !isset(self::categories()[$category])
        ) {
            throw new InvalidArgumentException(
                'Ongeldige fotoregistratie'
            );
        }

        return sprintf(
            'Kozijnopname %d - %s - %s',
            $opnameId,
            $position,
            self::categories()[$category]
        );
    }

    public static function documentEntry(
        int $buildingId
    ): string {
        if ($buildingId < 1) {
            throw new InvalidArgumentException(
                'Ongeldig gebouw'
            );
        }

        return OfficeDocumentContextLinks::newDocument(
            'building',
            (string)$buildingId
        );
    }
}
