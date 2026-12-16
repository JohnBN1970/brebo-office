<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

final class OfficeReportTemplates
{
    public const TEMPLATES = [
        'expertise'=>[
            'name'=>'Bouwkundige expertise',
            'chapters'=>[
                'Aanleiding','Onderzoek','Bevindingen',
                'Conclusie','Advies'
            ]
        ],
        'inspection'=>[
            'name'=>'Inspectierapport',
            'chapters'=>[
                'Objectgegevens','Inspectie',
                'Gebreken','Maatregelen'
            ]
        ],
        'advice'=>[
            'name'=>'Adviesrapport',
            'chapters'=>[
                'Vraagstelling','Analyse','Advies','Kosten'
            ]
        ],
        'survey'=>[
            'name'=>'Opnamerapport',
            'chapters'=>[
                'Gebouwgegevens','Bouwdelen',
                'Maatvoering','Foto’s'
            ]
        ],
        'handover'=>[
            'name'=>'Opleverrapport',
            'chapters'=>[
                'Werkzaamheden','Controles',
                'Restpunten','Oplevering'
            ]
        ],
        'free'=>[
            'name'=>'Vrije rapportage',
            'chapters'=>[]
        ]
    ];

    public static function all(): array
    {
        return self::TEMPLATES;
    }

    public static function get(string $type): array
    {
        if (!isset(self::TEMPLATES[$type])) {
            throw new \InvalidArgumentException(
                'invalid_report_template'
            );
        }

        return self::TEMPLATES[$type];
    }
}
