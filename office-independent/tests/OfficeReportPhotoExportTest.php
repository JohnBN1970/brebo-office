<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPhotoFactory;

require_once __DIR__.'/../src/Documents/OfficeReportPhotoFactory.php';

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

foreach ([
    'text'=>false,
    'table'=>false,
    'chart'=>false,
    'photo'=>true,
    'annotation'=>true
] as $type=>$expected) {
    $draft=[
        'chapters'=>[
            [
                'blocks'=>[
                    ['type'=>$type,'data'=>[]]
                ]
            ]
        ]
    ];

    check(
        'PHOTO_REQUIREMENT_'.strtoupper($type),
        OfficeReportPhotoFactory::requiresPhotos($draft)===$expected
    );
}

check(
    'EMPTY_REPORT',
    !OfficeReportPhotoFactory::requiresPhotos([])
);

$route=file_get_contents(
    __DIR__.'/../public/office-report-studio.php'
);

check(
    'SECURE_FACTORY_CONNECTED',
    str_contains($route,'OfficeReportPhotoFactory::create(')
);

check(
    'PHOTO_CALLBACK_CONNECTED',
    str_contains($route,',$photoCallback)')
);

echo "REPORT_PHOTO_EXPORT_CONTRACT=PASS\n";
