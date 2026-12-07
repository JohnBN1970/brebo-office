<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficeReportContextGate;
use Brebo\Office\Documents\OfficeReportDraftService;
use Brebo\Office\Documents\OfficePdoReportDraftStore;
use Brebo\Office\Documents\OfficeReportCreateService;

foreach ([
    'OfficeReportContextGate',
    'OfficeReportDraftStore',
    'OfficePdoReportDraftStore',
    'OfficeReportDraftService',
    'OfficeReportTemplates',
    'OfficeReportFactory',
    'OfficeReportCreateService'
] as $class) {
    require_once __DIR__.'/../src/Documents/'.$class.'.php';
}

$db=new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root','',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !=='brebo_report_studio_dev_20261207') {
    throw new RuntimeException('UNSAFE_DATABASE');
}

$db->exec('CREATE TEMPORARY TABLE office_report_draft_revisions (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100) NOT NULL,
    revision INT UNSIGNED NOT NULL,
    actor_id VARCHAR(191) NOT NULL,
    draft_json LONGTEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(context_type,context_id,report_id,revision)
)');

$gate=new OfficeReportContextGate(
    static fn($actor,$type,$id,$action):bool =>
        $actor==='7' && $type==='project' && $id==='12'
        && in_array($action,['read','edit'],true)
);

$store=new OfficePdoReportDraftStore($db);
$service=new OfficeReportDraftService($gate,$store);
$creator=new OfficeReportCreateService($service);

function check(string $label,bool $ok):void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

$a=$creator->create('7','project','12','Gevelinspectie','inspection');
$b=$creator->create('7','project','12','Hersteladvies','advice');

check('FIRST_REVISION',$a['revision']===1);
check('UNIQUE_IDS',$a['report_id']!==$b['report_id']);

$saved=$service->read('7','project','12',$a['report_id']);
$draft=$saved['draft'];

check('TITLE_PERSISTED',$draft['title']==='Gevelinspectie');
check('TYPE_PERSISTED',$draft['report_type']==='inspection');
check('TEMPLATE_PERSISTED',count($draft['chapters'])===4);

$draft['chapters'][0]['blocks'][]=[
    'id'=>'text-1',
    'type'=>'text',
    'data'=>['text'=>'Inspectie uitgevoerd']
];

$revision=$service->save(
    '7','project','12',$a['report_id'],1,$draft
);

check('SECOND_REVISION',$revision===2);

$saved=$service->read('7','project','12',$a['report_id']);

check('METADATA_AFTER_SAVE',
    $saved['draft']['title']==='Gevelinspectie'
    && $saved['draft']['report_type']==='inspection');

$reports=$store->listReports('project','12');

check('LIBRARY_METADATA',
    count($reports)===2
    && in_array('Gevelinspectie',array_column($reports,'title'),true)
    && in_array('Hersteladvies',array_column($reports,'title'),true));

foreach ([
    ['8','project','12','Denied','free'],
    ['7','project','13','Denied','free'],
    ['7','project','12','','free'],
    ['7','project','12','Invalid','unknown']
] as $i=>$args) {
    $denied=false;

    try {
        $creator->create(...$args);
    } catch (RuntimeException|InvalidArgumentException $error) {
        $denied=true;
    }

    check('INVALID_CREATE_BLOCKED_'.$i,$denied);
}

check('NO_UNAUTHORIZED_RECORDS',
    (int)$db->query(
        'SELECT COUNT(*) FROM office_report_draft_revisions'
    )->fetchColumn()===3);

echo "REPORT_CREATE_SERVICE=PASS\n";
