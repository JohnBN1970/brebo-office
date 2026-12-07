<?php
declare(strict_types=1);

require_once __DIR__.'/../src/Documents/OfficeReportTemplates.php';
require_once __DIR__.'/../src/Documents/OfficeReportLibraryView.php';

$reports=[
    ['report_id'=>'inspectie','revision'=>3,'updated_at'=>'2026-12-07'],
    ['report_id'=>'advies','revision'=>1,'updated_at'=>'2026-12-07']
];

$edit=OfficeReportLibraryView::render($reports,'project','12',true,str_repeat('a',64));
$read=OfficeReportLibraryView::render($reports,'project','12',false);
$empty=OfficeReportLibraryView::render([],'deal','15',true,str_repeat('a',64));

foreach ([
    'REPORTS_VISIBLE'=>str_contains($edit,'inspectie')
        && str_contains($edit,'advies'),
    'CREATE_AVAILABLE'=>str_contains($edit,'Nieuwe rapportage'),
    'CREATE_FORM'=>str_contains($edit,'method="post"'),
    'CSRF_PRESENT'=>str_contains($edit,'name="csrf"'),
    'TEMPLATE_SELECTION'=>str_contains($edit,'name="report_type"'),
    'READ_ONLY_NO_CREATE'=>!str_contains($read,'Nieuwe rapportage'),
    'PROJECT_LINK'=>str_contains($edit,'context=project&amp;id=12'),
    'DEAL_LINK'=>str_contains($empty,'context=deal&amp;id=15'),
    'EMPTY_LIBRARY'=>str_contains($empty,'0 rapportages'),
    'EXISTING_REPORT_LINK'=>str_contains($read,'report=inspectie')
] as $label=>$ok) {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

echo "REPORT_LIBRARY_VIEW=PASS\n";
