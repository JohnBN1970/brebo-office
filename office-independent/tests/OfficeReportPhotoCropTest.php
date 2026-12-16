<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Documents/OfficeReportAnnotation.php';
require_once __DIR__.'/../src/Documents/OfficeReportPhotoInstrument.php';
require_once __DIR__.'/../src/Documents/OfficeReportPhotoHtml.php';
require_once __DIR__.'/../src/Documents/OfficeReportDraftValidator.php';
use Brebo\Office\Documents\OfficeReportPhotoInstrument;
use Brebo\Office\Documents\OfficeReportPhotoHtml;
use Brebo\Office\Documents\OfficeReportDraftValidator;

if (!extension_loaded('gd')) {
    fwrite(STDERR, "GD extension required for report photo crop regression\n");
    exit(1);
}
$source=imagecreatetruecolor(200,100);
$red=imagecolorallocate($source,220,0,0);
$blue=imagecolorallocate($source,0,0,220);
imagefilledrectangle($source,0,0,99,99,$red);
imagefilledrectangle($source,100,0,199,99,$blue);
ob_start();
imagepng($source);
$bytes=ob_get_clean();
imagedestroy($source);
$photo=['bytes'=>$bytes];
$crop=['left'=>50,'top'=>0,'right'=>100,'bottom'=>100];
$rendered=OfficeReportPhotoInstrument::render($photo,[['x'=>75,'y'=>50]],$crop);
if ($rendered['width']!==100 || $rendered['height']!==100 || $rendered['marker_count']!==1) {
    throw new RuntimeException('Cropped dimensions or annotation mismatch');
}
if ($rendered['original_sha256']!==hash('sha256',$bytes)) {
    throw new RuntimeException('Original photo modified');
}
$image=imagecreatefromstring($rendered['bytes']);
$pixel=imagecolorsforindex($image,imagecolorat($image,10,10));
imagedestroy($image);
if ($pixel['blue']<150 || $pixel['red']>100) {
    throw new RuntimeException('Wrong half of photo cropped');
}
$annotated=imagecreatefromstring($rendered['bytes']);
$center=imagecolorsforindex($annotated,imagecolorat($annotated,50,50));
imagedestroy($annotated);
if ($center['red']<100 || $center['green']>120 || $center['blue']>120) {
    throw new RuntimeException('Annotation was not repositioned into cropped image');
}
$outside=OfficeReportPhotoInstrument::render($photo,[['x'=>25,'y'=>50]],$crop);
$outsideImage=imagecreatefromstring($outside['bytes']);
$outsideCenter=imagecolorsforindex($outsideImage,imagecolorat($outsideImage,50,50));
imagedestroy($outsideImage);
if ($outsideCenter['blue']<150 || $outsideCenter['red']>100) {
    throw new RuntimeException('Annotation outside crop leaked into output');
}
$html=OfficeReportPhotoHtml::render($photo,[],'Foto','','medium',$crop);
if (!str_contains($html,'max-width:75%') || !str_contains($html,'data:image/jpeg;base64,')) {
    throw new RuntimeException('Print photo crop missing');
}
$draft=['schema_version'=>1,'status'=>'draft','chapters'=>[
    ['id'=>'chapter','title'=>'Test','blocks'=>[
        ['id'=>'photo','type'=>'photo','data'=>['document_id'=>'1','crop'=>$crop]]
    ]]
]];
OfficeReportDraftValidator::validate($draft);
foreach ([
    ['left'=>80,'top'=>0,'right'=>70,'bottom'=>100],
    ['left'=>0,'top'=>0,'right'=>101,'bottom'=>100],
    ['left'=>0.5,'top'=>0,'right'=>100,'bottom'=>100],
] as $invalid) {
    $draft['chapters'][0]['blocks'][0]['data']['crop']=$invalid;
    try {
        OfficeReportDraftValidator::validate($draft);
    } catch (InvalidArgumentException $e) {
        continue;
    }
    throw new RuntimeException('Invalid crop accepted');
}
echo "REPORT_PHOTO_CROP_PASS\n";
