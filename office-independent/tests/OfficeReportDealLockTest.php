<?php
declare(strict_types=1);

use Brebo\Office\Documents\OfficePdoReportDraftStore;

require_once __DIR__.'/../src/Documents/OfficeReportDraftStore.php';
require_once __DIR__.'/../src/Documents/OfficePdoReportDraftStore.php';

$db = new PDO(
    'mysql:unix_socket=/run/mysqld/mysqld.sock;dbname=brebo_report_studio_dev_20261207',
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


$db->exec("CREATE TEMPORARY TABLE office_crm_opportunities (
id INT PRIMARY KEY, stage VARCHAR(32), status VARCHAR(32)
) ENGINE=InnoDB");

$db->exec("CREATE TEMPORARY TABLE office_crm_direct_project_transfers (
opportunity_id INT PRIMARY KEY
) ENGINE=InnoDB");

$db->exec("CREATE TEMPORARY TABLE office_calc_crm_acceptance_transfers (
crm_opportunity_id INT PRIMARY KEY
) ENGINE=InnoDB");

$db->exec("INSERT INTO office_crm_opportunities VALUES
(1,'proposal','open'),(2,'won','closed'),(3,'lost','closed'),
(4,'proposal','open'),(5,'proposal','open')");

$db->exec("INSERT INTO office_crm_direct_project_transfers VALUES (4)");
$db->exec("INSERT INTO office_calc_crm_acceptance_transfers VALUES (5)");


$db->exec("CREATE TEMPORARY TABLE office_report_draft_revisions (
context_type VARCHAR(16),
context_id VARCHAR(32),
report_id VARCHAR(100),
revision INT UNSIGNED,
actor_id VARCHAR(191),
draft_json LONGTEXT,
created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY(context_type,context_id,report_id,revision)
) ENGINE=InnoDB");

$store = new OfficePdoReportDraftStore($db);
$draft = ['schema_version'=>1,'status'=>'draft','chapters'=>[]];

check(
    $store->append('deal','1','report-1',0,'7',$draft)===1,
    'OPEN_DEAL_WRITE'
);

foreach ([
    2=>'WON_DEAL_BLOCKED',
    3=>'LOST_DEAL_BLOCKED',
    4=>'DIRECT_TRANSFER_BLOCKED',
    5=>'CALC_TRANSFER_BLOCKED',
    999=>'UNKNOWN_DEAL_BLOCKED'
] as $id=>$label) {
    $blocked=false;
    try {
        $store->append('deal',(string)$id,'report-1',0,'7',$draft);
    } catch (RuntimeException $e) {
        $blocked=$e->getMessage()==='report_deal_locked';
    }
    check($blocked,$label);
    check(!$db->inTransaction(),'TRANSACTION_CLOSED_'.$id);
}

$db->exec("UPDATE office_crm_opportunities
    SET stage='won',status='closed' WHERE id=1");

$blocked=false;
try {
    $store->append('deal','1','report-1',1,'7',$draft);
} catch (RuntimeException $e) {
    $blocked=$e->getMessage()==='report_deal_locked';
}

check($blocked,'AUTOSAVE_AFTER_AWARD_BLOCKED');
check($store->read('deal','1','report-1')['revision']===1,'HISTORY_PRESERVED');
check($store->append('project','12','report-1',0,'7',$draft)===1,'PROJECT_WRITE_AVAILABLE');

echo "REPORT_DEAL_LOCK=PASS\n";
