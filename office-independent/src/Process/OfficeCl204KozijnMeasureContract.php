<?php
declare(strict_types=1);

namespace Brebo\Office\Process;

require_once __DIR__.'/OfficeCl204KozijnFields.php';
require_once __DIR__.'/OfficeCl204KozijnSubmission.php';
require_once __DIR__.'/OfficeCl204KozijnInput.php';

final class OfficeCl204KozijnMeasureContract
{
    public const VERSION = '1.0';

    public static function schema(): array
    {
        return [
            'contract'=>'brebo.measure.kozijnopname',
            'version'=>self::VERSION,
            'unit'=>'mm',
            'max_positions'=>200,
            'fields'=>OfficeCl204KozijnFields::sections(),
            'revision_required'=>true,
            'server_managed'=>[
                'kozijn_fotobewijs',
                'kozijn_ondertekenbewijs',
                'release',
                'observations'
            ]
        ];
    }

    public static function editable(
        array $data
    ): array {
        $schema=OfficeCl204KozijnFields::sections();
        $stored=$data['kozijnopname'] ?? [];

        $result=[];

        foreach ([
            'algemeen',
            'logistiek',
            'ondertekening'
        ] as $section) {

            $result[$section]=array_replace(
                array_fill_keys(
                    $schema[$section],''
                ),
                array_intersect_key(
                    $stored[$section] ?? [],
                    array_flip($schema[$section])
                )
            );
        }

        $result['kozijnen']=[];

        foreach (
            $stored['kozijnen'] ?? [] as $row
        ) {
            $result['kozijnen'][]=array_replace(
                array_fill_keys(
                    $schema['kozijn'],''
                ),
                array_intersect_key(
                    $row,
                    array_flip($schema['kozijn'])
                )
            );
        }

        if ($result['kozijnen']===[]) {
            $result['kozijnen'][]=array_fill_keys(
                $schema['kozijn'],''
            );
        }

        return $result;
    }

    public static function validate(
        array $payload
    ): array {
        $allowed=[
            'contract_version',
            'expected_revision',
            'kozijnopname'
        ];

        if (array_diff(
            array_keys($payload),$allowed
        )) {
            throw new \InvalidArgumentException(
                'Onbekende mobiele invoervelden'
            );
        }

        if (($payload['contract_version'] ?? '')
            !==self::VERSION) {
            throw new \InvalidArgumentException(
                'Onbekende Measure contractversie'
            );
        }

        $revision=
            $payload['expected_revision'] ?? null;

        if (!is_int($revision) || $revision<1) {
            throw new \InvalidArgumentException(
                'Geldige revisie verplicht'
            );
        }

        $form=$payload['kozijnopname'] ?? null;

        if (!is_array($form)
            || !is_array($form['kozijnen'] ?? null)) {
            throw new \InvalidArgumentException(
                'Ongeldige kozijnopname'
            );
        }

        if (array_diff(
            array_keys($form),
            [
                'algemeen',
                'logistiek',
                'kozijnen',
                'ondertekening'
            ]
        )) {
            throw new \InvalidArgumentException(
                'Onbekende opnamesectie'
            );
        }

        $json=json_encode(
            $form,
            JSON_THROW_ON_ERROR
        );

        if (strlen($json)>250000) {
            throw new \InvalidArgumentException(
                'Mobiele opname te groot'
            );
        }

        OfficeCl204KozijnSubmission::validate([
            'kozijnopname'=>$form,
            'kozijnopname_complete'=>'1',
            'kozijnopname_position_count'=>
                (string)count($form['kozijnen'])
        ]);

        OfficeCl204KozijnInput::parse($form);

        return [
            'revision'=>$revision,
            'form'=>$form
        ];
    }
}
