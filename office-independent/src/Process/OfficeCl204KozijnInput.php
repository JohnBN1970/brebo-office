<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnFields.php';

final class OfficeCl204KozijnInput
{
    private static function fields(
        array $input,
        array $allowed
    ): array {
        if (array_diff(array_keys($input), $allowed)) {
            throw new \InvalidArgumentException(
                'Onbekende kozijnopnamevelden'
            );
        }

        $result = [];

        foreach ($allowed as $key) {
            $value = $input[$key] ?? '';

            if ($value === null) {
                $value = '';
            }

            if (!is_string($value) && !is_int($value)) {
                throw new \InvalidArgumentException(
                    'Ongeldige waarde: '.$key
                );
            }

            $value = trim((string)$value);

            $limit = in_array($key, [
                'schets_binnen', 'schets_buiten',
                'handtekening', 'situatieschets'
            ], true) ? 250000 : 4000;

            if (mb_strlen($value) > $limit) {
                throw new \InvalidArgumentException(
                    'Veld te lang: '.$key
                );
            }

            $result[$key] = $value;
        }

        return $result;
    }

    public static function parse(array $input): array
    {
        if (array_diff(array_keys($input), [
            'algemeen', 'logistiek', 'kozijnen', 'ondertekening'
        ])) {
            throw new \InvalidArgumentException(
                'Onbekende opnamesectie'
            );
        }

        $schema = OfficeCl204KozijnFields::sections();
        $result = [];

        foreach (['algemeen', 'logistiek'] as $section) {
            $values = $input[$section] ?? [];

            if (!is_array($values)) {
                throw new \InvalidArgumentException(
                    'Ongeldige opnamesectie'
                );
            }

            $result[$section] = self::fields(
                $values,
                $schema[$section]
            );
        }

        foreach ([
            'doorgang_breedte_mm',
            'doorgang_hoogte_mm',
            'werkhoogte_mm'
        ] as $key) {
            $value = $result['logistiek'][$key];

            if ($value !== '' && filter_var(
                $value,
                FILTER_VALIDATE_INT,
                ['options' => [
                    'min_range' => 1,
                    'max_range' => 100000
                ]]
            ) === false) {
                throw new \InvalidArgumentException(
                    'Ongeldige logistieke maat: '.$key
                );
            }
        }

        require_once __DIR__.'/OfficeCl204KozijnSketch.php';

        $situation = OfficeCl204KozijnSketch::normalize(
            $result['logistiek']['situatieschets']
        );

        $result['logistiek']['situatieschets'] =
            $situation === []
                ? ''
                : json_encode(
                    $situation,
                    JSON_THROW_ON_ERROR
                );

        $positions = $input['kozijnen'] ?? [];

        if (!is_array($positions) || count($positions) > 200) {
            throw new \InvalidArgumentException(
                'Ongeldige kozijnposities'
            );
        }

        $result['kozijnen'] = [];
        $used = [];

        foreach ($positions as $position) {
            if (!is_array($position)) {
                throw new \InvalidArgumentException(
                    'Ongeldige kozijnpositie'
                );
            }

            $position = self::fields(
                $position,
                $schema['kozijn']
            );

            if (count(array_filter(
                $position,
                static fn($v) => $v !== ''
            )) === 0) {
                continue;
            }

            require_once __DIR__.'/OfficeCl204KozijnSketch.php';

            foreach (['schets_binnen', 'schets_buiten'] as $key) {
                $lines = OfficeCl204KozijnSketch::normalize(
                    $position[$key]
                );

                $position[$key] = $lines === []
                    ? ''
                    : json_encode($lines, JSON_THROW_ON_ERROR);
            }

            $id = $position['positie'];

            if ($id === '') {
                throw new \InvalidArgumentException(
                    'Kozijnpositie ontbreekt'
                );
            }

            $unique = mb_strtolower($id);

            if (isset($used[$unique])) {
                throw new \InvalidArgumentException(
                    'Dubbele kozijnpositie: '.$id
                );
            }

            $used[$unique] = true;

            $result['kozijnen'][] =
                OfficeCl204KozijnFields::normalizeDimensions(
                    $position
                );
        }

        $signature = $input['ondertekening'] ?? [];

        if (!is_array($signature)) {
            throw new \InvalidArgumentException(
                'Ongeldige ondertekening'
            );
        }

        $signature = self::fields(
            $signature,
            $schema['ondertekening']
        );

        require_once __DIR__.'/OfficeCl204KozijnSketch.php';

        $lines = OfficeCl204KozijnSketch::normalize(
            $signature['handtekening']
        );

        if (!in_array(
            $signature['akkoord_opname'],
            ['', 'Ja', 'Nee'],
            true
        )) {
            throw new \InvalidArgumentException(
                'Ongeldige akkoordverklaring'
            );
        }

        if ($signature['akkoord_opname'] === 'Ja') {
            $date = \DateTimeImmutable::createFromFormat(
                '!Y-m-d',
                $signature['datum_ondertekening']
            );

            if (
                $signature['naam_ondertekenaar'] === ''
                || !$date
                || $date->format('Y-m-d')
                    !== $signature['datum_ondertekening']
                || $lines === []
            ) {
                throw new \InvalidArgumentException(
                    'Naam, datum en handtekening verplicht'
                );
            }
        } elseif ($lines !== []) {
            throw new \InvalidArgumentException(
                'Bevestig het akkoord bij de handtekening'
            );
        }

        $signature['handtekening'] = $lines === []
            ? ''
            : json_encode($lines, JSON_THROW_ON_ERROR);

        $result['ondertekening'] = $signature;

        return $result;
    }
}
