<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportPhotoResolver;
use Brebo\Office\Documents\OfficeReportPhotoHandler;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportPhotoResolver',
    'OfficeReportPhotoHandler'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$path=tempnam(sys_get_temp_dir(),'brebo-photo-http-');

if ($path===false) {
    throw new RuntimeException('TEMP FAIL');
}

try {
    $image=imagecreatetruecolor(100,80);
    imagepng($image,$path);
    imagedestroy($image);

    $gate=new OfficeReportContextGate(
        static fn($actor,$type,$id,$action):bool =>
            $actor==='7'
            && $type==='project'
            && $id==='12'
            && $action==='read'
    );

    $resolver=new OfficeReportPhotoResolver(
        $gate,
        static function($actor,$project,$document) use ($path):array {
            if ($document!==21) {
                throw new RuntimeException('document_not_found');
            }

            return [
                'path'=>$path,
                'mime_type'=>'image/png'
            ];
        }
    );

    $handler=new OfficeReportPhotoHandler($resolver);

    $response=$handler->handle('7','project','12','21');

    check('PHOTO_HTTP_200',$response['status']===200);
    check('PHOTO_MIME',$response['headers']['Content-Type']==='image/png');
    check('PHOTO_NO_CACHE',$response['headers']['Cache-Control']==='private, no-store');
    check('PHOTO_NOSNIFF',$response['headers']['X-Content-Type-Options']==='nosniff');
    check('PHOTO_BYTES',$response['body']===file_get_contents($path));

    foreach ([
        ['8','project','12','21'],
        ['7','project','13','21'],
        ['7','deal','12','21'],
        ['7','project','12','22'],
        ['7','project','12','../../file']
    ] as $i=>$args) {
        $denied=$handler->handle(...$args);

        check('PHOTO_HTTP_DENIED_'.$i,
            $denied['status']===404
            && $denied['body']==='');
    }

    file_put_contents($path,'invalid image');

    check('CORRUPTED_IMAGE_DENIED',
        $handler->handle('7','project','12','21')['status']===404);

} finally {
    @unlink($path);
}

echo "REPORT_PHOTO_HTTP_HANDLER=PASS\n";
