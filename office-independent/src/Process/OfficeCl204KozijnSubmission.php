<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnFields.php';

final class OfficeCl204KozijnSubmission
{
    private static function requireFields(
        mixed $values,
        array $expected,
        string $section
    ): void {
        if (!is_array($values)) {
            throw new \InvalidArgumentException(
                'Opnamesectie ontbreekt: '.$section
            );
        }

        if (array_diff($expected,array_keys($values))
            || array_diff(array_keys($values),$expected)) {
            throw new \InvalidArgumentException(
                'Onvolledige opnamesectie: '.$section
            );
        }
    }

    public static function validate(array $post): void
    {
        if (!array_key_exists('kozijnopname',$post)) {
            return;
        }

        if (($post['kozijnopname_complete'] ?? null)
            !=='1') {
            throw new \InvalidArgumentException(
                'Opname niet volledig ontvangen'
            );
        }

        $count = filter_var(
            $post['kozijnopname_position_count'] ?? null,
            FILTER_VALIDATE_INT,
            ['options'=>[
                'min_range'=>1,
                'max_range'=>200
            ]]
        );

        $data = $post['kozijnopname'];

        if ($count===false || !is_array($data)) {
            throw new \InvalidArgumentException(
                'Ongeldige opname-invoer'
            );
        }

        $schema = OfficeCl204KozijnFields::sections();

        foreach ([
            'algemeen',
            'logistiek',
            'ondertekening'
        ] as $section) {
            self::requireFields(
                $data[$section] ?? null,
                $schema[$section],
                $section
            );
        }

        $positions = $data['kozijnen'] ?? null;

        if (!is_array($positions)
            || !array_is_list($positions)
            || count($positions)!==$count) {
            throw new \InvalidArgumentException(
                'Niet alle kozijnposities ontvangen'
            );
        }

        foreach ($positions as $index=>$position) {
            self::requireFields(
                $position,
                $schema['kozijn'],
                'kozijn '.($index+1)
            );
        }
    }
}
