<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportPhotoManifest;

require_once __DIR__.'/../src/Documents/OfficeReportPhotoManifest.php';

function check(string $label,bool $ok):void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

function blocked(string $label,Closure $action):void {
    try {
        $action();
    } catch (RuntimeException $error) {
        check($label,true);
        return;
    }

    throw new LogicException($label.' FAIL');
}

$draft=[
    'chapters'=>[
        [
            'id'=>'chapter1',
            'blocks'=>[
                [
                    'id'=>'photo1',
                    'type'=>'photo',
                    'data'=>[
                        'document_id'=>'12',
                        'caption'=>'Gevel'
                    ]
                ],
                [
                    'id'=>'annotation1',
                    'type'=>'annotation',
                    'data'=>[
                        'document_id'=>'12',
                        'description'=>'Scheurvorming',
                        'x'=>25,
                        'y'=>40
                    ]
                ]
            ]
        ]
    ]
];

$original=static fn(string $id):string=>'photo-'.$id;

$manifest=OfficeReportPhotoManifest::capture(
    $draft,$original
);

check('TWO_MANIFEST_ENTRIES',count($manifest)===2);

check(
    'ORIGINAL_HASH_RECORDED',
    $manifest['photo1']['original_sha256']
    ===hash('sha256','photo-12')
);

check(
    'ANNOTATION_HASH_RECORDED',
    $manifest['annotation1']['block_sha256']
    !==$manifest['photo1']['block_sha256']
);

OfficeReportPhotoManifest::verify(
    $manifest,$draft,$original
);

check('UNCHANGED_PHOTOS_ACCEPTED',true);

blocked('REPLACED_PHOTO_BLOCKED',static function()
    use ($manifest,$draft):void {
        OfficeReportPhotoManifest::verify(
            $manifest,$draft,
            static fn(string $id):string=>'replacement-'.$id
        );
    }
);

$changed=$draft;
$changed['chapters'][0]['blocks'][1]['data']['x']=75;

blocked('CHANGED_ANNOTATION_BLOCKED',static function()
    use ($manifest,$changed,$original):void {
        OfficeReportPhotoManifest::verify(
            $manifest,$changed,$original
        );
    }
);

$removed=$draft;
array_pop($removed['chapters'][0]['blocks']);

blocked('REMOVED_PHOTO_BLOCKED',static function()
    use ($manifest,$removed,$original):void {
        OfficeReportPhotoManifest::verify(
            $manifest,$removed,$original
        );
    }
);

blocked('UNAVAILABLE_PHOTO_BLOCKED',static function()
    use ($draft):void {
        OfficeReportPhotoManifest::capture(
            $draft,
            static fn(string $id):string=>''
        );
    }
);

$invalid=$draft;
$invalid['chapters'][0]['blocks'][0]['data']['document_id']='../12';

blocked('INVALID_DOCUMENT_ID_BLOCKED',static function()
    use ($invalid,$original):void {
        OfficeReportPhotoManifest::capture(
            $invalid,$original
        );
    }
);

check(
    'TEXT_ONLY_REPORT_SUPPORTED',
    OfficeReportPhotoManifest::capture(
        ['chapters'=>[]],$original
    )===[]
);

echo "REPORT_PHOTO_MANIFEST=PASS\n";
