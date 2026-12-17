<?php
declare(strict_types=1);

require_once __DIR__.'/OfficeReportTestDatabase.php';

use Brebo\Office\Crm\OfficeCrmDirectProjectTransfer;

require_once __DIR__
    .'/../src/Crm/OfficeCrmDirectProjectTransfer.php';

$db = OfficeReportTestDatabase::connect();

if ($db->query('SELECT DATABASE()')->fetchColumn()
    !== OfficeReportTestDatabase::name()) {
    throw new RuntimeException('Unsafe database');
}

function check(bool $ok,string $label): void {
    if (!$ok) {
        throw new RuntimeException($label.' FAIL');
    }
    echo $label." PASS\n";
}

$db->exec("CREATE TEMPORARY TABLE office_crm_opportunities (
    id INT PRIMARY KEY,
    relation_id INT,
    title VARCHAR(255),
    stage VARCHAR(32),
    status VARCHAR(32)
) ENGINE=InnoDB");

$db->exec("CREATE TEMPORARY TABLE office_projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255),
    status VARCHAR(32)
) ENGINE=InnoDB");

$db->exec("CREATE TEMPORARY TABLE office_crm_direct_project_transfers (
    opportunity_id INT PRIMARY KEY,
    project_id INT UNIQUE,
    relation_id INT
) ENGINE=InnoDB");

$db->exec("CREATE TEMPORARY TABLE office_calc_crm_acceptance_transfers (
    crm_opportunity_id INT,
    office_project_id INT
) ENGINE=InnoDB");

// Supply the same commercial evidence and number register used by direct orders.
$fixtures = [
    'office_calc_crm_drafts' => 'id INT PRIMARY KEY, opportunity_id INT',
    'office_quotations' => 'id INT PRIMARY KEY, opportunity_id INT, status VARCHAR(32)',
    'office_commercial_acceptances' => 'opportunity_id INT PRIMARY KEY, evidence_document_id INT, evidence_reference VARCHAR(255), quotation_id INT, acceptance_kind VARCHAR(32), accepted_by_operator_id INT, accepted_at DATETIME, contract_amount_ex_vat_cents BIGINT',
    'office_documents' => 'id INT PRIMARY KEY, original_id INT, lifecycle_status VARCHAR(32)',
    'office_document_originals' => 'id INT PRIMARY KEY, byte_size INT, sha256 CHAR(64)',
    'office_document_contexts' => 'document_id INT, context_type VARCHAR(32), context_id VARCHAR(32), relation_role VARCHAR(32)',
    'office_order_number_series' => 'id INT AUTO_INCREMENT PRIMARY KEY, direct_project_id INT UNIQUE',
];
foreach ($fixtures as $table => $definition) {
    $db->exec("CREATE TEMPORARY TABLE $table ($definition) ENGINE=InnoDB");
}
foreach ([1, 3] as $deal) {
    $db->prepare("INSERT INTO office_commercial_acceptances VALUES (?,?,NULL,NULL,'direct_order',7,CURRENT_TIMESTAMP,12500)")->execute([$deal,$deal]);
    $db->prepare("INSERT INTO office_documents VALUES (?,?,'active')")->execute([$deal,$deal]);
    $db->prepare('INSERT INTO office_document_originals VALUES (?,12,?)')->execute([$deal,hash('sha256','order-'.$deal)]);
    $db->prepare("INSERT INTO office_document_contexts VALUES (?,'organization','5','contractual')")->execute([$deal]);
}

$db->exec("CREATE TEMPORARY TABLE office_report_draft_revisions (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    actor_id VARCHAR(191) NOT NULL,
    draft_json LONGTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (context_type,context_id,report_id,revision),
    CHECK (context_type IN ('deal','project')),
    CHECK (revision > 0),
    CHECK (JSON_VALID(draft_json))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

putenv('OFFICE_TEST_REPORT_STUDIO_ENABLED=enabled');
putenv('OFFICE_TEST_REPORT_SCHEMA_VERIFIED=enabled');
putenv('OFFICE_CRM_DEAL_MULTI_BUILDINGS_SCHEMA_VERIFIED=disabled');

$db->exec("INSERT INTO office_crm_opportunities VALUES
    (1,5,'Inspectie en advies','won','closed'),
    (2,5,'Nog niet gegund','proposal','open'),
    (3,5,'Conflict test','won','closed')");

$insert = $db->prepare(
    "INSERT INTO office_report_draft_revisions
     (context_type,context_id,report_id,revision,
      actor_id,draft_json)
     VALUES (?,?,?,?,?,?)"
);

for ($i=1;$i<=3;$i++) {
    $insert->execute([
        'deal','1','rapport-1',$i,'7',
        json_encode([
            'schema_version'=>1,
            'status'=>'draft',
            'chapters'=>[],
            'revision'=>$i
        ],JSON_THROW_ON_ERROR)
    ]);
}

$service = new OfficeCrmDirectProjectTransfer($db);

$calls = 0;

$create = static function(
    PDO $connection,array $deal
) use (&$calls): int {
    $calls++;

    $stmt = $connection->prepare(
        "INSERT INTO office_projects (title,status)
         VALUES (?,'preparation')"
    );

    $stmt->execute([$deal['title']]);

    return (int)$connection->lastInsertId();
};

$id = $service->transfer(1,$create);

check($id > 0,'PROJECT_CREATED');

$read = $db->prepare(
    "SELECT report_id,revision,actor_id,draft_json,created_at
     FROM office_report_draft_revisions
     WHERE context_type=? AND context_id=?
     ORDER BY revision"
);

$read->execute(['deal','1']);
$source = $read->fetchAll(PDO::FETCH_ASSOC);

$read->execute(['project',(string)$id]);
$target = $read->fetchAll(PDO::FETCH_ASSOC);

check(count($target) === 3,'REPORT_REVISIONS_TRANSFERRED');
check($source === $target,'EXACT_HISTORY_PRESERVED');

check(
    $service->transfer(1,$create) === $id,
    'IDEMPOTENT_PROJECT_TRANSFER'
);

check($calls === 1,'NO_DUPLICATE_PROJECT');

$blocked = false;

try {
    $service->transfer(2,$create);
} catch (DomainException $e) {
    $blocked = true;
}

check($blocked,'UNACCEPTED_DEAL_BLOCKED');

$insert->execute([
    'deal','3','conflict-report',1,'7',
    '{"schema_version":1,"status":"draft","chapters":[]}'
]);

$blocked = false;

try {
    $service->transfer(
        3,
        static function(PDO $connection,array $deal) use ($create,$insert): int {
            $project = $create($connection,$deal);

            $insert->execute([
                'project',(string)$project,
                'conflict-report',1,'999',
                '{"schema_version":1,"status":"draft","chapters":[]}'
            ]);

            return $project;
        }
    );
} catch (DomainException $e) {
    $blocked = $e->getMessage() === 'report_transfer_conflict';
}

check($blocked,'REPORT_CONFLICT_BLOCKED');

check(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_projects'
    )->fetchColumn() === 1,
    'PROJECT_ROLLBACK'
);

check(
    (int)$db->query(
        'SELECT COUNT(*) FROM office_crm_direct_project_transfers'
    )->fetchColumn() === 1,
    'TRANSFER_MAPPING_ROLLBACK'
);

check(
    (int)$db->query(
        "SELECT COUNT(*) FROM office_report_draft_revisions
         WHERE context_type='project'"
    )->fetchColumn() === 3,
    'REPORT_ROLLBACK'
);

echo "REPORT_DIRECT_TRANSFER_INTEGRATION=PASS\n";
