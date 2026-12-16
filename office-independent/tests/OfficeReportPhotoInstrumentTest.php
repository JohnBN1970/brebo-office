<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPhotoInstrument;
use Brebo\Office\Documents\OfficeReportPdfRenderer;

foreach ([
    'OfficeReportAnnotation',
    'OfficeReportPhotoInstrument',
    'OfficePdfWriter',
    'OfficeReportPdfRenderer'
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

$hash=hash('sha256',$bytes);

$photo=['bytes'=>$bytes];

$result=OfficeReportPhotoInstrument::render(
    $photo,
    [
        ['x'=>25,'y'=>50],
        ['x'=>75,'y'=>25]
    ]
);

check('ORIGINAL_PRESERVED',
    hash('sha256',$photo['bytes'])===$hash);

check('ORIGINAL_HASH_RECORDED',
    $result['original_sha256']===$hash);

check('DERIVATIVE_HASH_RECORDED',
    $result['rendered_sha256']===hash('sha256',$result['bytes']));

check('TWO_MARKERS',$result['marker_count']===2);

check('JPEG_OUTPUT',
    getimagesizefromstring($result['bytes'])['mime']==='image/jpeg');

check('DIMENSIONS',
    $result['width']===400 && $result['height']===300);

$decoded=imagecreatefromstring($result['bytes']);

$pixel=imagecolorsforindex(
    $decoded,imagecolorat($decoded,92,150)
);

check('VISIBLE_RED_MARKER',
    $pixel['red']>$pixel['green']+50);

imagedestroy($decoded);

$denied=false;

try {
    OfficeReportPhotoInstrument::render(
        $photo,[['x'=>101,'y'=>50]]
    );
} catch (InvalidArgumentException $error) {
    $denied=true;
}

check('INVALID_MARKER_BLOCKED',$denied);

$draft=[
    'title'=>'Fotoinspectie',
    'chapters'=>[
        [
            'title'=>'Gebreken',
            'blocks'=>[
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

$pdf=OfficeReportPdfRenderer::render(
    $draft,1,
    static function(string $id) use ($photo):array {
        if ($id!=='21') {
            throw new RuntimeException('document_denied');
        }

        return $photo;
    }
);

check('PDF_IMAGE_EMBEDDED',
    str_contains($pdf,'/Subtype /Image'));

check('PDF_DESCRIPTION',
    str_contains($pdf,'Scheurvorming'));

check('PDF_VALID_HEADER',
    str_starts_with($pdf,'%PDF-1.4'));

echo "REPORT_PHOTO_INSTRUMENT=PASS\n";
