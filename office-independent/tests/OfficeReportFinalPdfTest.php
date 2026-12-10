<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPdfRenderer;

require_once __DIR__.'/../src/Documents/OfficePdfWriter.php';
require_once __DIR__.'/../src/Documents/OfficeReportPdfRenderer.php';

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$draft=[
    'schema_version'=>1,
    'status'=>'draft',
    'title'=>'Bouwkundig expertiserapport',
    'chapters'=>[
        [
            'id'=>'chapter-1',
            'title'=>'Bevindingen',
            'blocks'=>[
                [
                    'id'=>'block-1',
                    'type'=>'text',
                    'data'=>['text'=>'Gecontroleerde rapportage']
                ]
            ]
        ]
    ]
];

$concept=OfficeReportPdfRenderer::render($draft,3);

$final=OfficeReportPdfRenderer::render(
    $draft,3,null,'R2026-000001'
);

check('CONCEPT_PRESERVED',
    str_contains($concept,'CONCEPT')
);

check('FINAL_PDF_VALID',
    str_starts_with($final,'%PDF-')
);

check('REPORT_NUMBER_PRESENT',
    str_contains($final,'R2026-000001')
);

check('FINAL_STATUS_PRESENT',
    str_contains($final,'DEFINITIEF')
);

check('NO_CONCEPT_LABEL',
    !str_contains($final,'CONCEPT')
    && !str_contains($final,'Concept')
);

check('REVISION_PRESENT',
    str_contains($final,'revisie 3')
);

check('CONTENT_PRESERVED',
    str_contains($final,'Gecontroleerde rapportage')
);

try {
    OfficeReportPdfRenderer::render(
        $draft,3,null,'invalid'
    );

    throw new LogicException('INVALID_NUMBER_NOT_BLOCKED');

} catch (InvalidArgumentException $error) {
    check('INVALID_NUMBER_BLOCKED',true);
}

$draft['chapters'][0]['blocks'][]=[
    'id'=>'photo-1',
    'type'=>'photo',
    'data'=>['document_id'=>'12']
];

try {
    OfficeReportPdfRenderer::render(
        $draft,3,null,'R2026-000002'
    );

    throw new LogicException('MISSING_PHOTO_NOT_BLOCKED');

} catch (RuntimeException $error) {
    check('MISSING_PHOTO_RESOLVER_BLOCKED',
        $error->getMessage()==='photo_resolver_required'
    );
}

echo "REPORT_FINAL_PDF=PASS\n";
