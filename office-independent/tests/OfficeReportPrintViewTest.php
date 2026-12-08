<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeReportPrintView.php';

$draft=[
    'title'=>'Gevelinspectie <script>',
    'chapters'=>[
        [
            'title'=>'Bevindingen',
            'blocks'=>[
                [
                    'type'=>'text',
                    'data'=>['text'=>'Inspectie uitgevoerd']
                ],
                [
                    'type'=>'table',
                    'data'=>['rows'=>"Materiaal;Aantal\nSteen;20"]
                ],
                [
                    'type'=>'chart',
                    'data'=>['values'=>'10;20;30']
                ],
                [
                    'type'=>'risk_matrix',
                    'data'=>['probability'=>'3','impact'=>'4']
                ],
                [
                    'type'=>'cost_estimate',
                    'data'=>['quantity'=>'10','unit_price'=>'25']
                ],
                [
                    'type'=>'page_break',
                    'data'=>[]
                ]
            ]
        ]
    ]
];

$html=OfficeReportPrintView::render($draft,2);

foreach ([
    'COVER'=>str_contains($html,'report-cover'),
    'CONTENTS'=>str_contains($html,'Inhoudsopgave'),
    'REVISION'=>str_contains($html,'revisie 2'),
    'TEXT'=>str_contains($html,'Inspectie uitgevoerd'),
    'TABLE'=>str_contains($html,'<td>Steen</td>'),
    'CHART'=>str_contains($html,'report-print-bar'),
    'RISK'=>str_contains($html,'12/25'),
    'COST'=>str_contains($html,'250,00'),
    'PAGE_BREAK'=>str_contains($html,'report-page-break'),
    'XSS_ESCAPED'=>!str_contains($html,'<script>')
] as $label=>$ok) {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

echo "REPORT_PRINT_VIEW=PASS\n";
