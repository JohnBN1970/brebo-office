<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeReportReadOnlyView.php';

$draft=['chapters'=>[
    ['title'=>'Inspectie','blocks'=>[
        ['type'=>'text','data'=>['text'=>'Gevelinspectie']],
        ['type'=>'text','data'=>['text'=>'<script>alert(1)</script>']]
    ]]
]];

$html=OfficeReportReadOnlyView::render($draft,3);

foreach ([
    'CONTENT_VISIBLE'=>str_contains($html,'Gevelinspectie'),
    'REVISION_VISIBLE'=>str_contains($html,'revisie 3'),
    'NO_EDITOR'=>!str_contains($html,'data-report-studio'),
    'NO_AUTOSAVE'=>!str_contains($html,'autosave.js'),
    'NO_BUTTONS'=>!str_contains($html,'<button'),
    'NO_SCRIPT_EXECUTION'=>!str_contains($html,'<script>'),
    'HTML_ESCAPED'=>str_contains($html,'&lt;script&gt;')
] as $label=>$ok) {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

echo "REPORT_READ_ONLY=PASS\n";
