<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

final class OfficeCl204KozijnSketch
{
    public static function normalize(string $json): array
    {
        if ($json === '') {
            return [];
        }

        if (strlen($json) > 250000) {
            throw new \InvalidArgumentException(
                'Schets is te groot'
            );
        }

        $data = json_decode(
            $json,
            true,
            16,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($data) || !array_is_list($data)
            || count($data) > 1000) {
            throw new \InvalidArgumentException(
                'Ongeldige schets'
            );
        }

        $result = [];

        foreach ($data as $line) {
            if (!is_array($line)) {
                throw new \InvalidArgumentException(
                    'Ongeldige schetslijn'
                );
            }

            $item = [];

            foreach (['x1', 'y1', 'x2', 'y2'] as $key) {
                $value = $line[$key] ?? null;

                if ((!is_int($value) && !is_float($value))
                    || !is_finite((float)$value)
                    || $value < 0 || $value > 1) {
                    throw new \InvalidArgumentException(
                        'Ongeldige schetscoordinaten'
                    );
                }

                $item[$key] = round((float)$value, 5);
            }

            $result[] = $item;
        }

        return $result;
    }
}
