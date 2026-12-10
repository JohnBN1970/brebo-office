<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportWordRenderer;

foreach ([
    'OfficeReportAnnotation',
    'OfficeReportPhotoInstrument',
    'OfficeReportWordRenderer'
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

$draft=[
    'title'=>'Bouwkundige inspectie',
    'chapters'=>[
        [
            'title'=>'Gebreken',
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

$resolver=static function(string $id) use ($bytes):array {
    if ($id!=='21') {
        throw new RuntimeException('document_denied');
    }

    return ['bytes'=>$bytes];
};

$word=OfficeReportWordRenderer::render(
    $draft,1,$resolver
);

$path=tempnam(sys_get_temp_dir(),'brebo-word-photo-');

if ($path===false) {
    throw new RuntimeException('TEMP FAIL');
}

try {
    file_put_contents($path,$word);

    $zip=new ZipArchive();

    check('WORD_ZIP_VALID',$zip->open($path)===true);

    $xml=$zip->getFromName('word/document.xml');
    $rels=$zip->getFromName('word/_rels/document.xml.rels');
    $photo1=$zip->getFromName('word/media/photo-1.jpg');
    $photo2=$zip->getFromName('word/media/photo-2.jpg');

    check('FIRST_PHOTO_EMBEDDED',is_string($photo1));
    check('ANNOTATED_PHOTO_EMBEDDED',is_string($photo2));

    check('PHOTOS_DIFFERENT',
        hash('sha256',$photo1)!==hash('sha256',$photo2));

    check('FIRST_IMAGE_RELATION',
        str_contains($rels,'media/photo-1.jpg'));

    check('SECOND_IMAGE_RELATION',
        str_contains($rels,'media/photo-2.jpg'));

    check('DRAWING_COUNT',
        substr_count($xml,'<w:drawing>')===2);

    check('CAPTION_PRESENT',
        str_contains($xml,'Overzicht gevel'));

    check('DESCRIPTION_PRESENT',
        str_contains($xml,'Scheurvorming'));

    foreach ([$xml,$rels] as $i=>$content) {
        $dom=new DOMDocument();

        check('XML_VALID_'.$i,
            $dom->loadXML($content,LIBXML_NONET));
    }

    $zip->close();

    $denied=false;

    try {
        OfficeReportWordRenderer::render(
            $draft,1,
            static function(string $id):array {
                throw new RuntimeException('document_denied');
            }
        );
    } catch (RuntimeException $error) {
        $denied=$error->getMessage()==='document_denied';
    }

    check('UNAUTHORIZED_EXPORT_BLOCKED',$denied);

} finally {
    @unlink($path);
}

echo "REPORT_WORD_PHOTO=PASS\n";
