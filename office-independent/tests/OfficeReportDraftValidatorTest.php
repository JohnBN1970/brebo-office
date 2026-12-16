<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportDraftValidator;
use Brebo\Office\Documents\OfficeReportFactory;

foreach ([
    'OfficeReportTemplates',
    'OfficeReportFactory',
    'OfficeReportDraftValidator'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

$draft=OfficeReportFactory::create('Gevelinspectie','inspection');

OfficeReportDraftValidator::validate($draft);
echo "VALID_DRAFT PASS\n";

$legacy=[
    'schema_version'=>1,
    'status'=>'draft',
    'chapters'=>[]
];

OfficeReportDraftValidator::validate($legacy);
echo "LEGACY_DRAFT PASS\n";

$invalid=[];

$a=$draft;
$a['title']='';
$invalid['EMPTY_TITLE']=$a;

$a=$draft;
$a['report_type']='unknown';
$invalid['UNKNOWN_TYPE']=$a;

$a=$draft;
$a['chapters'][]=$a['chapters'][0];
$invalid['DUPLICATE_CHAPTER']=$a;

$a=$draft;
$a['chapters'][0]['blocks'][]=[
    'id'=>'block1',
    'type'=>'unknown',
    'data'=>[]
];
$invalid['UNKNOWN_BLOCK']=$a;

$a=$draft;
$a['chapters'][0]['blocks'][]=[
    'id'=>'block2',
    'type'=>'text',
    'data'=>'invalid'
];
$invalid['INVALID_BLOCK_DATA']=$a;

foreach ($invalid as $name=>$value) {
    $denied=false;
    try {
        OfficeReportDraftValidator::validate($value);
    } catch (InvalidArgumentException $error) {
        $denied=true;
    }

    if (!$denied) {
        throw new RuntimeException($name.' FAIL');
    }

    echo $name." PASS\n";
}

echo "REPORT_DRAFT_VALIDATOR=PASS\n";
