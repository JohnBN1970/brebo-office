<?php
declare(strict_types=1);

use Brebo\Office\Process\OfficeProcessFormSchema;
use Brebo\Office\Process\OfficeProcessFormRepository;
use Brebo\Office\Process\OfficeCl204KozijnFields;
use Brebo\Office\Process\OfficeCl204KozijnInput;

$root=dirname(__DIR__).'/src/Process/';

foreach ([
    'OfficeProcessFormSchema',
    'OfficeProcessFormCatalog',
    'OfficeProcessFormContext',
    'OfficeProcessFormRepository',
    'OfficeCl204KozijnFields',
    'OfficeCl204KozijnSketch',
    'OfficeCl204KozijnInput'
] as $class) {
    require_once $root.$class.'.php';
}

$dsn=getenv('OFFICE_KOZIJN_TEST_DSN');

if (PHP_SAPI!=='cli'
    || !is_string($dsn)
    || !preg_match(
        '~^mysql:unix_socket=/tmp/brebo-kozijn-db\.[A-Za-z0-9]+/mariadb\.sock;dbname=office_kozijn_ci;charset=utf8mb4$~D',
        $dsn
    )) {
    throw new RuntimeException(
        'isolated_configuration_required'
    );
}

$db=new PDO(
    $dsn,
    (string)getenv('OFFICE_KOZIJN_TEST_USER'),
    (string)getenv('OFFICE_KOZIJN_TEST_PASSWORD'),
    [
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]
);

$count=0;

function check(bool $ok,string $label):void {
    global $count;

    if (!$ok) {
        throw new RuntimeException($label);
    }

    $count++;
    echo "PASS: ".$label.PHP_EOL;
}

check(
    $db->query('SELECT DATABASE()')->fetchColumn()
        ==='office_kozijn_ci',
    'Isolated kozijn database'
);

check(
    (int)$db->query(
        'SELECT @@skip_networking'
    )->fetchColumn()===1,
    'Network isolation'
);

foreach (OfficeProcessFormSchema::statements() as $sql) {
    $db->exec($sql);
}

$repo=new OfficeProcessFormRepository($db);

$fields=OfficeCl204KozijnFields::sections();

$form=[
    'algemeen'=>array_fill_keys(
        $fields['algemeen'],''
    ),
    'logistiek'=>array_fill_keys(
        $fields['logistiek'],''
    ),
    'kozijnen'=>[
        array_fill_keys($fields['kozijn'],'')
    ],
    'ondertekening'=>array_fill_keys(
        $fields['ondertekening'],''
    )
];

$form['algemeen']['klant']='BREBO fictieve opname';
$form['kozijnen'][0]['positie']='K01';
$form['kozijnen'][0]['buiten_breedte_mm']='1250';
$form['kozijnen'][0]['buiten_hoogte_mm']='1500';
$form['ondertekening']['akkoord_opname']='Nee';

$data=[
    'kozijnopname'=>OfficeCl204KozijnInput::parse($form)
];

/*
 * Resolve existing repository parameter names.
 * No repository implementation is replaced.
 */

function invokeRepository(
    object $repo,
    string $method,
    array $values
):mixed {
    $reflection=new ReflectionMethod($repo,$method);
    $args=[];

    foreach ($reflection->getParameters() as $parameter) {
        $name=strtolower($parameter->getName());

        if (array_key_exists($name,$values)) {
            $args[]=$values[$name];
        } elseif ($parameter->isDefaultValueAvailable()) {
            $args[]=$parameter->getDefaultValue();
        } else {
            throw new RuntimeException(
                'Unknown repository parameter: '
                .$method.'::'.$name
            );
        }
    }

    return $reflection->invokeArgs($repo,$args);
}

$values=[
    'code'=>'CL-204',
    'documentcode'=>'CL-204',
    'version'=>'1.0',
    'documentversion'=>'1.0',
    'contexttype'=>'building',
    'contextid'=>5,
    'buildingid'=>5,
    'actor'=>'7',
    'actorid'=>'7',
    'operatorid'=>'7',
    'actoroperatorid'=>'7',
    'data'=>$data,
    'payload'=>$data,
    'reason'=>'Fictieve kozijnopname acceptatie'
];

invokeRepository($repo,'create',$values);

$id=(int)$db->query(
    "SELECT id
     FROM office_process_form_instances
     WHERE document_code='CL-204'
       AND context_type='building'
       AND context_id=5"
)->fetchColumn();

check($id>0,'CL204 concept created');

$first=$repo->loadBuildingOpname(5,$id);

check(
    is_array($first)
    && (int)$first['revision']===1,
    'Initial revision loaded'
);

check(
    $first['data']['kozijnopname']['kozijnen'][0]
        ['buiten_breedte_mm']===1250,
    'Window measurement persisted'
);

check(
    $repo->loadBuildingOpname(999,$id)===null,
    'Different building cannot load opname'
);

$next=$first['data'];

$next['kozijnopname']['kozijnen'][0]
    ['buiten_breedte_mm']=1275;

$values['id']=$id;
$values['formid']=$id;
$values['opnameid']=$id;
$values['expectedrevision']=1;
$values['revision']=1;
$values['data']=$next;
$values['payload']=$next;
$values['reason']='Correctie kozijnbreedte';

invokeRepository(
    $repo,
    'reviseBuildingOpname',
    $values
);

$second=$repo->loadBuildingOpname(5,$id);

check(
    (int)$second['revision']===2,
    'Revision incremented'
);

check(
    $second['data']['kozijnopname']['kozijnen'][0]
        ['buiten_breedte_mm']===1275,
    'Updated measurement persisted'
);

$rejected=false;

try {
    invokeRepository(
        $repo,
        'reviseBuildingOpname',
        $values
    );
} catch (RuntimeException|DomainException $e) {
    $rejected=true;
}

check($rejected,'Stale revision rejected');

$events=$db->prepare(
    'SELECT revision,actor_operator_id,snapshot_json
     FROM office_process_form_events
     WHERE form_id=?
     ORDER BY revision'
);

$events->execute([$id]);

$history=$events->fetchAll(PDO::FETCH_ASSOC);

check(count($history)===2,'Two audit events');

check(
    (int)$history[0]['revision']===1
    && (int)$history[1]['revision']===2,
    'Revision history complete'
);

check(
    $history[1]['actor_operator_id']==='7',
    'Audit actor retained'
);

$db->beginTransaction();

$locked=$repo->lockBuildingOpname(5,$id);

check(
    is_array($locked)
    && (int)$locked['revision']===2,
    'Existing opname locked'
);

$values['expectedrevision']=2;
$values['revision']=2;
$values['data']=$locked['data'];
$values['data']['kozijnopname']['kozijnen'][0]
    ['buiten_breedte_mm']=1300;
$values['payload']=$values['data'];

invokeRepository(
    $repo,
    'reviseBuildingOpnameWithinTransaction',
    $values
);

check(
    $db->inTransaction(),
    'Outer transaction preserved'
);

$db->rollBack();

$after=$repo->loadBuildingOpname(5,$id);

check(
    (int)$after['revision']===2,
    'Rollback preserved revision'
);

check(
    $after['data']['kozijnopname']['kozijnen'][0]
        ['buiten_breedte_mm']===1275,
    'Rollback preserved measurement'
);

$events->execute([$id]);

check(
    count($events->fetchAll(PDO::FETCH_ASSOC))===2,
    'Rollback preserved audit history'
);

echo "KOZIJNOPNAME_MARIADB_TESTS="
    .$count.'/'.$count.PHP_EOL;
