<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnFields
{
    public static function sections(): array
    {
        return [
            'algemeen' => [
                'opnamedatum',
                'opnemer',
                'klant',
                'adres',
                'telefoon',
                'email',
                'referentie',
            ],
            'logistiek' => [
                'parkeren',
                'parkeervergunning',
                'loopafstand',
                'aanvoerroute',
                'doorgang_breedte_mm',
                'doorgang_hoogte_mm',
                'werkhoogte_mm',
                'verdiepingen',
                'ladder',
                'steiger',
                'hoogwerker',
                'kraan',
                'ondergrond',
                'obstakels',
                'beperkingen',
                'lift',
                'lift_afmetingen',
                'stroom',
                'water',
                'afvoer',
                'containerlocatie',
                'opmerkingen',
                'situatieschets',
            ],
            'kozijn' => [
                'positie',
                'ruimte',
                'verdieping',
                'buiten_breedte_mm',
                'buiten_hoogte_mm',
                'binnen_breedte_mm',
                'binnen_hoogte_mm',
                'materiaal',
                'kleur_buiten',
                'kleur_binnen',
                'beglazing',
                'ventilatierooster',
                'hor',
                'afsluitbare_kruk',
                'vensterbank',
                'binnenafwerking',
                'bijzonderheden',
                'schets_aanzicht',
                'schets_schaal',
                'schets_binnen',
                'schets_buiten',
            ],
            'ondertekening' => [
                'naam_ondertekenaar',
                'datum_ondertekening',
                'akkoord_opname',
                'handtekening',
            ],
            'fotocategorieen' => [
                'buitenzijde',
                'binnenzijde',
                'detail_onderhoek',
                'bereikbaarheid',
            ],
        ];
    }

    public static function normalizeDimensions(
        array $position
    ): array {
        foreach ([
            'buiten_breedte_mm',
            'buiten_hoogte_mm',
            'binnen_breedte_mm',
            'binnen_hoogte_mm',
        ] as $field) {
            $value = $position[$field] ?? null;

            if ($value === null || $value === '') {
                $position[$field] = null;
                continue;
            }

            $number = filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => [
                    'min_range' => 1,
                    'max_range' => 100000,
                ]]
            );

            if ($number === false) {
                throw new \InvalidArgumentException(
                    'Ongeldige maat: '.$field
                );
            }

            $position[$field] = $number;
        }

        return $position;
    }
}
