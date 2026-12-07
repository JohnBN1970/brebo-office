<?php
declare(strict_types=1);

use Brebo\Office\Calculation\OfficeCalcCrmTransferService;
use Brebo\Office\Calculation\OfficeCalcDecimalBudgetMapper;

require_once __DIR__.'/../src/Calculation/OfficeCalcCrmTransferService.php';
require_once __DIR__.'/../src/Calculation/OfficeCalcDecimalBudgetMapper.php';

$db = new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207;charset=utf8mb4',
    'root','',
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]
);

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !== 'brebo_report_studio_dev_20261207') {
    throw new RuntimeException('Unsafe database');
}

function check(bool $ok,string $label): void {
    if (!$ok) throw new RuntimeException($label.' FAIL');
    echo $label." PASS\n";
}

function query(PDO $db,string $sql,array $args=[]): PDOStatement {
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}

putenv('OFFICE_TEST_REPORT_STUDIO_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED=disabled');
putenv('OFFICE_WORK_BUDGET_BUILDING_SCOPE_VERIFIED=disabled');

$tables = [
    'office_crm_opportunities' =>
        'id INT PRIMARY KEY, revision INT NOT NULL',
    'office_calc_crm_drafts' =>
        'id INT PRIMARY KEY, opportunity_id INT, calculation_id INT, crm_revision INT',
    'office_calc_deal_revision_reviews' =>
        'draft_id INT, deal_revision INT, reviewed_by INT',
    'office_projects' =>
        'id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(255)',
    'office_calc_crm_acceptance_transfers' =>
        'id INT AUTO_INCREMENT PRIMARY KEY,
         crm_opportunity_id INT UNIQUE,
         acceptance_key VARCHAR(255),
         calculation_id INT,
         accepted_revision VARCHAR(255),
         office_project_id INT',
    'office_calc_work_budget_baselines' =>
        'id INT AUTO_INCREMENT PRIMARY KEY,
         acceptance_transfer_id INT UNIQUE,
         version_number INT,
         locked_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
    'office_calc_work_budget_lines' =>
        'id INT AUTO_INCREMENT PRIMARY KEY,
         baseline_id INT,
         source_line_id VARCHAR(191),
         cost_type VARCHAR(32),
         quantity DECIMAL(18,4),
         unit_cost_cents DECIMAL(18,2),
         budget_cents BIGINT,
         activity_ref VARCHAR(255) NULL',
    'office_test_report_calc_acceptances' =>
        'opportunity_id INT PRIMARY KEY,
         calculation_id INT,
         accepted_revision VARCHAR(255),
         status VARCHAR(32),
         lines_json LONGTEXT',
    'office_report_draft_revisions' =>
        "context_type VARCHAR(16),
         context_id VARCHAR(32),
         report_id VARCHAR(100),
         revision INT UNSIGNED,
         actor_id VARCHAR(191),
         draft_json LONGTEXT,
         created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
         PRIMARY KEY(context_type,context_id,report_id,revision)"
];

foreach ($tables as $table=>$definition) {
    $db->exec("CREATE TEMPORARY TABLE $table ($definition) ENGINE=InnoDB");
}

$rows = [
    [
        'line_id'=>'LAB-1',
        'cost_type'=>'labor',
        'quantity'=>8,
        'unit_cost_cents'=>4250,
        'activity_ref'=>'Arbeid'
    ],
    [
        'line_id'=>'MAT-1',
        'cost_type'=>'material',
        'quantity'=>2,
        'unit_cost_cents'=>7500,
        'activity_ref'=>'Materiaal'
    ]
];

for ($id=1;$id<=4;$id++) {
    query($db,
        'INSERT INTO office_crm_opportunities VALUES (?,1)',
        [$id]
    );

    query($db,
        'INSERT INTO office_calc_crm_drafts VALUES (?,?,?,1)',
        [$id,$id,$id]
    );

    query($db,
        "INSERT INTO office_test_report_calc_acceptances
         VALUES (?,?,?,'accepted',?)",
        [$id,$id,'report-calc-'.$id,json_encode($rows,JSON_THROW_ON_ERROR)]
    );

    for ($revision=1;$revision<=2;$revision++) {
        query($db,
            "INSERT INTO office_report_draft_revisions
             (context_type,context_id,report_id,revision,actor_id,draft_json)
             VALUES ('deal',?,'report-1',?,'7',?)",
            [(string)$id,$revision,json_encode([
                'schema_version'=>1,
                'status'=>'draft',
                'chapters'=>[],
                'revision'=>$revision
            ],JSON_THROW_ON_ERROR)]
        );
    }
}

$verify = static function(PDO $db,array $a,array $lines): bool {
    $deal=query($db,
        'SELECT id FROM office_crm_opportunities WHERE id=? FOR UPDATE',
        [$a['crm_opportunity_id']]
    )->fetchColumn();

    $stored=query($db,
        'SELECT * FROM office_test_report_calc_acceptances
         WHERE opportunity_id=? FOR UPDATE',
        [$a['crm_opportunity_id']]
    )->fetch(PDO::FETCH_ASSOC);

    return $deal!==false
        && is_array($stored)
        && (int)$stored['calculation_id']===$a['calculation_id']
        && $stored['accepted_revision']===$a['accepted_revision']
        && $stored['status']==='accepted'
        && json_decode($stored['lines_json'],true,512,JSON_THROW_ON_ERROR)===$lines;
};

$create=static function(PDO $db,array $a): int {
    query($db,'INSERT INTO office_projects (title) VALUES (?)',[
        'FICTIEF rapportageproject '.$a['crm_opportunity_id']
    ]);
    return (int)$db->lastInsertId();
};

$acceptance=static fn(int $id): array=>[
    'crm_opportunity_id'=>(string)$id,
    'calculation_id'=>$id,
    'accepted_revision'=>'report-calc-'.$id,
    'status'=>'accepted'
];

$service=new OfficeCalcCrmTransferService($db);

$result=$service->transfer(
    $acceptance(1),$rows,$create,$verify
);

$project=$result['project_id'];
$budget=$result['work_budget_id'];

check($project>0,'CALC_PROJECT_CREATED');
check($budget>0,'WORK_BUDGET_CREATED');

check(
    (int)query($db,
        'SELECT SUM(budget_cents)
         FROM office_calc_work_budget_lines WHERE baseline_id=?',
        [$budget]
    )->fetchColumn()===49000,
    'EXACT_BUDGET_490_EURO'
);

check(
    (bool)query($db,
        'SELECT locked_at FROM office_calc_work_budget_baselines WHERE id=?',
        [$budget]
    )->fetchColumn(),
    'WORK_BUDGET_LOCKED'
);

$read="SELECT report_id,revision,actor_id,draft_json,created_at
       FROM office_report_draft_revisions
       WHERE context_type=? AND context_id=? ORDER BY revision";

$source=query($db,$read,['deal','1'])->fetchAll(PDO::FETCH_ASSOC);
$target=query($db,$read,['project',(string)$project])->fetchAll(PDO::FETCH_ASSOC);

check(count($target)===2,'CALC_REPORT_HISTORY_TRANSFERRED');
check($source===$target,'CALC_REPORT_HISTORY_EXACT');

$blocked=false;

try {
    $service->transfer($acceptance(1),$rows,$create,$verify);
} catch (DomainException $e) {
    $blocked=$e->getMessage()==='CRM acceptance already transferred';
}

check($blocked,'DUPLICATE_CALC_TRANSFER_BLOCKED');

$db->beginTransaction();

try {
    $joined=$service->transferInTransaction(
        $acceptance(2),$rows,$create,$verify
    );

    check($db->inTransaction(),'OUTER_TRANSACTION_PRESERVED');

    check(
        count(query($db,$read,[
            'project',(string)$joined['project_id']
        ])->fetchAll(PDO::FETCH_ASSOC))===2,
        'JOINED_REPORT_TRANSFER'
    );
} finally {
    $db->rollBack();
}

check(
    (int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===1,
    'JOINED_PROJECT_ROLLBACK'
);

check(
    (int)$db->query('SELECT COUNT(*) FROM office_calc_work_budget_baselines')->fetchColumn()===1,
    'JOINED_BUDGET_ROLLBACK'
);

check(
    (int)$db->query("SELECT COUNT(*) FROM office_report_draft_revisions WHERE context_type='project'")->fetchColumn()===2,
    'JOINED_REPORT_ROLLBACK'
);

$db->exec('UPDATE office_crm_opportunities SET revision=2 WHERE id=3');

$blocked=false;

try {
    $service->transfer($acceptance(3),$rows,$create,$verify);
} catch (DomainException $e) {
    $blocked=str_contains($e->getMessage(),'Deal gewijzigd');
}

check($blocked,'UNREVIEWED_DEAL_REVISION_BLOCKED');

$blocked=false;

try {
    $service->transfer(
        $acceptance(4),
        $rows,
        static function(PDO $db,array $a) use ($create): int {
            $id=$create($db,$a);

            query($db,
                "INSERT INTO office_report_draft_revisions
                 (context_type,context_id,report_id,revision,actor_id,draft_json)
                 VALUES ('project',?,'report-1',1,'999','{}')",
                [(string)$id]
            );

            return $id;
        },
        $verify
    );
} catch (DomainException $e) {
    $blocked=$e->getMessage()==='report_transfer_conflict';
}

check($blocked,'CALC_REPORT_CONFLICT_BLOCKED');

foreach ([
    'office_projects'=>1,
    'office_calc_crm_acceptance_transfers'=>1,
    'office_calc_work_budget_baselines'=>1,
    'office_calc_work_budget_lines'=>2
] as $table=>$expected) {
    check(
        (int)$db->query("SELECT COUNT(*) FROM $table")->fetchColumn()===$expected,
        strtoupper($table).'_ROLLBACK_VERIFIED'
    );
}

check(
    (int)$db->query("SELECT COUNT(*) FROM office_report_draft_revisions WHERE context_type='project'")->fetchColumn()===2,
    'CALC_REPORT_ROLLBACK_VERIFIED'
);

echo "REPORT_CALC_TRANSFER_INTEGRATION=PASS\n";
