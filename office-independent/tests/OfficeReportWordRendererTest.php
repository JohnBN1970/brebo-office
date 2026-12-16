<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportWordRenderer;

require_once __DIR__.'/../src/Documents/OfficeReportWordRenderer.php';

$draft=[
    'title'=>'Gevelinspectie & advies',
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
                    'type'=>'risk_matrix',
                    'data'=>['probability'=>'3','impact'=>'4']
                ],
                [
                    'type'=>'cost_estimate',
                    'data'=>['quantity'=>'10','unit_price'=>'25']
                ]
            ]
        ]
    ]
];

$bytes=OfficeReportWordRenderer::render($draft,2);

$path=tempnam(sys_get_temp_dir(),'brebo-word-test-');

if ($path===false) throw new RuntimeException('TEMP FAIL');

try {
    file_put_contents($path,$bytes);

    $zip=new ZipArchive();

    if ($zip->open($path)!==true) {
        throw new RuntimeException('ZIP FAIL');
    }

    $xml=$zip->getFromName('word/document.xml');

    foreach ([
        '[Content_Types].xml',
        '_rels/.rels',
        'word/document.xml'
    ] as $name) {
        $content=$zip->getFromName($name);
        $dom=new DOMDocument();

        if (!is_string($content) || !$dom->loadXML($content,LIBXML_NONET)) {
            throw new RuntimeException($name.' INVALID');
        }

        echo $name." PASS\n";
    }

    $zip->close();

    foreach ([
        'WORD_TITLE'=>str_contains($xml,'Gevelinspectie &amp; advies'),
        'WORD_TEXT'=>str_contains($xml,'Inspectie uitgevoerd'),
        'WORD_TABLE'=>str_contains($xml,'<w:tbl>'),
        'WORD_RISK'=>str_contains($xml,'12/25'),
        'WORD_COST'=>str_contains($xml,'250,00'),
        'WORD_REVISION'=>str_contains($xml,'revisie 2'),
        'WORD_CONCEPT'=>str_contains($xml,'NIET DEFINITIEF VRIJGEGEVEN')
    ] as $label=>$ok) {
        if (!$ok) throw new RuntimeException($label.' FAIL');
        echo $label." PASS\n";
    }
} finally {
    @unlink($path);
}

echo "REPORT_WORD_RENDERER=PASS\n";
