<?php
declare(strict_types=1);

foreach ([
    'OfficeReportAnnotation',
    'OfficeReportPhotoInstrument',
    'OfficeReportPhotoHtml',
    'OfficeReportPrintView'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$image=imagecreatetruecolor(400,300);

imagefill(
    $image,0,0,
    imagecolorallocate($image,220,220,220)
);

ob_start();
imagepng($image);
$bytes=ob_get_clean();

imagedestroy($image);

$draft=[
    'title'=>'Bouwkundige expertise',
    'chapters'=>[
        [
            'title'=>'Bevindingen',
            'blocks'=>[
                [
                    'type'=>'photo',
                    'data'=>[
                        'document_id'=>'21',
                        'caption'=>'Overzicht gevel'
                    ]
                ],
                [
                    'type'=>'annotation',
                    'data'=>[
                        'document_id'=>'21',
                        'description'=>'Scheurvorming',
                        'x'=>'25',
                        'y'=>'50'
                    ]
                ]
            ]
        ]
    ]
];

$calls=0;

$html=OfficeReportPrintView::render(
    $draft,3,
    static function(string $id) use ($bytes,&$calls):array {
        if ($id!=='21') {
            throw new RuntimeException('document_denied');
        }

        $calls++;

        return ['bytes'=>$bytes];
    }
);

check('TWO_AUTHORIZED_RESOLUTIONS',$calls===2);

check('TWO_EMBEDDED_PHOTOS',
    substr_count($html,'data:image/jpeg;base64,')===2);

check('CAPTION_PRESENT',
    str_contains($html,'Overzicht gevel'));

check('DESCRIPTION_PRESENT',
    str_contains($html,'Scheurvorming'));

check('REVISION_PRESENT',
    str_contains($html,'revisie 3'));

check('CONCEPT_PRESENT',
    str_contains($html,'Concept'));

check('NO_PLACEHOLDER',
    !str_contains($html,'Afbeeldingsreferentie:'));

check('NO_EXTERNAL_IMAGE',
    !str_contains($html,'src="http'));

$denied=false;

try {
    OfficeReportPrintView::render(
        $draft,3,
        static function(string $id):array {
            throw new RuntimeException('document_denied');
        }
    );
} catch (RuntimeException $error) {
    $denied=$error->getMessage()==='document_denied';
}

check('UNAUTHORIZED_PRINT_BLOCKED',$denied);

echo "REPORT_PRINT_PHOTO=PASS\n";
