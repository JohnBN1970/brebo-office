<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnPhotoEvidence.php';

final class OfficeCl204KozijnPhotoView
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
        string $position,
        int $index
    ): string {
        $html = '<section class="office-kozijn-photos" '
            .'data-kozijn-photos>';

        $html .= '<h4>Fotoregistratie</h4>';
        $html .= '<p>Fotobewijs wordt centraal '
            .'geregistreerd in Documenten.</p>';

        foreach (
            OfficeCl204KozijnPhotoEvidence::categories()
            as $category => $label
        ) {
            $id = 'kozijn-photo-'.$index.'-'.$category;

            $html .= '<div data-photo-category="'
                .self::e($category).'">';

            $html .= '<label for="'.self::e($id).'">'
                .self::e($label).'</label>';

            $html .= '<input type="file" '
                .'id="'.self::e($id).'" '
                .'accept="image/jpeg,image/png" '
                .'capture="environment" '
                .'data-kozijn-photo-input disabled>';

            $html .= '<button type="button" '
                .'data-kozijn-photo-upload disabled>'
                .'Foto toevoegen</button>';

            $html .= '<span data-photo-status>'
                .'Upload nog niet beschikbaar</span>';

            $html .= '</div>';
        }

        return $html.'</section>';
    }
}
