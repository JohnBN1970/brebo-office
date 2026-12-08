<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPdfRenderer;

require_once __DIR__.'/../src/Documents/OfficePdfWriter.php';
require_once __DIR__.'/../src/Documents/OfficeReportPdfRenderer.php';

$draft=[
    'title'=>'Gevelinspectie',
    'chapters'=>[
        [
            'title'=>'Bevindingen',
            'blocks'=>[
                [
                    'type'=>'text',
                    'data'=>['text'=>'Inspectie uitgevoerd']
                ],
                [
                    'type'=>'risk_matrix',
                    'data'=>['probability'=>'3','impact'=>'4']
                ],
                [
                    'type'=>'cost_estimate',
                    'data'=>[
                        'quantity'=>'10',
                        'unit_price'=>'25'
                    ]
                ]
            ]
        ]
    ]
];

$pdf=OfficeReportPdfRenderer::render($draft,2);

foreach ([
    'PDF_HEADER'=>str_starts_with($pdf,'%PDF-1.4'),
    'PDF_EOF'=>str_contains($pdf,'%%EOF'),
    'PDF_PAGE_COUNT'=>str_contains($pdf,'/Count 3'),
    'PDF_TITLE'=>str_contains($pdf,'Gevelinspectie'),
    'PDF_TEXT'=>str_contains($pdf,'Inspectie uitgevoerd'),
    'PDF_RISK'=>str_contains($pdf,'12/25'),
    'PDF_COST'=>str_contains($pdf,'250,00'),
    'PDF_REVISION'=>str_contains($pdf,'revisie 2'),
    'PDF_CONCEPT'=>str_contains($pdf,'NIET DEFINITIEF VRIJGEGEVEN')
] as $label=>$ok) {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

echo "REPORT_PDF_RENDERER=PASS\n";
