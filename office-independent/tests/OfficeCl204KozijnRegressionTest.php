<?php
declare(strict_types=1);

use Brebo\Office\Process\OfficeCl204KozijnFields;
use Brebo\Office\Process\OfficeCl204KozijnInput;
use Brebo\Office\Process\OfficeCl204KozijnTransport;
use Brebo\Office\Process\OfficeCl204KozijnSubmission;
use Brebo\Office\Process\OfficeCl204KozijnMeasureContract;
use Brebo\Office\Process\OfficeCl204KozijnPhotoEvidence;
use Brebo\Office\Process\OfficeCl204KozijnSketch;

$root=dirname(__DIR__).'/src/Process/';

foreach ([
    'OfficeCl204KozijnFields',
    'OfficeCl204KozijnSketch',
    'OfficeCl204KozijnInput',
    'OfficeCl204KozijnSubmission',
    'OfficeCl204KozijnTransport',
    'OfficeCl204KozijnMeasureContract',
    'OfficeCl204KozijnPhotoEvidence'
] as $class) {
    require_once $root.$class.'.php';
}

$count=0;

function check(bool $result,string $label):void {
    global $count;

    if (!$result) {
        throw new RuntimeException($label);
    }

    $count++;
    echo "PASS: ".$label.PHP_EOL;
}

function rejects(callable $action,string $label):void {
    try {
        $action();
    } catch (InvalidArgumentException|DomainException $e) {
        check(true,$label);
        return;
    }

    throw new RuntimeException(
        'Expected rejection: '.$label
    );
}

$sections=OfficeCl204KozijnFields::sections();

foreach ([
    'algemeen',
    'logistiek',
    'kozijn',
    'ondertekening',
    'fotocategorieen'
] as $section) {
    check(
        isset($sections[$section]),
        'Schema section '.$section
    );
}

$form=[
    'algemeen'=>array_fill_keys(
        $sections['algemeen'],''
    ),
    'logistiek'=>array_fill_keys(
        $sections['logistiek'],''
    ),
    'kozijnen'=>[
        array_fill_keys($sections['kozijn'],''),
        array_fill_keys($sections['kozijn'],'')
    ],
    'ondertekening'=>array_fill_keys(
        $sections['ondertekening'],''
    )
];

$form['algemeen']['klant']='BREBO test';
$form['logistiek']['situatieschets']='[]';

$form['kozijnen'][0]['positie']='K01';
$form['kozijnen'][0]['buiten_breedte_mm']='1250';
$form['kozijnen'][0]['buiten_hoogte_mm']='1500';

$form['kozijnen'][1]['positie']='K02';
$form['kozijnen'][1]['buiten_breedte_mm']='950';
$form['kozijnen'][1]['buiten_hoogte_mm']='1200';

$form['ondertekening']['akkoord_opname']='Nee';

$post=[
    'kozijnopname_json'=>json_encode(
        $form,JSON_THROW_ON_ERROR
    ),
    'kozijnopname_complete'=>'1',
    'kozijnopname_position_count'=>'2'
];

$decoded=OfficeCl204KozijnTransport::decode($post);

check(
    $decoded['kozijnopname']===$form,
    'Complete JSON form transport'
);

OfficeCl204KozijnSubmission::validate($decoded);

check(true,'Complete submission accepted');

$normalized=OfficeCl204KozijnInput::parse($form);

check(
    count($normalized['kozijnen'])===2,
    'Two window positions retained'
);

check(
    $normalized['kozijnen'][0]['buiten_breedte_mm']===1250,
    'Width normalized to millimetres'
);

check(
    $normalized['kozijnen'][1]['buiten_hoogte_mm']===1200,
    'Height normalized to millimetres'
);

$duplicate=$form;
$duplicate['kozijnen'][1]['positie']='K01';

rejects(
    fn()=>OfficeCl204KozijnInput::parse($duplicate),
    'Duplicate position rejected'
);

$invalid=$form;
$invalid['kozijnen'][0]['buiten_breedte_mm']='-10';

rejects(
    fn()=>OfficeCl204KozijnInput::parse($invalid),
    'Negative measurement rejected'
);

$invalid=$decoded;
$invalid['kozijnopname_position_count']='3';

rejects(
    fn()=>OfficeCl204KozijnSubmission::validate($invalid),
    'Incomplete submission rejected'
);

$invalid=$post;
$invalid['kozijnopname']=$form;

rejects(
    fn()=>OfficeCl204KozijnTransport::decode($invalid),
    'Ambiguous form transport rejected'
);

$invalid=$form;
$invalid['kozijnen'][0]['schets_binnen']='[
    {"x1":0,"y1":0,"x2":2,"y2":1}
]';

rejects(
    fn()=>OfficeCl204KozijnInput::parse($invalid),
    'Out-of-range sketch rejected'
);

$payload=[
    'contract_version'=>'1.0',
    'expected_revision'=>4,
    'kozijnopname'=>$form
];

OfficeCl204KozijnMeasureContract::validate($payload);

check(true,'Measure contract accepted');

$invalid=$payload;
$invalid['expected_revision']=0;

rejects(
    fn()=>OfficeCl204KozijnMeasureContract::validate($invalid),
    'Invalid Measure revision rejected'
);

check(
    count(OfficeCl204KozijnPhotoEvidence::categories())===4,
    'Four mandatory photo categories'
);

rejects(
    fn()=>OfficeCl204KozijnPhotoEvidence::title(
        23,'K01','unknown'
    ),
    'Unknown photo category rejected'
);

echo "KOZIJNOPNAME_REGRESSION_TESTS=".$count.PHP_EOL;
