<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportPhotoResolver;
use Brebo\Office\Documents\OfficeReportAnnotation;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportPhotoResolver',
    'OfficeReportAnnotation'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

function denied(string $label,Closure $call):void {
    $blocked=false;

    try {
        $call();
    } catch (RuntimeException|InvalidArgumentException $error) {
        $blocked=true;
    }

    check($label,$blocked);
}

$path=tempnam(sys_get_temp_dir(),'brebo-photo-');

if ($path===false) {
    throw new RuntimeException('TEMP FAIL');
}

try {
    $image=imagecreatetruecolor(100,80);
    imagefill($image,0,0,imagecolorallocate($image,255,255,255));
    imagepng($image,$path);
    imagedestroy($image);

    $gate=new OfficeReportContextGate(
        static fn($actor,$type,$id,$action):bool =>
            $actor==='7'
            && $type==='project'
            && $id==='12'
            && $action==='read'
    );

    $calls=0;

    $resolver=new OfficeReportPhotoResolver(
        $gate,
        static function($actor,$project,$document)
            use ($path,&$calls):array {
            $calls++;

            if ($actor!==7 || $project!==12 || $document!==21) {
                throw new RuntimeException('document_not_found');
            }

            return [
                'path'=>$path,
                'mime_type'=>'image/png'
            ];
        }
    );

    $photo=$resolver->resolve('7','project','12','21');

    check('PHOTO_AUTHORIZED',$photo['document_id']==='21');
    check('PHOTO_DIMENSIONS',$photo['width']===100 && $photo['height']===80);
    check('PHOTO_INTEGRITY',$photo['sha256']===hash_file('sha256',$path));

    denied('OTHER_ACTOR_BLOCKED',
        fn()=>$resolver->resolve('8','project','12','21'));

    denied('OTHER_PROJECT_BLOCKED',
        fn()=>$resolver->resolve('7','project','13','21'));

    denied('DEAL_CONTEXT_BLOCKED',
        fn()=>$resolver->resolve('7','deal','12','21'));

    check('NO_UNAUTHORIZED_STORAGE_ACCESS',$calls===1);

    denied('OTHER_DOCUMENT_BLOCKED',
        fn()=>$resolver->resolve('7','project','12','22'));

    denied('PATH_INJECTION_BLOCKED',
        fn()=>$resolver->resolve('7','project','12','../../file'));

    file_put_contents($path,'not an image');

    denied('INVALID_IMAGE_BLOCKED',
        fn()=>$resolver->resolve('7','project','12','21'));

    $marker=OfficeReportAnnotation::marker(
        ['x'=>'25,5','y'=>'75'],1
    );

    check('MARKER_X',$marker['x_millionths']===255000);
    check('MARKER_Y',$marker['y_millionths']===750000);
    check('MARKER_NUMBER',$marker['restpoint_id']===1);

    foreach ([-1,101,'abc',null] as $i=>$value) {
        denied('INVALID_COORDINATE_'.$i,
            fn()=>OfficeReportAnnotation::marker(
                ['x'=>$value,'y'=>50],1
            ));
    }
} finally {
    @unlink($path);
}

echo "REPORT_PHOTO_RESOLVER=PASS\n";
