<?php
declare(strict_types=1);

use Brebo\MailGateway\Contract\StdinCommandRunnerInterface;
use Brebo\MailGateway\Infrastructure\PostfixSendmailTransport;
use Brebo\Office\Calculation\OfficeCalcDealRevisionGuard;
use Brebo\Office\Crm\{OfficeCrmFunnel, OfficeCrmOpportunityRepository, OfficeCrmOpportunitySchema, OfficeCrmRelationsSchema, OfficeOrderNumbers};
use Brebo\Office\Documents\OfficePrivateFileStorage;
use Brebo\Office\Mail\{OfficeMailOutboundDeliveryRepository, OfficeMailOutboundDispatchService, OfficeMailPostfixTransportAdapter};
use Brebo\Office\Quotation\{OfficeIssuedQuotationPdf, OfficeIssuedQuotationProjectAcceptance};

$office = dirname(__DIR__);
foreach ([
    'Crm/OfficeCrmRelationsSchema', 'Crm/OfficeCrmOpportunitySchema', 'Crm/OfficeCrmFunnel',
    'Crm/OfficeCrmOpportunityRepository', 'Crm/OfficeOrderNumbers', 'Calculation/OfficeCalcDealRevisionGuard',
    'Quotation/OfficeIssuedQuotationPdf', 'Quotation/OfficeIssuedQuotationProjectAcceptance',
    'Mail/OfficeMailOutgoingPolicy', 'Mail/OfficeMailSendPreflight', 'Mail/OfficeMailOutboundDeliveryRepository',
    'Mail/OfficeMailOutboundDispatchService', 'Mail/OfficeMailPostfixTransportAdapter',
] as $class) require_once $office.'/src/'.$class.'.php';
foreach (['Contract/StdinCommandRunnerInterface', 'Contract/SmtpTransportInterface', 'Infrastructure/PostfixSendmailTransport'] as $class) {
    require_once dirname($office).'/packages/brebo-mail-gateway/src/'.$class.'.php';
}

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function reject(callable $action, string $reason): void
{
    try {
        $action();
    } catch (DomainException|RuntimeException $error) {
        if (!str_contains($error->getMessage(), $reason)) throw $error;
        return;
    }
    throw new RuntimeException('Expected rejection: '.$reason);
}

$db = new PDO('mysql:host=127.0.0.1;dbname=quotation_chain_ci;charset=utf8mb4', 'quotation_chain_ci',
    (string)getenv('OFFICE_QUOTATION_CI_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
check($db->query('SELECT DATABASE()')->fetchColumn()==='quotation_chain_ci', 'Unexpected database');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0, 'Disposable database must be empty');
foreach (array_merge(OfficeCrmRelationsSchema::statements(), OfficeCrmOpportunitySchema::statements()) as $sql) $db->exec($sql);
foreach ([
    'office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT,can_edit_crm TINYINT)',
    'office_module_permissions(operator_id BIGINT UNSIGNED,module VARCHAR(32),permission VARCHAR(32))',
    'office_calc_crm_drafts(id BIGINT UNSIGNED PRIMARY KEY,opportunity_id BIGINT UNSIGNED,calculation_id BIGINT UNSIGNED,crm_revision BIGINT,created_by BIGINT,project_id BIGINT NULL)',
    'office_calc_crm_draft_collaborators(draft_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED)',
    'office_calc_deal_revision_reviews(draft_id BIGINT UNSIGNED,deal_revision BIGINT,reviewed_by BIGINT,UNIQUE(draft_id,deal_revision))',
    'calculations(id BIGINT UNSIGNED PRIMARY KEY,office_calculation_id BIGINT UNSIGNED,office_project_id BIGINT UNSIGNED NULL)',
    'calculation_versions(id BIGINT UNSIGNED PRIMARY KEY,calculation_id BIGINT UNSIGNED,version_no INT,direct_cost DECIMAL(22,8) DEFAULT 0)',
    'calculation_lines(id BIGINT UNSIGNED PRIMARY KEY,version_id BIGINT UNSIGNED,quantity DECIMAL(18,4),labour_unit_cost DECIMAL(18,4),description VARCHAR(255),sort_order INT DEFAULT 0,material_unit_cost DECIMAL(18,4) DEFAULT 0,equipment_unit_cost DECIMAL(18,4) DEFAULT 0,subcontracting_unit_cost DECIMAL(18,4) DEFAULT 0,other_unit_cost DECIMAL(18,4) DEFAULT 0)',
    'office_documents(id BIGINT UNSIGNED PRIMARY KEY,original_id BIGINT UNSIGNED,lifecycle_status VARCHAR(16))',
    'office_document_originals(id BIGINT UNSIGNED PRIMARY KEY,byte_size INT,sha256 CHAR(64))',
    'office_document_contexts(document_id BIGINT UNSIGNED,context_type VARCHAR(32),context_id VARCHAR(32),relation_role VARCHAR(32))',
    'office_projects(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,title VARCHAR(255) NOT NULL,status VARCHAR(32) NOT NULL,code VARCHAR(32) UNIQUE,description TEXT)',
    'office_project_memberships(project_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,permission VARCHAR(32))',
    'office_crm_direct_project_transfers(opportunity_id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED)',
    'office_mail_mailboxes(id BIGINT UNSIGNED PRIMARY KEY,address VARCHAR(254),label VARCHAR(100),mailbox_type VARCHAR(24),owner_operator_id VARCHAR(128),active TINYINT)',
    'office_mail_mailbox_access(mailbox_id BIGINT UNSIGNED,operator_id VARCHAR(128),can_send TINYINT)',
    'office_mail_outbound_deliveries(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,idempotency_key CHAR(64) UNIQUE,mailbox_id BIGINT UNSIGNED,operator_id VARCHAR(128),recipient VARCHAR(254),subject VARCHAR(512),body_sha256 CHAR(64),status VARCHAR(16),transport_reference VARCHAR(255),created_at DATETIME,updated_at DATETIME)',
] as $table) $db->exec('CREATE TABLE '.$table.' ENGINE=InnoDB');
foreach ([
    'deployment/hostinger/sql/office-calc-crm-work-budget.sql',
    'deployment/hostinger/sql/office-calc-work-budget-decimal-quantity-v2.sql',
    'migrations/20261201_deal_accepted_quotation_basis.sql',
    'migrations/20261202_issued_quotation_base.sql',
    'migrations/20261202_issued_quotation_documents.sql',
    'migrations/20261202_issued_quotation_deliveries.sql',
    'migrations/20261202_mail_quotation_attachment_evidence.sql',
] as $file) {
    $sql = preg_replace('/^--[^\n]*$/m', '', file_get_contents($office.'/'.$file));
    foreach (explode(';',$sql) as $statement) {
        if (trim($statement)!=='') $db->exec($statement);
    }
}
require_once $office.'/src/Project/OfficeProjectFinanceSchema.php';
foreach (\Brebo\Office\Project\OfficeProjectFinanceSchema::statements() as $statement) $db->exec($statement);
require_once dirname($office).'/scripts/deployment/office_test_order_number_migration.php';
$db->exec('CREATE TABLE office_development_migrations (migration_id VARCHAR(190) PRIMARY KEY, checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
$db->exec('INSERT INTO office_order_number_series (calculation_id) VALUES (456)');
$db->exec('INSERT INTO office_order_number_series (direct_project_id) VALUES (99)');
officeTestMigrateOrderNumberSeries($db);
officeTestMigrateOrderNumberSeries($db);
check((int)$db->query('SELECT id FROM office_order_number_series WHERE calculation_id=456')->fetchColumn()===1
    && OfficeOrderNumbers::directAward($db,99)==='G-000002-01', 'Existing calculation and direct project identities survive migration');
check((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===1, 'Migration is registered once');
$db->beginTransaction();
try {
    $db->exec('INSERT INTO office_order_number_series (quotation_id) VALUES (99)');
    reject(fn()=>$db->exec('INSERT INTO office_order_number_series (quotation_id,calculation_id) VALUES (100,100)'), 'chk_order_number_one_source');
    reject(fn()=>$db->exec('INSERT INTO office_order_number_series (quotation_id) VALUES (99)'), 'Duplicate entry');
} finally {
    $db->rollBack();
}
foreach ([
    'OFFICE_MAIL_OUTBOUND_ENABLED','OFFICE_CRM_DEAL_MULTI_CALC_SCHEMA_VERIFIED',
    'OFFICE_QUOTATIONS_SCHEMA_VERIFIED','OFFICE_DEAL_ACCEPTED_QUOTATION_BASIS_SCHEMA_VERIFIED',
    'OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED',
] as $flag) putenv($flag.'=enabled');

$db->exec("INSERT INTO office_crm_relations(id,relation_kind,display_name) VALUES(1,'person','CI customer')");
$crm = new OfficeCrmOpportunityRepository($db);
$deal = $crm->create(1,'CI quotation chain');
check($crm->transition($deal,'prospect','opportunity',7) && $crm->transition($deal,'opportunity','proposal',7), 'Deal progression');
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1)");
$db->exec("INSERT INTO office_module_permissions VALUES(7,'projects','create')");
$db->prepare('INSERT INTO office_calc_crm_drafts VALUES(12,?,456,1,7,NULL)')->execute([$deal]);
$db->exec('INSERT INTO calculations(id,office_calculation_id) VALUES(55,456)');
$db->exec('INSERT INTO calculation_versions(id,calculation_id,version_no) VALUES(21,55,1),(22,55,2)');
$db->exec('INSERT INTO calculation_lines(id,version_id,quantity,labour_unit_cost) VALUES(61,21,1.2500,42.7500),(62,22,1.0000,999.0000)');
// Exercise the real calculation-to-quotation entry point with a mixed-cost revision.
$db->exec("UPDATE calculation_lines SET description='Gemengde regel',quantity=1.2345,
    labour_unit_cost=4.3212,material_unit_cost=2.3876 WHERE id=62");
$db->exec('UPDATE calculation_versions SET direct_cost=(SELECT quantity*(labour_unit_cost+material_unit_cost)
    FROM calculation_lines WHERE id=62) WHERE id=22');
require_once $office.'/src/Quotation/OfficeCalculationQuotationDraft.php';
$fromGrid=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,$deal,12,2,7);
$binding=$db->prepare('SELECT cost_json,cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_id=?');
$binding->execute([$fromGrid]);
$bound=$binding->fetch(PDO::FETCH_ASSOC);
$parts=json_decode($bound['cost_json'],true,512,JSON_THROW_ON_ERROR)['lines'];
check(hash('sha256',$bound['cost_json'])===$bound['cost_sha256'] &&
    array_column($parts,'cost_type')===['labor','material'] &&
    array_column($parts,'quantity_decimal')===['1.2345','1.2345'] &&
    array_column($parts,'unit_cost_decimal')===['4.3212','2.3876'],'Exact mixed-cost quotation handoff');
$original = $db->query('SELECT * FROM calculation_lines WHERE id=61')->fetch(PDO::FETCH_ASSOC);
$review = new OfficeCalcDealRevisionGuard($db);
$review->review(12,7,3,static fn(PDO $db,int $actor,int $id): bool => $actor===7 && $id===$deal);
check((int)$db->query('SELECT reviewed_by FROM office_calc_deal_revision_reviews WHERE draft_id=12 AND deal_revision=3')->fetchColumn()===7,'Calculation revision review');
$db->prepare("INSERT INTO office_quotations(id,relation_id,opportunity_id,calculation_id,calculation_version,quotation_type,title,status,amount_ex_vat_cents,created_by,approved_by,approved_at)
    VALUES(30,1,?,456,1,'project','CI quote','approved',12500,7,7,CURRENT_TIMESTAMP)")->execute([$deal]);
$snapshot = json_encode(['title'=>'CI quote','sections'=>['Omvang'=>'Testwerk'],'currency'=>'EUR','amount_ex_vat_cents'=>12500],JSON_THROW_ON_ERROR);
$snapshotHash = hash('sha256',$snapshot);
$cost = json_encode(['native_calculation_id'=>55,'native_version_id'=>21,'lines'=>[
    ['line_id'=>'native-61-labor','cost_type'=>'labor','quantity_decimal'=>$original['quantity'],'unit_cost_decimal'=>$original['labour_unit_cost']],
]],JSON_THROW_ON_ERROR);
$db->prepare('INSERT INTO office_quotation_versions(quotation_id,version,snapshot_json,snapshot_sha256,created_by) VALUES(30,1,?,?,7),(30,2,?,?,7)')
    ->execute([$snapshot,$snapshotHash,$snapshot,$snapshotHash]);
$db->prepare('INSERT INTO office_quotation_budget_bindings(quotation_id,quotation_version,opportunity_id,draft_id,calculation_version,cost_json,cost_sha256)
    VALUES(30,1,?,12,1,?,?)')->execute([$deal,$cost,hash('sha256',$cost)]);

$storage = sys_get_temp_dir().'/brebo-quotation-ci-'.bin2hex(random_bytes(8));
check(mkdir($storage,0700),'Private test storage');
try {
    $db->beginTransaction();
    $number = OfficeOrderNumbers::reserveQuotation($db,30,1,$deal);
    $pdf = (new OfficeIssuedQuotationPdf($db,new OfficePrivateFileStorage($storage)))->issue($deal,30,1);
    $db->commit();
    check($number==='O-000001-01' && str_contains($pdf['bytes'],$number) && $pdf['sha256']===hash('sha256',$pdf['bytes']),'Issued PDF identity');
    $document = $db->query('SELECT * FROM office_issued_quotation_documents')->fetch(PDO::FETCH_ASSOC);
    check((int)$document['quotation_version']===1 && $document['quotation_number']===$number
        && $document['snapshot_sha256']===$snapshotHash && $document['document_sha256']===$pdf['sha256'],'Issued document register');

    $db->exec("INSERT INTO office_mail_mailboxes VALUES(1,'sender@example.invalid','CI sender','personal','7',1)");
    $runner = new class implements StdinCommandRunnerInterface {
        public array $messages = [];
        public function runWithInput(string $command,array $arguments,string $input): array
        {
            check($command==='ci-capture' && end($arguments)==='buyer@example.invalid','Unexpected test destination');
            $this->messages[] = $input;
            return ['exit_code'=>0,'stdout'=>'','stderr'=>''];
        }
    };
    $adapter = new OfficeMailPostfixTransportAdapter(new PostfixSendmailTransport($runner,true,'ci-capture'));
    $dispatch = new OfficeMailOutboundDispatchService($db,new OfficeMailOutboundDeliveryRepository($db));
    $receipt = $dispatch->dispatch('7',1,'buyer@example.invalid',$number,'CI quotation',hash('sha256',$number),[$adapter,'send'],$pdf);
    $delivery = $db->query('SELECT * FROM office_issued_quotation_deliveries')->fetch(PDO::FETCH_ASSOC);
    check(count($runner->messages)===1 && str_contains(str_replace(["\r","\n"],'',$runner->messages[0]),base64_encode($pdf['bytes']))
        && (int)$delivery['quotation_version']===1 && $delivery['document_sha256']===$pdf['sha256']
        && $delivery['transport_reference']===$receipt['reference'],'Exact PDF and transport evidence');

    $db->exec("INSERT INTO office_documents VALUES(50,51,'active')");
    $db->prepare('INSERT INTO office_document_originals VALUES(51,25,?)')->execute([hash('sha256','Synthetic CI acceptance')]);
    $db->exec("INSERT INTO office_document_contexts VALUES(50,'organization','1','correspondence')");
    check($crm->transition($deal,'proposal','won',7),'Deal award');
    $acceptance = new OfficeIssuedQuotationProjectAcceptance($db);
    reject(fn()=>$acceptance->accept(7,$deal,30,2,50),'Registered quotation version unavailable');
    reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Deal gewijzigd');
    check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,'Failed acceptance rolled back');
    reject(fn()=>$acceptance->reviewAwardedRevision(99,$deal,30,1,4),'Geen bevoegdheid');
    reject(fn()=>$acceptance->reviewAwardedRevision(7,$deal,30,1,3),'Deal opnieuw gewijzigd');
    $acceptance->reviewAwardedRevision(7,$deal,30,1,4);
    $acceptance->reviewAwardedRevision(7,$deal,30,1,4);
    check((int)$db->query('SELECT COUNT(*) FROM office_calc_deal_revision_reviews WHERE draft_id=12 AND deal_revision=4 AND reviewed_by=7')->fetchColumn()===1,
        'One review of the awarded Deal revision');
    // A recorded transport reference is insufficient if the delivered PDF hash
    // no longer matches the exact immutable issued quotation document.
    $db->exec("UPDATE office_issued_quotation_deliveries SET document_sha256='".str_repeat('a',64)."' WHERE quotation_id=30 AND quotation_version=1");
    try {
        reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Exact verzonden offerte-PDF of documenthash ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Mismatched delivered document must not persist acceptance');
        check((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===0,
            'Mismatched delivered document must not create a project');
    } finally {
        $db->prepare('UPDATE office_issued_quotation_deliveries SET document_sha256=? WHERE quotation_id=30 AND quotation_version=1')
            ->execute([$pdf['sha256']]);
    }
    // A missing confirmed delivery must also fail before any acceptance write.
    $db->exec('DELETE FROM office_issued_quotation_deliveries WHERE quotation_id=30 AND quotation_version=1');
    try {
        reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Exact verzonden offerte-PDF of documenthash ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Missing delivery must not persist acceptance');
    } finally {
        $db->prepare('INSERT INTO office_issued_quotation_deliveries
            (quotation_id,quotation_version,document_sha256,recipient,transport_reference) VALUES (30,1,?,?,?)')
            ->execute([$pdf['sha256'],'buyer@example.invalid',$receipt['reference']]);
    }
    // A verified Finance flag must fail closed when the schema is missing,
    // without recording acceptance or creating a project.
    $db->exec('RENAME TABLE office_project_contracts TO office_project_contracts_unavailable');
    try {
        reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Financieel contractschema ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Schema preflight must not persist acceptance');
        check((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===0,
            'Schema preflight must not create project');
    } finally {
        $db->exec('RENAME TABLE office_project_contracts_unavailable TO office_project_contracts');
    }
    // Existing but incomplete Finance schema must also fail before any writes.
    $db->exec('ALTER TABLE office_project_contracts CHANGE contract_amount contract_amount_unavailable DECIMAL(15,2) NOT NULL');
    try {
        reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Financieel contractschema ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Incomplete schema must not persist acceptance');
        check((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===0,
            'Incomplete schema must not create project');
    } finally {
        $db->exec('ALTER TABLE office_project_contracts CHANGE contract_amount_unavailable contract_amount DECIMAL(15,2) NOT NULL');
    }
    $result = $acceptance->accept(7,$deal,30,1,50);
    $contract=$db->query('SELECT office_project_id,contract_amount,currency,status FROM office_project_contracts')->fetch(PDO::FETCH_ASSOC);
    check($contract!==false && (int)$contract['office_project_id']===(int)$result['project_id']
        && $contract['contract_amount']==='125.00' && $contract['currency']==='EUR'
        && $contract['status']==='draft','Accepted quotation creates exact draft Finance contract');
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Exactly one Finance contract created');

    // Repeated acceptance must not duplicate Finance contracts or change their amount.
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Finance contract remains unique before duplicate acceptance');
    reject(fn()=>$acceptance->accept(7,$deal,30,1,50),'Duplicate entry');
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Duplicate acceptance must not create another Finance contract');
    check($db->query('SELECT contract_amount FROM office_project_contracts')->fetchColumn()==='125.00',
        'Duplicate acceptance must not change accepted contract amount');

    $db->beginTransaction();
    try {
        require_once $office.'/src/Quotation/OfficeIssuedQuotationCosts.php';
        $lines = \Brebo\Office\Quotation\OfficeIssuedQuotationCosts::read($db,$deal,30,1);
        $reference = $db->query('SELECT evidence_reference FROM office_commercial_acceptances')->fetchColumn();
        $transfer = new \Brebo\Office\Quotation\OfficeDealQuotationTransfer($db);
        reject(fn()=>$transfer->transfer($deal,30,1,$reference,$lines,
            static fn()=>throw new LogicException('Duplicate project writer called'),static fn()=>true),'already transferred');
    } finally { $db->rollBack(); }
    $stored = $db->query('SELECT q.quotation_version,q.accepted_sale_cents,l.quantity_decimal,l.unit_cost_decimal,l.budget_decimal,b.locked_at
        FROM office_deal_accepted_quotation_basis q JOIN office_calc_work_budget_baselines b ON b.acceptance_transfer_id=q.transfer_id
        JOIN office_calc_work_budget_lines l ON l.baseline_id=b.id')->fetch(PDO::FETCH_ASSOC);
    check((int)$stored['quotation_version']===1 && (int)$stored['accepted_sale_cents']===12500
        && $stored['quantity_decimal']==='1.2500' && $stored['unit_cost_decimal']==='42.7500'
        && $stored['budget_decimal']==='53.4375' && !empty($stored['locked_at']),'Locked original costs');
    check((int)$db->query('SELECT evidence_document_id FROM office_commercial_acceptances')->fetchColumn()===50,'Exact acceptance document');
    check($db->query('SELECT IF(COUNT(*)=1,MAX(status),NULL) FROM office_projects')->fetchColumn()==='preparation'
        && (int)$db->query('SELECT project_id FROM office_calc_crm_drafts WHERE id=12')->fetchColumn()===$result['project_id']
        && $db->query('SELECT * FROM calculation_lines WHERE id=61')->fetch(PDO::FETCH_ASSOC)===$original,'Single project and original calculation intact');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($storage);
}
echo "ISSUED_QUOTATION_MARIADB_CHAIN=PASS\n";
