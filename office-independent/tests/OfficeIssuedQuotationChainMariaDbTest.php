<?php
declare(strict_types=1);

use Brebo\MailGateway\Infrastructure\NativeStdinCommandRunner;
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
foreach (['Contract/StdinCommandRunnerInterface', 'Contract/SmtpTransportInterface', 'Infrastructure/NativeStdinCommandRunner', 'Infrastructure/PostfixSendmailTransport'] as $class) {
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

/** Use the real Deal controller with database-backed fixture sessions on loopback. */
function dealHttp(string $office, PDO $db, int $deal, string $dsn): Closure
{
    $tokens = [];
    $insert = $db->prepare('INSERT INTO office_operator_sessions VALUES (?, ?, ?, NULL)');
    foreach ([7, 8, 9] as $operator) {
        $tokens[$operator] = bin2hex(random_bytes(32));
        $insert->execute([hash('sha256', $tokens[$operator]), $operator, gmdate('Y-m-d H:i:s', time()+300)]);
    }
    $listener = stream_socket_server('tcp://127.0.0.1:0');
    check(is_resource($listener), 'HTTP fixture listener');
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $router = tempnam(sys_get_temp_dir(), 'brebo-deal-http-');
    check(is_string($router), 'HTTP fixture router');
    $sessionPath=sys_get_temp_dir().'/brebo-quotation-http-sessions-'.bin2hex(random_bytes(8));
    check(mkdir($sessionPath,0700),'Private HTTP fixture session directory');
    file_put_contents($router, '<?php $_SERVER["HTTPS"]="on"; require '.var_export($office.'/public/office-crm-opportunity-transition.php', true).';');
    $env = array_merge(getenv(), [
        'OFFICE_BASE_PATH'=>'/office-test', 'OFFICE_PUBLIC_HOST'=>$address,
        'OFFICE_TEST_CRM_ENABLED'=>'enabled', 'OFFICE_CRM_AUTH_MODE'=>'session_only',
        'OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED'=>'enabled', 'OFFICE_CRM_OPPORTUNITIES_WRITE_ENABLED'=>'enabled',
        'OFFICE_CALC_CRM_SCHEMA_VERIFIED'=>'enabled', 'OFFICE_CALC_QUOTATION_DRAFT_ENABLED'=>'enabled',
        'OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED'=>'enabled',
        'OFFICE_INTAKE_PDO_DSN'=>$dsn,
        'OFFICE_INTAKE_DB_USER'=>'quotation_chain_ci', 'OFFICE_INTAKE_DB_PASSWORD'=>(string)getenv('OFFICE_QUOTATION_CI_DB_PASSWORD'),
    ]);
    $command=[PHP_BINARY];
    if (is_string(php_ini_loaded_file())) array_push($command,'-c',php_ini_loaded_file());
    array_push($command,'-d','session.save_path='.$sessionPath);
    array_push($command,'-S',$address,$router);
    $process = proc_open($command, [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','php://stderr','w']], $pipes, null, $env);
    check(is_resource($process), 'Start Deal HTTP fixture');
    register_shutdown_function(static function () use ($process, $router, $sessionPath): void {
        proc_terminate($process);
        proc_close($process);
        unlink($router);
        foreach (glob($sessionPath.'/sess_*')?:[] as $sessionFile) unlink($sessionFile);
        rmdir($sessionPath);
    });
    for ($attempt=0; $attempt<40; $attempt++) {
        $socket = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
        if ($socket !== false) { fclose($socket); break; }
        usleep(25000);
    }
    check($socket !== false, 'Deal HTTP fixture available');
    $url = 'http://'.$address.'/office-test/crm/verkoopkansen/fase?id='.$deal.'&tab=offertes';
    return static function (int $operator, ?array $form, int $expected, string $marker='') use ($tokens, $url): string {
        $send = static function (?array $body, string $cookie, ?string $pageUrl=null) use ($url, $tokens, $operator): array {
            $context = stream_context_create(['http'=>[
                'method'=>$body===null?'GET':'POST', 'follow_location'=>0, 'ignore_errors'=>true, 'timeout'=>5,
                'header'=>"Content-Type: application/x-www-form-urlencoded\r\nCookie: office_test_session=".$tokens[$operator].$cookie."\r\n",
                'content'=>$body===null?'':http_build_query($body),
            ]]);
            $result = file_get_contents($pageUrl??$url, false, $context);
            check(is_string($result), 'Deal HTTP fixture response');
            return [$result, $http_response_header];
        };
        [$page, $headers] = $send(null, '');
        check(str_contains($headers[0], ' 200 '), 'Authenticated Deal form');
        check(preg_match('/^Referrer-Policy: same-origin\s*$/mi', implode("\n", $headers))===1, 'Quotation form preserves same-origin browser context');
        if ($form===null) return $page;
        check(preg_match('/^Set-Cookie: (BREBO_CRM_OPPORTUNITY_FORM=[^;\r\n]+)/mi', implode("\n", $headers), $cookie)===1, 'Deal form session cookie');
        if (preg_match('/name="csrf" value="([a-f0-9]{64})"/', $page, $csrf)!==1) {
            // Access-restricted studio pages have no mutation form. Keep the existing
            // server-side rejection assertions independent of the hidden UI.
            check($expected>=400, 'A successful quotation action requires a visible form');
            [$overview,$overviewHeaders]=$send(null,'; '.$cookie[1],str_replace('&tab=offertes','&tab=overzicht',$url));
            check(str_contains($overviewHeaders[0],' 200 '), 'Authenticated Deal overview fixture');
            check(preg_match('/name="csrf" value="([a-f0-9]{64})"/',$overview,$csrf)===1,'Deal overview form session');
        }
        [$result, $headers] = $send($form + ['csrf'=>$csrf[1]], '; '.$cookie[1]);
        check(str_contains($headers[0], ' '.$expected.' ') && str_contains($result.implode("\n", $headers), $marker),
            'Unexpected Deal HTTP result for '.($form['action'] ?? 'transition').': '.$headers[0].' '.strip_tags($result));
        return $result;
    };
}

$dsn=getenv('OFFICE_QUOTATION_CI_DSN')?:'mysql:host=127.0.0.1;dbname=quotation_chain_ci;charset=utf8mb4';
if (!preg_match('/^mysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=quotation_chain_ci;charset=utf8mb4$/D',$dsn)) throw new RuntimeException('Only the disposable loopback quotation database is supported.');
$db = new PDO($dsn, 'quotation_chain_ci',
    (string)getenv('OFFICE_QUOTATION_CI_DB_PASSWORD'), [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
check($db->query('SELECT DATABASE()')->fetchColumn()==='quotation_chain_ci', 'Unexpected database');
check((int)$db->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0, 'Disposable database must be empty');
foreach (array_merge(OfficeCrmRelationsSchema::statements(), OfficeCrmOpportunitySchema::statements()) as $sql) $db->exec($sql);
foreach ([
    'office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,active TINYINT,can_edit_crm TINYINT)',
    'office_operator_sessions(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED,expires_at DATETIME,revoked_at DATETIME NULL)',
    'office_module_permissions(operator_id BIGINT UNSIGNED,module VARCHAR(32),permission VARCHAR(32))',
    'office_calc_crm_drafts(id BIGINT UNSIGNED PRIMARY KEY,opportunity_id BIGINT UNSIGNED,calculation_id BIGINT UNSIGNED,crm_revision BIGINT,created_by BIGINT,project_id BIGINT NULL)',
    'office_calc_crm_draft_collaborators(draft_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED)',
    'office_calc_deal_revision_reviews(draft_id BIGINT UNSIGNED,deal_revision BIGINT,reviewed_by BIGINT,UNIQUE(draft_id,deal_revision))',
    'calculations(id BIGINT UNSIGNED PRIMARY KEY,office_calculation_id BIGINT UNSIGNED,office_project_id BIGINT UNSIGNED NULL)',
    "calculation_versions(id BIGINT UNSIGNED PRIMARY KEY,calculation_id BIGINT UNSIGNED,version_no INT,direct_cost DECIMAL(22,8) DEFAULT 0,status VARCHAR(24) NOT NULL DEFAULT 'draft')",
    "calculation_lines(id BIGINT UNSIGNED PRIMARY KEY,version_id BIGINT UNSIGNED,line_type VARCHAR(24) NOT NULL DEFAULT 'item',quantity DECIMAL(18,4),labour_unit_cost DECIMAL(18,4),description VARCHAR(255),sort_order INT DEFAULT 0,material_unit_cost DECIMAL(18,4) DEFAULT 0,equipment_unit_cost DECIMAL(18,4) DEFAULT 0,subcontracting_unit_cost DECIMAL(18,4) DEFAULT 0,other_unit_cost DECIMAL(18,4) DEFAULT 0,
        code VARCHAR(191),unit VARCHAR(32),calc_net_quantity DECIMAL(18,4),calc_labor_norm DECIMAL(18,4),calc_labor_hours DECIMAL(18,4),calc_labor_hourly_rate DECIMAL(18,4),calc_labor_driver VARCHAR(16),calc_labor_rate_code VARCHAR(32),
        price_source_type VARCHAR(32),source_details TEXT,source_reference VARCHAR(255),source_supplier VARCHAR(255),source_unit_price DECIMAL(18,4),source_price_date DATE)",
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
$db->exec("INSERT INTO office_operator_accounts VALUES(7,1,1),(8,1,1),(9,1,1)");
$db->exec("INSERT INTO office_module_permissions VALUES(7,'projects','create')");

// Explicit CRM permissions for authorized synthetic CI operators.
$db->exec("INSERT INTO office_module_permissions VALUES
    (7,'crm','read_all'),
    (7,'crm','edit'),
    (7,'crm','assign'),
    (8,'crm','read_all'),
    (8,'crm','edit'),
    (9,'crm','read_all'),
    (9,'crm','edit')");

$db->prepare('INSERT INTO office_calc_crm_drafts VALUES(12,?,456,1,7,NULL)')->execute([$deal]);
$db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(12,8)');
$db->exec('INSERT INTO calculations(id,office_calculation_id) VALUES(55,456)');
$db->exec("INSERT INTO calculation_versions(id,calculation_id,version_no,status) VALUES(21,55,1,'draft'),(22,55,2,'draft'),(23,55,3,'external_history')");
$db->exec("INSERT INTO calculation_lines (id,version_id,description,quantity,labour_unit_cost,material_unit_cost)
    VALUES(61,21,'Eerdere regel',1.2500,42.7500,0),(62,22,'Gemengde regel',1.2345,4.3212,2.3876)");
$article=['contract'=>'office-material-price-v1','supplier_article_id'=>77,'price_id'=>88,'import_id'=>99,
    'article_code'=>'CI-ARTICLE','supplier'=>'CI supplier','unit'=>'m','net_price'=>'2.3876','currency'=>'EUR'];
$db->prepare("UPDATE calculation_lines SET code='M:mixed',unit='m',calc_net_quantity='1.2000',calc_labor_norm='0.5000',calc_labor_hours='0.6172',calc_labor_hourly_rate='8.6424',calc_labor_driver='norm',calc_labor_rate_code='MONTAGE',
    price_source_type='article',source_details=?,source_reference='sales:price:88',source_supplier='CI supplier',source_unit_price='2.3876',source_price_date='2026-12-10' WHERE id=62")
    ->execute([json_encode($article,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
$db->exec('UPDATE calculation_versions SET direct_cost=(SELECT quantity*(labour_unit_cost+material_unit_cost)
    FROM calculation_lines WHERE id=62) WHERE id=22');
$original = $db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$http = dealHttp($office, $db, $deal, $dsn);
$draftForm = ['action'=>'create_quotation_draft','source_draft'=>12,'source_version'=>2];
$ownerPage=$http(7,null,200);
check(str_contains($ownerPage,'Offerteconcept maken · calculatie #12 revisie 2')
    && !str_contains($ownerPage,'Offerteconcept maken · calculatie #12 revisie 3')
    && !str_contains($ownerPage,'source_draft=12&amp;source_version=3'),
    'Historical external version is not a selectable quotation source');
$http(7,array_replace($draftForm,['source_version'=>3]),409,'Unieke calculatiebron niet beschikbaar');
check((int)$db->query('SELECT COUNT(*) FROM office_quotations')->fetchColumn()===0,'Historical source POST creates no quotation');
check(!str_contains($http(9, null, 200), 'Offerteconcept maken · calculatie #12'), 'Unassigned CRM actor cannot see private calculation source');
$http(7, $draftForm + ['csrf'=>'invalid'], 403, 'formulierbeveiliging');
$http(7, $draftForm, 303, 'tab=offertes');
$http(7, $draftForm, 303, 'tab=offertes');
$quotation = (int)$db->query('SELECT id FROM office_quotations')->fetchColumn();
check($quotation>0 && (int)$db->query('SELECT COUNT(*) FROM office_quotations')->fetchColumn()===1
    && (int)$db->query('SELECT calculation_id FROM office_quotations')->fetchColumn()===456, 'One draft linked to the Office calculation ID');
$binding=$db->prepare('SELECT cost_json,cost_sha256 FROM office_quotation_budget_bindings WHERE quotation_id=? AND quotation_version=?');
$binding->execute([$quotation,1]);
$bound=$binding->fetch(PDO::FETCH_ASSOC);
$parts=json_decode($bound['cost_json'],true,512,JSON_THROW_ON_ERROR)['lines'];
$execution=json_decode($bound['cost_json'],true,512,JSON_THROW_ON_ERROR)['execution_snapshot'];
check(count($execution['rows'])===1 && $execution['rows'][0]['physical_quantity']==='1.2345'
    && $execution['rows'][0]['unit']==='m' && $execution['rows'][0]['labor']['norm']==='0.5000'
    && $execution['labor_summary']['hours']==='0.6172' && $execution['rows'][0]['price_source']['price_id']==='88',
    'One unique physical source with exact norm/hours/article price for both cost components');
check(hash('sha256',$bound['cost_json'])===$bound['cost_sha256'] &&
    array_column($parts,'cost_type')===['labor','material'] &&
    array_column($parts,'quantity_decimal')===['1.2345','1.2345'] &&
    array_column($parts,'unit_cost_decimal')===['4.3212','2.3876'],'Exact mixed-cost quotation handoff');
$priceForm = ['action'=>'set_quotation_sale_price','quotation_id'=>$quotation,'quotation_version'=>1,'sale_price'=>'125.67',
    'term_schedule'=>"20% Bij opdracht\n12,5% Na opname\n67,5% Bij overdracht"];
$approvalForm = ['action'=>'approve_quotation','quotation_id'=>$quotation,'quotation_version'=>2];
$issueForm = ['action'=>'issue_quotation_number','quotation_id'=>$quotation,'quotation_version'=>2];
$http(8, ['action'=>'approve_quotation','quotation_id'=>$quotation,'quotation_version'=>1], 409, 'verkoopprijs');
$http(7, array_replace($priceForm, ['term_schedule'=>'80% Onvolledig']), 409, '100%');
$http(7, $priceForm, 303, 'tab=offertes');
$http(7, $priceForm, 409, 'Actuele conceptofferte');
$studioPage=$http(7,null,200);
check(str_contains($studioPage,'quotation-studio-grid') && str_contains($studioPage,'quotation-studio-paper')
    && str_contains($studioPage,'quotation-studio-history') && str_contains($studioPage,'125,67')
    && str_contains($studioPage,'PDF-preview bekijken'),'Offertestudio shows the current saved draft, preview, investment and collapsed history');
$collaboratorPage=$http(8,null,200);
check(str_contains($collaboratorPage,'quotation-studio-paper') && str_contains($collaboratorPage,'PDF-preview bekijken'),
    'Assigned collaborator retains access to the saved concept preview');
$unassignedPage=$http(9,null,200);
check(str_contains($unassignedPage,'Conceptinhoud niet beschikbaar')
    && !str_contains($unassignedPage,'quotation-studio-grid')
    && !str_contains($unassignedPage,'quotation-studio-paper')
    && !str_contains($unassignedPage,'Gemengde regel'),
    'Private concept content is restricted to authorised draft participants');
$preview=$http(7, ['action'=>'preview_quotation_pdf','quotation_id'=>$quotation,'quotation_version'=>2], 200, 'Content-Type: application/pdf');
check(str_starts_with($preview,'%PDF-'), 'Priced quotation concept has a real PDF preview');
$http(7, $approvalForm, 409, 'andere bevoegde medewerker');
$http(9, $approvalForm, 409, 'bevoegdheid ontbreekt');
$http(7, $issueForm, 409, 'Offertenummer niet vastgelegd');
$binding->execute([$quotation,2]);
check($binding->fetch(PDO::FETCH_ASSOC)===$bound, 'Price editing preserves the original cost basis');
// Reproduce a still-editable quotation created before Office IDs were stored.
$db->prepare('UPDATE office_quotations SET calculation_id=55 WHERE id=?')->execute([$quotation]);
check(str_contains($http(8, null, 200), 'Offerteversie goedkeuren'), 'Second operator sees approval action');
$http(8, $approvalForm, 303, 'tab=offertes');
$approved = $db->query('SELECT approved_by,calculation_id FROM office_quotations')->fetch(PDO::FETCH_ASSOC);
check($approved===['approved_by'=>8,'calculation_id'=>456], 'Separate reviewer and original draft linked to the canonical Office calculation');
$http(7, array_replace($priceForm,['quotation_version'=>2]), 409, 'Actuele conceptofferte');
$http(9, $issueForm, 409, 'Offertenummer niet vastgelegd');
$http(7, $issueForm, 303, 'tab=offertes');
$http(7, $issueForm, 303, 'tab=offertes');
$number = OfficeOrderNumbers::quotation($db,$quotation,2);
check($number==='O-000001-01' && (int)$db->query('SELECT COUNT(*) FROM office_order_quotation_numbers')->fetchColumn()===1,'Stable exact O-number');
$snapshotHash=$db->query('SELECT snapshot_sha256 FROM office_quotation_versions WHERE version=2')->fetchColumn();
$review = new OfficeCalcDealRevisionGuard($db);
$review->review(12,7,3,static fn(PDO $db,int $actor,int $id): bool => $actor===7 && $id===$deal);
check((int)$db->query('SELECT reviewed_by FROM office_calc_deal_revision_reviews WHERE draft_id=12 AND deal_revision=3')->fetchColumn()===7,'Calculation revision review');

foreach (['1.0000' => '1', '2.5000' => '2,5', '10.0100' => '10,01'] as $quantity => $expected) {
    check(\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::displayQuantity($quantity) === $expected, 'Quotation quantity display: '.$quantity);
}

$storage = sys_get_temp_dir().'/brebo-quotation-ci-'.bin2hex(random_bytes(8));
check(mkdir($storage,0700),'Private test storage');
try {
    $db->beginTransaction();
    $pdf = (new OfficeIssuedQuotationPdf($db,new OfficePrivateFileStorage($storage)))->issue($deal,$quotation,2);
    $db->commit();
    check($number==='O-000001-01' && str_contains($pdf['bytes'],$number) && str_contains($pdf['bytes'],'1,2345 x Gemengde regel')
        && str_contains($pdf['bytes'],'125,67') && $pdf['sha256']===hash('sha256',$pdf['bytes']),'Issued PDF identity');
    $document = $db->query('SELECT * FROM office_issued_quotation_documents')->fetch(PDO::FETCH_ASSOC);
    check((int)$document['quotation_version']===2 && $document['quotation_number']===$number
        && $document['snapshot_sha256']===$snapshotHash && $document['document_sha256']===$pdf['sha256'],'Issued document register');

    $db->exec("INSERT INTO office_mail_mailboxes VALUES(1,'sender@example.invalid','CI sender','personal','7',1)");
    $capture = $storage.'/message.eml';
    $captureCommand = $storage.'/sendmail-fixture';
    file_put_contents($captureCommand, "#!/bin/sh\nset -eu\n"
        .'[ "$#" -eq 4 ] && [ "$1" = -f ] && [ "$2" = sender@example.invalid ] && [ "$3" = -- ] && [ "$4" = buyer@example.invalid ] || exit 1' . "\n"
        .'/bin/cat >> '.escapeshellarg($capture)."\n");
    check(chmod($captureCommand,0700), 'Executable local mail capture');
    $runner = new NativeStdinCommandRunner([$captureCommand]);
    $adapter = new OfficeMailPostfixTransportAdapter(new PostfixSendmailTransport($runner,true,$captureCommand));
    $dispatch = new OfficeMailOutboundDispatchService($db,new OfficeMailOutboundDeliveryRepository($db));
    $dispatchQuote = fn(array $attachment) => $dispatch->dispatch('7',1,'buyer@example.invalid',$number,'CI quotation',
        hash('sha256','issued-quotation:'.$quotation.':2'),[$adapter,'send'],$attachment);
    reject(fn()=>$dispatchQuote(array_replace($pdf,['bytes'=>$pdf['bytes'].'wrong'])),'PDF');
    $receipt = $dispatchQuote($pdf);
    reject(fn()=>$dispatchQuote($pdf),'Verzendaanvraag is al geregistreerd');
    $delivery = $db->query('SELECT * FROM office_issued_quotation_deliveries')->fetch(PDO::FETCH_ASSOC);
    $mime = file_get_contents($capture);
    check(is_string($mime) && substr_count(str_replace(["\r","\n"],'',$mime),base64_encode($pdf['bytes']))===1
        && (int)$delivery['quotation_version']===2 && $delivery['document_sha256']===$pdf['sha256']
        && $delivery['transport_reference']===$receipt['reference'],'Exact PDF and transport evidence');

    $db->exec("INSERT INTO office_documents VALUES(50,51,'active')");
    $db->prepare('INSERT INTO office_document_originals VALUES(51,25,?)')->execute([hash('sha256','Synthetic CI acceptance')]);
    $db->exec("INSERT INTO office_document_contexts VALUES(50,'organization','1','correspondence')");
    $http(7, ['stage'=>'won'], 303, 'updated=');
    $acceptance = new OfficeIssuedQuotationProjectAcceptance($db);
    reject(fn()=>$acceptance->accept(7,$deal,$quotation,1,50),'Registered quotation version unavailable');
    reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Deal gewijzigd');
    check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,'Failed acceptance rolled back');
    reject(fn()=>$acceptance->reviewAwardedRevision(99,$deal,$quotation,2,4),'Geen bevoegdheid');
    reject(fn()=>$acceptance->reviewAwardedRevision(7,$deal,$quotation,2,3),'Deal opnieuw gewijzigd');
    $http(7, ['action'=>'review_issued_quotation_revision','quotation_id'=>$quotation,'quotation_version'=>2,'deal_revision'=>4], 303, 'tab=offertes');
    $acceptance->reviewAwardedRevision(7,$deal,$quotation,2,4);
    check((int)$db->query('SELECT COUNT(*) FROM office_calc_deal_revision_reviews WHERE draft_id=12 AND deal_revision=4 AND reviewed_by=7')->fetchColumn()===1,
        'One review of the awarded Deal revision');
    // A recorded transport reference is insufficient if the delivered PDF hash
    // no longer matches the exact immutable issued quotation document.
    $db->exec("UPDATE office_issued_quotation_deliveries SET document_sha256='".str_repeat('a',64)."' WHERE quotation_id=$quotation AND quotation_version=2");
    try {
        reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Exact verzonden offerte-PDF of documenthash ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Mismatched delivered document must not persist acceptance');
        check((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===0,
            'Mismatched delivered document must not create a project');
    } finally {
        $db->prepare("UPDATE office_issued_quotation_deliveries SET document_sha256=? WHERE quotation_id=$quotation AND quotation_version=2")
            ->execute([$pdf['sha256']]);
    }
    // A missing confirmed delivery must also fail before any acceptance write.
    $db->exec("DELETE FROM office_issued_quotation_deliveries WHERE quotation_id=$quotation AND quotation_version=2");
    try {
        reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Exact verzonden offerte-PDF of documenthash ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Missing delivery must not persist acceptance');
    } finally {
        $db->prepare('INSERT INTO office_issued_quotation_deliveries
            (quotation_id,quotation_version,document_sha256,recipient,transport_reference) VALUES (?,2,?,?,?)')
            ->execute([$quotation,$pdf['sha256'],'buyer@example.invalid',$receipt['reference']]);
    }
    // A verified Finance flag must fail closed when the schema is missing,
    // without recording acceptance or creating a project.
    $db->exec('RENAME TABLE office_project_contracts TO office_project_contracts_unavailable');
    try {
        reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Financieel contractschema ontbreekt');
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
        reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Financieel contractschema ontbreekt');
        check((int)$db->query('SELECT COUNT(*) FROM office_commercial_acceptances')->fetchColumn()===0,
            'Incomplete schema must not persist acceptance');
        check((int)$db->query('SELECT COUNT(*) FROM office_projects')->fetchColumn()===0,
            'Incomplete schema must not create project');
    } finally {
        $db->exec('ALTER TABLE office_project_contracts CHANGE contract_amount_unavailable contract_amount DECIMAL(15,2) NOT NULL');
    }
    // Corruption after the trusted source verifier, inside the actual native writer,
    // must roll back project, acceptance, baseline and original quote bytes together.
    $db->exec("CREATE TRIGGER execution_source_rollback AFTER INSERT ON office_calc_work_budget_baselines FOR EACH ROW
        UPDATE office_quotation_budget_bindings SET cost_sha256=REPEAT('a',64) WHERE quotation_id=$quotation AND quotation_version=2");
    try {
        reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'uitvoeringsbronhash');
        foreach (['office_projects','office_project_memberships','office_commercial_acceptances','office_calc_crm_acceptance_transfers','office_calc_work_budget_baselines','office_calc_work_budget_lines'] as $table)
            check((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()===0,'Execution verification rollback: '.$table);
        $binding->execute([$quotation,2]);
        check($binding->fetch(PDO::FETCH_ASSOC)===$bound,'Execution rollback retains exact original cost/execution bytes');
    } finally { $db->exec('DROP TRIGGER execution_source_rollback'); }
    $http(7, ['action'=>'accept_issued_quotation','quotation_id'=>$quotation,'quotation_version'=>2,'evidence_document_id'=>50], 303, 'projecten/detail');
    $projectId = (int)$db->query('SELECT id FROM office_projects')->fetchColumn();
    $contract=$db->query('SELECT office_project_id,contract_amount,currency,status FROM office_project_contracts')->fetch(PDO::FETCH_ASSOC);
    check($contract!==false && (int)$contract['office_project_id']===$projectId
        && $contract['contract_amount']==='125.67' && $contract['currency']==='EUR'
        && $contract['status']==='accepted','Accepted quotation releases the exact Finance contract');
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Exactly one Finance contract created');

    $terms = $db->query('SELECT t.description,t.percentage,t.amount FROM office_project_terms t JOIN office_project_contracts c ON c.id=t.contract_id ORDER BY t.term_number')->fetchAll(PDO::FETCH_ASSOC);
    check(array_column($terms, 'description') === ['Bij opdracht','Na opname','Bij overdracht']
        && array_column($terms, 'percentage') === ['20.0000','12.5000','67.5000']
        && array_column($terms, 'amount') === ['25.13','15.71','84.83'], 'Issued schedule transferred with exact rounded contract amounts');

    require_once $office.'/src/Sales/OfficeSalesSchema.php';
    require_once $office.'/src/Sales/OfficeSalesService.php';
    require_once $office.'/src/Finance/OfficeFinanceAccess.php';
    require_once $office.'/src/Finance/OfficeFinanceSalesOverview.php';
    foreach (\Brebo\Office\Sales\OfficeSalesSchema::statements() as $statement) $db->exec($statement);
    $db->exec("INSERT INTO office_module_permissions VALUES (7,'finance','read'),(7,'finance','draft_edit')");
    $db->exec("UPDATE office_crm_relations SET street='CI straat 1',postal_code='1234 AB',city='CI plaats',country_code='NL' WHERE id=1");
    $db->exec("INSERT INTO office_crm_external_identities (provider_code,external_id,relation_id) VALUES ('moneybird','42',1)");
    $sales = new \Brebo\Office\Sales\OfficeSalesService($db, '7');
    $availableTerms = $sales->termChoices($projectId);
    check(count($availableTerms) === 3 && $availableTerms[0]['description'] === 'Bij opdracht',
        'Accepted order has an immediately available first invoice term');
    $termId = (int)$availableTerms[0]['id'];
    $date = '2026-12-12';
    $draft = $sales->termDraft($termId, $date);
    check($draft['net_cents'] === 2513 && $draft['gross_cents'] === 3041, 'Invoice retains exact agreed first term');
    $invoice = $sales->save([
        'office_project_id'=>$projectId, 'source_term_id'=>$termId, 'relation_id'=>1,
        'term_percent'=>'20.0000', 'invoice_date'=>$date, 'payment_days'=>'14',
        'lines'=>json_decode($draft['lines_json'], true, 32, JSON_THROW_ON_ERROR),
    ]);
    $delivery = $sales->prepare($invoice, 1, 'invoice', 'customer@example.invalid', 'CI-testfactuur', ['21'=>'99'], $date);
    $sales->dispatch($delivery, static fn()=>[
        'status'=>'ok', 'sales_invoice'=>[
            'id'=>'800', 'invoice_id'=>'CI-0001', 'contact_id'=>'42', 'workflow_id'=>'1',
            'document_style_id'=>'2', 'identity_id'=>'3', 'sent_at'=>'2026-12-12T10:00:00Z', 'state'=>'open',
        ],
    ], $date);
    $issuedInvoice = $sales->get($invoice);
    $sales->recordReceipt($invoice, (int)$issuedInvoice['revision'], '30.41', $date, 'CI-RECEIPT-1', $date);
    $paid = $sales->get($invoice);
    $overview = \Brebo\Office\Finance\OfficeFinanceSalesOverview::read($db, '7', $projectId, $date);
    check(\Brebo\Office\Sales\OfficeSalesService::status($paid, $date) === 'paid'
        && $overview['outstanding_gross_cents'] === 0 && $overview['unbilled_net_cents'] === 10054
        && count($sales->termChoices($projectId)) === 2, 'Receipt closes first term and remaining contract amounts reconcile');
    echo "ISSUED_QUOTATION_FIRST_TERM_RECEIPT=PASS\n";

    // Repeated acceptance must not duplicate Finance contracts or change their amount.
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Finance contract remains unique before duplicate acceptance');
    reject(fn()=>$acceptance->accept(7,$deal,$quotation,2,50),'Duplicate entry');
    check((int)$db->query('SELECT COUNT(*) FROM office_project_contracts')->fetchColumn()===1,
        'Duplicate acceptance must not create another Finance contract');
    check($db->query('SELECT contract_amount FROM office_project_contracts')->fetchColumn()==='125.67',
        'Duplicate acceptance must not change accepted contract amount');

    $db->beginTransaction();
    try {
        require_once $office.'/src/Quotation/OfficeIssuedQuotationCosts.php';
        $lines = \Brebo\Office\Quotation\OfficeIssuedQuotationCosts::read($db,$deal,$quotation,2);
        $reference = $db->query('SELECT evidence_reference FROM office_commercial_acceptances')->fetchColumn();
        $transfer = new \Brebo\Office\Quotation\OfficeDealQuotationTransfer($db);
        reject(fn()=>$transfer->transfer($deal,$quotation,2,$reference,$lines,
            static fn()=>throw new LogicException('Duplicate project writer called'),static fn()=>true),'already transferred');
    } finally { $db->rollBack(); }
    $stored = $db->query('SELECT q.quotation_version,q.accepted_sale_cents,l.quantity_decimal,l.unit_cost_decimal,l.budget_decimal,b.locked_at
        FROM office_deal_accepted_quotation_basis q JOIN office_calc_work_budget_baselines b ON b.acceptance_transfer_id=q.transfer_id
        JOIN office_calc_work_budget_lines l ON l.baseline_id=b.id ORDER BY l.unit_cost_decimal DESC')->fetchAll(PDO::FETCH_ASSOC);
    check(count($stored)===2 && array_column($stored,'quotation_version')===[2,2]
        && array_column($stored,'accepted_sale_cents')===[12567,12567]
        && array_column($stored,'quantity_decimal')===['1.2345','1.2345']
        && array_column($stored,'unit_cost_decimal')===['4.3212','2.3876']
        && array_column($stored,'budget_decimal')===['5.3345','2.9474'] && !empty($stored[0]['locked_at']),'Locked original costs');
    check((int)$db->query('SELECT evidence_document_id FROM office_commercial_acceptances')->fetchColumn()===50,'Exact acceptance document');
    foreach (['LockedBaselineLines','WorkingBudgetKpiProjection','ProjectBudgetReadModel','ProjectBudgetPanel'] as $class) require_once $office.'/src/WorkingBudget/'.$class.'.php';
    $budgetView=(new \Brebo\Office\WorkingBudget\ProjectBudgetReadModel($db))->forAuthorizedProject($projectId);
    check($budgetView['execution_snapshot']===$execution && count($budgetView['execution_snapshot']['rows'])===1
        && count($budgetView['cost_lines'])===2,'Exact immutable execution survives native acceptance transaction without component double count');
    $budgetHtml=\Brebo\Office\WorkingBudget\ProjectBudgetPanel::render($budgetView);
    check(str_contains($budgetHtml,'1,2345')&&str_contains($budgetHtml,'0,6172')&&str_contains($budgetHtml,'CI-ARTICLE'),
        'Actual project budget panel renders preserved physical quantity, hours and price identity');
    check($db->query('SELECT IF(COUNT(*)=1,MAX(status),NULL) FROM office_projects')->fetchColumn()==='preparation'
        && (int)$db->query('SELECT project_id FROM office_calc_crm_drafts WHERE id=12')->fetchColumn()===$projectId
        && $db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$original,'Single project and original calculation intact');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($storage,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $entry) $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    rmdir($storage);
}
printf("QUOTATION_FIXTURE number=%s version=2 pdf_sha256=%s mail_capture=1 project=%d budget_lines=2\n",
    $number, $pdf['sha256'], $projectId);
echo "ISSUED_QUOTATION_MARIADB_CHAIN=PASS\n";
