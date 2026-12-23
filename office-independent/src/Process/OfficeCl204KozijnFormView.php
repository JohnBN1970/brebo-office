<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnFields.php';

final class OfficeCl204KozijnFormView
{
    private static function e(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }

    private static function field(
        string $name,
        string $key,
        mixed $value
    ): string {
        if (in_array($key, [
            'schets_binnen', 'schets_buiten',
            'handtekening', 'situatieschets'
        ], true)) {
            $title = match ($key) {
                'handtekening' => 'Handtekening',
                'situatieschets' => 'Situatieschets gebouw en bereikbaarheid',
                'schets_binnen' => 'Schets binnenaanzicht',
                default => 'Schets buitenaanzicht',
            };

            return '<div data-kozijn-sketch>'
                .'<h4>'.self::e($title).'</h4>'
                .'<canvas width="640" height="'
                .($key === 'handtekening' ? '200' : '400')
                .'" '
                .($key === 'handtekening'
                    ? 'data-freehand ' : '')
                .'data-kozijn-canvas aria-label="'
                .self::e($title).'"></canvas>'
                .'<input type="hidden" data-kozijn-sketch-data '
                .'name="'.self::e($name).'" value="'
                .self::e((string)$value).'">'
                .'<button type="button" data-sketch-undo>'
                .'Ongedaan maken</button>'
                .'<button type="button" data-sketch-clear>'
                .'Schets wissen</button></div>';
        }

        $label = ucfirst(str_replace('_', ' ', $key));
        $type = str_ends_with($key, '_mm')
            ? 'number' : 'text';

        if (in_array($key, [
            'opnamedatum', 'datum_ondertekening'
        ], true)) {
            $type = 'date';
        } elseif ($key === 'email') {
            $type = 'email';
        } elseif ($key === 'telefoon') {
            $type = 'tel';
        }

        $options = match ($key) {
            'schets_aanzicht' => [
                'Binnenzijde', 'Buitenzijde', 'Beide'
            ],
            'akkoord_opname' => ['Ja', 'Nee'],
            'materiaal' => [
                'Kunststof', 'Aluminium', 'Hout',
                'Nog te bepalen'
            ],
            'beglazing' => [
                'HR++', 'Triple', 'Mat',
                'Figuurglas', 'Veiligheidsglas',
                'Advies nodig'
            ],
            'parkeren' => [
                'Eigen terrein', 'Openbaar',
                'Vergunning nodig'
            ],
            'aanvoerroute' => [
                'Voorzijde', 'Achterzijde',
                'Hijsen', 'Anders'
            ],
            'ondergrond' => ['Hard', 'Zacht'],
            'vensterbank' => [
                'Bestaand', 'Nieuw',
                'Niet van toepassing'
            ],
            'ladder', 'steiger', 'hoogwerker',
            'kraan', 'lift', 'stroom', 'water',
            'parkeervergunning', 'ventilatierooster',
            'hor', 'afsluitbare_kruk',
            'binnenafwerking' => [
                'Ja', 'Nee', 'Nog te bepalen'
            ],
            default => [],
        };

        $html = '<label>'.self::e($label);

        if ($options !== []) {
            $html .= '<select name="'.self::e($name).'">';
            $html .= '<option value="">Selecteer</option>';

            foreach ($options as $option) {
                $selected = $value === $option
                    ? ' selected' : '';

                $html .= '<option value="'
                    .self::e($option).'"'.$selected.'>'
                    .self::e($option).'</option>';
            }

            return $html.'</select></label>';
        }

        if (in_array($key, [
            'opmerkingen', 'bijzonderheden',
            'obstakels', 'beperkingen'
        ], true)) {
            return $html.'<textarea name="'
                .self::e($name).'">'
                .self::e((string)$value)
                .'</textarea></label>';
        }

        $html .= '<input type="'.$type.'" name="'
            .self::e($name).'" value="'
            .self::e((string)$value).'"';

        if ($type === 'number') {
            $html .= ' min="1" max="100000" step="1"';
        }

        return $html.'></label>';
    }

    public static function render(array $data = []): string
    {
        $sections = OfficeCl204KozijnFields::sections();

        $html = '<section class="office-kozijnopname">';
        $html .= '<h2>BREBO Kozijnopname</h2>';

        foreach ([
            'algemeen' => 'Project- en klantgegevens',
            'logistiek' => 'Bereikbaarheid en logistiek'
        ] as $section => $title) {
            $html .= '<fieldset><legend>'
                .self::e($title).'</legend>';

            foreach ($sections[$section] as $key) {
                $html .= self::field(
                    'kozijnopname['.$section.']['.$key.']',
                    $key,
                    $data[$section][$key] ?? ''
                );
            }

            $html .= '</fieldset>';
        }

        $positions = $data['kozijnen'] ?? [];

        if ($positions === []) {
            $positions = [[]];
        }

        $html .= '<h3>Kozijnposities</h3>';
        $html .= '<div data-kozijn-positions>';

        foreach (array_values($positions) as $index => $position) {
            $html .= '<fieldset data-kozijn-position><legend>Kozijn '
                .($index + 1).'</legend>';

            foreach ($sections['kozijn'] as $key) {
                $html .= self::field(
                    'kozijnopname[kozijnen]['
                    .$index.']['.$key.']',
                    $key,
                    $position[$key] ?? ''
                );
            }

            require_once __DIR__.'/OfficeCl204KozijnPhotoView.php';

            $html .= OfficeCl204KozijnPhotoView::render(
                (string)($position['positie'] ?? ''),
                $index
            );

            $html .= '<button type="button" data-kozijn-remove>'
                .'Kozijn verwijderen</button>';
            $html .= '</fieldset>';
        }

        $html .= '</div>';
        $html .= '<button type="button" data-kozijn-add>'
            .'+ Kozijn toevoegen</button>';
        $html .= '<fieldset><legend>'
            .'Ondertekening opname</legend>';
        $html .= '<p>Ondertekening bevestigt de opnamegegevens. '
            .'Dit is geen opdrachtverlening of offerteacceptatie.</p>';

        foreach ($sections['ondertekening'] as $key) {
            $html .= self::field(
                'kozijnopname[ondertekening]['.$key.']',
                $key,
                $data['ondertekening'][$key] ?? ''
            );
        }

        $html .= '</fieldset>';

        $html .= '<input type="hidden" '
            .'name="kozijnopname_complete" value="1">';
        $html .= '<input type="hidden" '
            .'name="kozijnopname_position_count" value="'
            .count($positions).'">';
        $html .= '<script src="/office-test/assets/office-kozijnopname.js" defer></script>';

        $html .= '<script src="/office-test/assets/office-kozijnsketch.js" defer></script>';

        $html .= '<script src="/office-test/assets/office-kozijntransport.js" defer></script>';

        return $html.'</section>';
    }
}
