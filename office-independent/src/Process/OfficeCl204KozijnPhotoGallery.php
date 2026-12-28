<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__
    . '/OfficeCl204KozijnPhotoEvidence.php';

final class OfficeCl204KozijnPhotoGallery
{
    private static function e(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    public static function render(
        array $data,
        int $buildingId = 0,
        int $opnameId = 0
    ): string
    {
        $positions = $data['kozijnopname']['kozijnen'] ?? [];
        $photos = $data['kozijn_fotobewijs'] ?? [];
        $categories = OfficeCl204KozijnPhotoEvidence::categories();

        if ($positions === []) {
            return '';
        }

        $html = '<section class="office-kozijn-gallery">';
        $html .= '<h3>Geregistreerd fotobewijs</h3>';

        foreach ($positions as $row) {
            $position = (string)($row['positie'] ?? '');

            if ($position === '') {
                continue;
            }

            $html .= '<fieldset><legend>Kozijn '
                . self::e($position)
                . '</legend>';

            $complete = 0;

            foreach ($categories as $category => $label) {
                $matches = array_values(array_filter(
                    $photos,
                    static fn(array $photo): bool =>
                        ($photo['positie'] ?? null) === $position
                        && ($photo['category'] ?? null) === $category
                        && (int)($photo['document_id'] ?? 0) > 0
                ));

                $count = count($matches);

                $html .= '<div class="office-kozijn-gallery-category">';
                $html .= '<strong>' . self::e($label)
                    . '</strong>';

                if ($count === 0) {
                    $html .= '<p>Nog geen fotobewijs</p>';
                } else {
                    $complete++;

                    $html .= '<p>' . $count
                        . ' foto(s) geregistreerd</p><ul>';

                    foreach ($matches as $photo) {

                        if ($buildingId > 0 && $opnameId > 0) {
                            $url = '/office-test/gebouwen?'
                                . http_build_query([
                                    'id'=>$buildingId,
                                    'opname_id'=>$opnameId,
                                    'cl204_photo'=>(int)$photo['document_id']
                                ]);

                            $html .= '<li><a href="'
                                . self::e($url)
                                . '" target="_blank" rel="noopener">'
                                . '<img src="'
                                . self::e($url)
                                . '" loading="lazy" decoding="async"'
                                . ' width="180" alt="'
                                . self::e($label)
                                . '"></a></li>';
                        }

                        $html .= '<li>Document #'
                            . (int)$photo['document_id']
                            . ' - revisie '
                            . (int)($photo['registered_revision'] ?? 0)
                            . '</li>';
                    }

                    $html .= '</ul>';
                }

                $html .= '</div>';
            }

            $html .= '<p>Fotocategorieen compleet: '
                . $complete . ' / '
                . count($categories) . '</p>';

            $html .= '</fieldset>';
        }

        return $html . '</section>';
    }
}
