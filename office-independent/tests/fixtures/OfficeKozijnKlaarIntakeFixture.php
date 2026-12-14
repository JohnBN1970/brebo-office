<?php
declare(strict_types=1);

/** Fictitious source-neutral fixture shared only by existing CI tests. */
function officeKozijnKlaarFixture(): array
{
    return [
        'version' => 'kozijnklaar-intake-v1',
        'designs' => [
            ['id'=>1, 'product'=>'schuifpui', 'width_mm'=>3100, 'height_mm'=>2200,
             'material'=>'Kunststof', 'layout'=>'slide', 'color'=>'antraciet', 'quantity'=>2, 'location'=>'Woonkamer'],
            ['id'=>2, 'product'=>'deur', 'width_mm'=>1000, 'height_mm'=>2200,
             'material'=>'Hout', 'layout'=>'panel', 'color'=>'wit', 'quantity'=>1, 'location'=>'Entree'],
        ],
        'benefit' => [
            'version'=>'klikvoordeel-demo-v1',
            'answers'=>['dimensions'=>'yes', 'photos'=>'unknown', 'combined'=>null, 'flexible'=>'yes', 'clear'=>'no'],
        ],
        'situation'=>'Bestaande woning',
        'notes'=>"Fictieve test.\nGeen persoonsgegevens.",
    ];
}
