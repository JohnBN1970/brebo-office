<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPhotoHtml;

foreach ([
    'OfficeReportAnnotation',
    'OfficeReportPhotoInstrument',
    'OfficeReportPhotoHtml'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$image=imagecreatetruecolor(400,300);
imagefill($image,0,0,imagecolorallocate($image,220,220,220));

ob_start();
imagepng($image);
$bytes=ob_get_clean();

imagedestroy($image);

$html=OfficeReportPhotoHtml::render(
    ['bytes'=>$bytes],
    [['x'=>25,'y'=>50]],
    'Gevelinspectie',
    '<script>alert(1)</script>'
);

check('FIGURE_PRESENT',str_contains($html,'<figure'));
check('PHOTO_EMBEDDED',str_contains($html,'data:image/jpeg;base64,'));
check('CAPTION_PRESENT',str_contains($html,'Gevelinspectie'));
check('DESCRIPTION_ESCAPED',!str_contains($html,'<script>'));
check('NO_EXTERNAL_IMAGE',!str_contains($html,'src="http'));

preg_match(
    '/data:image\/jpeg;base64,([^"]+)/',
    $html,$match
);

$decoded=base64_decode($match[1],true);

check('VALID_EMBEDDED_IMAGE',
    is_string($decoded)
    && getimagesizefromstring($decoded)['mime']==='image/jpeg');

$denied=false;

try {
    OfficeReportPhotoHtml::render(
        ['bytes'=>$bytes],
        [['x'=>200,'y'=>50]]
    );
} catch (InvalidArgumentException $error) {
    $denied=true;
}

check('INVALID_MARKER_BLOCKED',$denied);

echo "REPORT_PHOTO_HTML=PASS\n";
