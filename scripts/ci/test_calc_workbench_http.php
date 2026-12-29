<?php
declare(strict_types=1);

/** Real login and workbench requests against an empty, disposable MariaDB fixture. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__.'/lib/calc_http_diagnostics.php';
$root = dirname(__DIR__, 2);
$office = $root.'/office-independent';
$dsn = getenv('OFFICE_CALC_CI_DSN') ?: 'mysql:host=127.0.0.1;port=3306;dbname=calc_workbench_ci;charset=utf8mb4';
if (!preg_match('/^mysql:host=127\.0\.0\.1;port=[0-9]{1,5};dbname=calc_workbench_ci;charset=utf8mb4$/D', $dsn)) {
    throw new RuntimeException('An explicit disposable loopback database is required.');
}
$user = getenv('OFFICE_CALC_CI_DB_USER') ?: 'root';
$password = getenv('OFFICE_CALC_CI_DB_PASSWORD') ?: '';
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false];
$admin = new PDO(str_replace(';dbname=calc_workbench_ci', '', $dsn), $user, $password, $options);
$admin->exec('CREATE DATABASE IF NOT EXISTS calc_workbench_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db = new PDO($dsn, $user, $password, $options);
function calcCheck(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException('CALC_HTTP_FAILED='.$name);
    echo 'CALC_HTTP_PASS='.$name."\n";
}
calcCheck($db->query('SELECT DATABASE()')->fetchColumn()==='calc_workbench_ci', 'isolated_database');
calcCheck((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()===0, 'empty_fixture');

foreach ([
    'office_operator_accounts(id BIGINT UNSIGNED PRIMARY KEY,username VARCHAR(128) UNIQUE,password_hash VARCHAR(255),active TINYINT,can_edit_crm TINYINT)',
    'office_operator_sessions(token_hash CHAR(64) PRIMARY KEY,operator_id BIGINT UNSIGNED,expires_at DATETIME,revoked_at DATETIME NULL)',
    'office_login_attempts(identity_hash CHAR(64) PRIMARY KEY,failures INT,window_started_at DATETIME)',
    'office_module_permissions(operator_id BIGINT UNSIGNED,module VARCHAR(32),permission VARCHAR(32))',
    'office_crm_opportunities(id BIGINT UNSIGNED PRIMARY KEY,revision BIGINT,stage VARCHAR(24),status VARCHAR(24),relation_id BIGINT UNSIGNED,contact_id BIGINT UNSIGNED,title VARCHAR(255),currency CHAR(3))',
    'office_calc_calculations(id BIGINT UNSIGNED PRIMARY KEY,project_id BIGINT UNSIGNED NULL)',
    'office_calc_crm_drafts(id BIGINT UNSIGNED PRIMARY KEY,opportunity_id BIGINT UNSIGNED,crm_revision BIGINT,project_id BIGINT UNSIGNED NULL,created_by BIGINT UNSIGNED,calculation_id BIGINT UNSIGNED UNIQUE,created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
    'calculations(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,office_project_id BIGINT UNSIGNED NULL,office_calculation_id BIGINT UNSIGNED UNIQUE,code VARCHAR(128) UNIQUE,title VARCHAR(255),status VARCHAR(24))',
    'calculation_versions(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,calculation_id BIGINT UNSIGNED,version_no INT,status VARCHAR(24),direct_cost DECIMAL(22,8) DEFAULT 0)',
    'calculation_lines(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,version_id BIGINT UNSIGNED,parent_id BIGINT UNSIGNED NULL,sort_order INT,line_type VARCHAR(32),code VARCHAR(128),description VARCHAR(500),unit VARCHAR(32),quantity DECIMAL(18,4),labour_unit_cost DECIMAL(18,4) DEFAULT 0,material_unit_cost DECIMAL(18,4) DEFAULT 0,equipment_unit_cost DECIMAL(18,4) DEFAULT 0,subcontracting_unit_cost DECIMAL(18,4) DEFAULT 0,other_unit_cost DECIMAL(18,4) DEFAULT 0,calc_labor_rate_code VARCHAR(32) NULL)',
    'office_calc_deal_revision_reviews(draft_id BIGINT UNSIGNED,deal_revision BIGINT,reviewed_by BIGINT,reviewed_at DATETIME,UNIQUE(draft_id,deal_revision))',
    'office_buildings(id BIGINT UNSIGNED PRIMARY KEY,building_name VARCHAR(255),active TINYINT NOT NULL DEFAULT 1)',
    'office_housing_types(id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED,code VARCHAR(32),name VARCHAR(128))',
    'office_projects(id BIGINT UNSIGNED PRIMARY KEY)',
    'office_project_memberships(project_id BIGINT UNSIGNED,operator_id BIGINT UNSIGNED,permission VARCHAR(16),PRIMARY KEY(project_id,operator_id))',
    'office_project_buildings(project_id BIGINT UNSIGNED,building_id BIGINT UNSIGNED,PRIMARY KEY(project_id,building_id))',
    'office_crm_leads(id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED,converted_opportunity_id BIGINT UNSIGNED)',
    'office_crm_deal_buildings(opportunity_id BIGINT UNSIGNED,building_id BIGINT UNSIGNED)',
    'office_calc_line_building_sources(calculation_line_id BIGINT UNSIGNED PRIMARY KEY,building_id BIGINT UNSIGNED,building_element_id BIGINT UNSIGNED,building_element_revision BIGINT UNSIGNED)',
    'office_quotations(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,relation_id BIGINT UNSIGNED,opportunity_id BIGINT UNSIGNED,contact_id BIGINT UNSIGNED,calculation_id BIGINT UNSIGNED,calculation_version INT,quotation_type VARCHAR(32),title VARCHAR(255),status VARCHAR(24),currency CHAR(3),version INT,created_by BIGINT UNSIGNED,amount_ex_vat_cents BIGINT DEFAULT 0,updated_at DATETIME,approved_by BIGINT UNSIGNED,approved_at DATETIME)',
    'office_quotation_versions(quotation_id BIGINT UNSIGNED,version INT,snapshot_json LONGTEXT,snapshot_sha256 CHAR(64),created_by BIGINT UNSIGNED,PRIMARY KEY(quotation_id,version))',
    'office_quotation_budget_bindings(quotation_id BIGINT UNSIGNED,quotation_version INT,opportunity_id BIGINT UNSIGNED,draft_id BIGINT UNSIGNED,calculation_version INT,cost_json LONGTEXT,cost_sha256 CHAR(64),PRIMARY KEY(quotation_id,quotation_version))',
] as $table) $db->exec('CREATE TABLE '.$table.' ENGINE=InnoDB');
// Reuse the native reviewed tables, including the actual document FKs and JSON audit columns.
foreach (['deployment/vps/sql/office-building-elements-REVIEW.sql','deployment/vps/sql/office-building-element-grants-REVIEW.sql',
    'deployment/vps/sql/office-building-register-grants-REVIEW.sql','deployment/vps/sql/office-building-audit-REVIEW.sql',
    'deployment/hostinger/sql/office-test-building-dwellings-schema-review.sql'] as $schemaFile) {
    $schema=preg_replace('/^--[^\n]*$/m','',file_get_contents($office.'/'.$schemaFile));
    foreach (explode(';',$schema) as $statement) if(trim($statement)!=='')$db->exec($statement);
}
require_once $office.'/src/Documents/OfficeDocumentRegistry.php';
require_once $office.'/src/Documents/OfficePrivateFileStorage.php';
foreach (\Brebo\Office\Documents\OfficeDocumentRegistry::schema() as $statement)$db->exec($statement);
foreach (['Calculation/OfficeCalcDraftPriceSourceSchema', 'Crm/OfficeOrderNumbers'] as $class) require_once $office.'/src/'.$class.'.php';
foreach (\Brebo\Office\Calculation\OfficeCalcDraftPriceSourceSchema::columns() as $name=>$definition) {
    $db->exec('ALTER TABLE calculation_lines ADD COLUMN '.$name.' '.$definition);
}
$db->exec(\Brebo\Office\Crm\OfficeOrderNumbers::SCHEMA);
$db->exec(\Brebo\Office\Crm\OfficeOrderNumbers::QUOTATION_SCHEMA);
$db->exec('CREATE TABLE office_development_migrations(migration_id VARCHAR(190) PRIMARY KEY,checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
require_once $root.'/scripts/deployment/office_test_calc_commercial_migration.php';
officeTestMigrateCalcCommercial($db,$office);
officeTestMigrateCalcCommercial($db,$office);
calcCheck((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===1,'commercial_migration_idempotent');
require_once $root.'/scripts/deployment/office_test_calc_structure_migration.php';
officeTestMigrateCalcStructure($db,$office);
officeTestMigrateCalcStructure($db,$office);
calcCheck((int)$db->query('SELECT COUNT(*) FROM office_development_migrations')->fetchColumn()===2,'structure_migration_idempotent');
$printProfileSchema=OfficeCalcWorkbenchSchemaPlan::source($office,'print_profiles');
foreach($printProfileSchema['statements'] as $statement)$db->exec($statement);
OfficeCalcWorkbenchSchemaPlan::verify($db,'print_profiles');
$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$printProfileSchema['id'],$printProfileSchema['checksum']]);
require_once $root.'/scripts/deployment/office_test_calc_units_migration.php';
officeTestMigrateCalcUnits($db,$office);
officeTestMigrateCalcUnits($db,$office);
calcCheck((int)$db->query("SELECT COUNT(*) FROM office_development_migrations WHERE migration_id='calc-unit-catalog-20261212-v1'")->fetchColumn()===1,'unit_catalog_migration_idempotent');
require_once $root.'/scripts/deployment/office_test_calc_external_history_migration.php';
// Real disposable MariaDB starts with the same missing prerequisite as Office-test.
$externalFeatures=['external_labor','external_history'];
$externalPlan=static fn()=>OfficeCalcWorkbenchSchemaPlan::plan($db,$office,$externalFeatures);
$registryCount=static fn()=>(int)$db->query("SELECT COUNT(*) FROM office_development_migrations WHERE migration_id LIKE 'calc-external-%'")->fetchColumn();
$rejectExternal=static function()use($db,$office):bool {
    try{officeTestMigrateCalcExternalHistory($db,$office);}catch(RuntimeException $e){return str_starts_with($e->getMessage(),'CALC_EXTERNAL_SCHEMA_REQUIRES_REVIEW_');}
    return false;
};
$db->exec("INSERT INTO calculation_lines(id,version_id,quantity,labour_unit_cost,material_unit_cost,source_details) VALUES(1,99,3.1250,42.6000,17.1000,'prior_fixture')");
$priorRow=static fn()=>$db->query('SELECT quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost,source_details FROM calculation_lines WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$priorValues=$priorRow();
$beforeMigration=$externalPlan();
calcCheck($beforeMigration['external_labor']['status']==='PENDING'&&$beforeMigration['external_history']['status']==='PENDING'&&$registryCount()===0,'external_missing_parents_plan_read_only');
calcCheck(OfficeCalcWorkbenchSchemaPlan::plan($db,$office,['external_history'])['external_history']['status']==='BLOCKED','external_history_without_registered_labor_blocked');
$db->exec('ALTER TABLE calculation_lines ADD COLUMN calc_labor_norm DECIMAL(18,4) NULL DEFAULT NULL');
calcCheck($externalPlan()['external_labor']['status']==='BLOCKED'&&$rejectExternal()&&$registryCount()===0,'external_partial_schema_blocked_without_ddl');
calcCheck(!isset(OfficeCalcWorkbenchSchemaPlan::metadata($db)['tables']['office_calc_external_version_sources']),'external_no_child_ddl_on_partial_parent');
$db->exec('ALTER TABLE calculation_lines DROP COLUMN calc_labor_norm');
officeTestMigrateCalcExternalHistory($db,$office);
officeTestMigrateCalcExternalHistory($db,$office);
$verified=$externalPlan();
calcCheck($verified['external_labor']['status']==='READY'&&$verified['external_history']['status']==='READY'&&$registryCount()===2,'external_history_migration_idempotent');
calcCheck($priorRow()===$priorValues&&$db->query('SELECT calc_labor_norm,calc_labor_hours,calc_labor_hourly_rate,calc_labor_driver FROM calculation_lines WHERE id=1')->fetch(PDO::FETCH_ASSOC)===['calc_labor_norm'=>null,'calc_labor_hours'=>null,'calc_labor_hourly_rate'=>null,'calc_labor_driver'=>null],'external_existing_costs_and_quantities_unchanged');
$record=$db->prepare('UPDATE office_development_migrations SET checksum=? WHERE migration_id=?');
$record->execute([str_repeat('0',64),$verified['external_labor']['migration_id']]);
calcCheck($externalPlan()['external_labor']['status']==='BLOCKED'&&$rejectExternal(),'external_migration_checksum_drift_blocks');
$record->execute([$verified['external_labor']['checksum'],$verified['external_labor']['migration_id']]);
$db->prepare('DELETE FROM office_development_migrations WHERE migration_id=?')->execute([$verified['external_history']['migration_id']]);
calcCheck($externalPlan()['external_history']['status']==='BLOCKED'&&$rejectExternal(),'external_unregistered_existing_child_requires_review');
$db->prepare('INSERT INTO office_development_migrations(migration_id,checksum) VALUES(?,?)')->execute([$verified['external_history']['migration_id'],$verified['external_history']['checksum']]);
calcCheck($externalPlan()['external_history']['status']==='READY'&&$priorRow()===$priorValues,'external_migration_restored_fixture_verified');
$db->exec('ALTER TABLE office_calc_external_version_sources ADD CONSTRAINT fk_external_ci_duplicate_actor FOREIGN KEY(reviewed_by) REFERENCES calculation_versions(id)');
calcCheck($externalPlan()['external_history']['status']==='BLOCKED'&&$rejectExternal(),'external_duplicate_foreign_key_blocks');
$db->exec('ALTER TABLE office_calc_external_version_sources DROP FOREIGN KEY fk_external_ci_duplicate_actor');
calcCheck($externalPlan()['external_history']['status']==='READY','external_exact_foreign_keys_restored_fixture');

$db->exec('DELETE FROM calculation_lines WHERE id=1');
$db->exec('ALTER TABLE calculation_lines AUTO_INCREMENT=1');
$db->exec('CREATE TABLE office_test_site_administrators(operator_id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB');
$sql = preg_replace('/^--[^\n]*$/m', '', file_get_contents($office.'/deployment/vps/sql/office-calc-collaboration-REVIEW.sql'));
foreach (explode(';', $sql) as $statement) if (trim($statement)!=='') $db->exec($statement);
$credentials = [];
$insert = $db->prepare('INSERT INTO office_operator_accounts VALUES(?,?,?,1,?)');
foreach (['owner'=>7,'editor'=>8,'outsider'=>9,'reader'=>10] as $role=>$id) {
    $credentials[$role] = ['id'=>$id,'username'=>'calc-ci-'.$role,'password'=>bin2hex(random_bytes(24))];
    $insert->execute([$id,$credentials[$role]['username'],password_hash($credentials[$role]['password'],PASSWORD_DEFAULT),$role==='reader'?0:1]);
}
$db->exec("INSERT INTO office_crm_opportunities VALUES(11,1,'proposal','open',1,NULL,'FICTIEF actueel dossier','EUR');
    INSERT INTO office_calc_calculations VALUES(101,NULL);
    INSERT INTO office_calc_crm_drafts(id,opportunity_id,crm_revision,created_by,calculation_id) VALUES(1,11,1,7,101);
    INSERT INTO office_calc_crm_draft_collaborators VALUES(1,8,7);
    INSERT INTO office_order_number_series(calculation_id) VALUES(101);
    INSERT INTO office_buildings(id,building_name) VALUES(4,'FICTIEF gebouw');
    INSERT INTO office_crm_deal_buildings VALUES(11,4);
    INSERT INTO office_building_elements(id,building_id,revision,quantity,unit,description,classification_code,housing_type_id,element_code,source_kind,source_reference)
    VALUES(19,4,2,16,'st','FICTIEVE kozijnen','31',NULL,'K01','drawing','FICTIEVE kozijnstaat revisie 2')");

$db->exec('INSERT INTO office_test_site_administrators VALUES(7)');
// Explicit CRM permissions for the disposable Calc HTTP fixture.
$db->exec("INSERT INTO office_module_permissions VALUES
    (7,'crm','read_all'),(7,'crm','edit'),
    (8,'crm','read_all'),(8,'crm','edit'),
    (9,'crm','read_all'),(9,'crm','edit'),
    (10,'crm','read_all')");

$listener = stream_socket_server('tcp://127.0.0.1:0');
calcCheck(is_resource($listener), 'loopback_listener');
$address = stream_socket_get_name($listener, false);
fclose($listener);
$temp = sys_get_temp_dir().'/brebo-calc-http-'.bin2hex(random_bytes(6));
calcCheck(mkdir($temp,0700), 'private_fixture_directory');
mkdir($temp.'/documents',0700);mkdir($temp.'/sessions',0700);
$storage=new \Brebo\Office\Documents\OfficePrivateFileStorage($temp.'/documents');
$registry=new \Brebo\Office\Documents\OfficeDocumentRegistry($db);
$documentBytes="Merk;Omschrijving;Aantal;Breedte (mm);Hoogte (mm);Pagina\nDOC-K01;SOURCE_ONLY_FICTITIOUS_16;16;1200;1500;3";
file_put_contents($temp.'/document.csv',$documentBytes);
$storedDocument=$storage->put($temp.'/document.csv');
$documentId=$registry->register($storedDocument,'FICTIEVE gecontroleerde kozijnstaat','FICTIEVE-bron.csv','text/csv','calc_http_fixture');
file_put_contents($temp.'/hidden.csv',"Merk;Aantal\nHIDDEN_SOURCE_FICTITIOUS;999");
$hiddenDocumentId=$registry->register($storage->put($temp.'/hidden.csv'),'FICTIEVE afgeschermde documenttitel','FICTIEF-afgeschermd.csv','text/csv','calc_http_fixture');
$router = $temp.'/router.php';
file_put_contents($router, '<?php $_SERVER["HTTPS"]="on"; $path=parse_url($_SERVER["REQUEST_URI"],PHP_URL_PATH); '
    .'$routes=["/office-test/inloggen"=>"office-login.php","/office-test/calculatie"=>"office-calc-crm-workbench.php","/office-test/calculatie/samenwerken"=>"office-calc-crm-workbench.php"]; '
    .'if(!isset($routes[$path])){http_response_code(404);exit;} require '.var_export($office.'/public/',true).'.$routes[$path];');
$env = array_merge(getenv(), [
    'OFFICE_BASE_PATH'=>'/office-test','OFFICE_PUBLIC_HOST'=>$address,
    'OFFICE_INTAKE_PDO_DSN'=>$dsn,'OFFICE_INTAKE_DB_USER'=>$user,'OFFICE_INTAKE_DB_PASSWORD'=>$password,
    'OFFICE_LOGIN_ENABLED'=>'enabled','OFFICE_CRM_SESSION_MODE'=>'enabled',
    'OFFICE_TEST_CRM_ENABLED'=>'enabled','OFFICE_CRM_AUTH_MODE'=>'session_only',
    'OFFICE_CALC_DRAFT_COLLABORATION_ENABLED'=>'enabled','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_LABOR_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_QUANTITY_ADJUSTMENTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_COMPONENT_ADJUSTMENTS_ENABLED'=>'enabled',
    'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED'=>'enabled','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_BUILDING_ELEMENT_LINK_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_DRAFT_MATERIALS_ENABLED'=>'enabled',
    'OFFICE_CALC_BUILDING_CONTEXT_ENABLED'=>'enabled',
    'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_QUOTATIONS_SCHEMA_VERIFIED'=>'enabled','OFFICE_CRM_ORDER_QUOTATION_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_NATIVE_PROJECTS_ENABLED'=>'enabled','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_CALC_CRM_SCHEMA_VERIFIED'=>'disabled',
    'OFFICE_TEST_BUILDING_DWELLINGS_SCHEMA_VERIFIED'=>'enabled','OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_BUILDING_ELEMENT_GRANTS_SCHEMA_VERIFIED'=>'enabled','OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED'=>'enabled',
    'OFFICE_DOCUMENT_STORAGE_ROOT'=>$temp.'/documents',
    'BREBO_DOCUMENT_EXTRACTION_ENDPOINT'=>'','DOCUMENT_EXTRACTION_TOKEN'=>'',
    'OFFICE_MAIL_OUTBOUND_ENABLED'=>'disabled','OFFICE_SALES_SEND_ENABLED'=>'disabled',
    'OFFICE_PAYMENT_ENABLED'=>'disabled','OFFICE_BANK_API_ENABLED'=>'disabled','OFFICE_WEBHOOK_ENABLED'=>'disabled',
]);
$php = [PHP_BINARY];
if (is_string(php_ini_loaded_file())) array_push($php,'-c',php_ini_loaded_file());
$process = proc_open(array_merge($php,['-d','session.save_path='.$temp.'/sessions','-S',$address,$router]),[0=>['file','/dev/null','r'],1=>['file',$temp.'/http.log','w'],2=>['file',$temp.'/http.log','a']],$pipes,null,$env);
calcCheck(is_resource($process), 'http_server_process_started');

// proc_open() returning a process does not mean the PHP built-in server has
// bound its loopback socket. Wait for the listener before issuing HTTP requests;
// otherwise a fast CI runner can hit CALC_HTTP_TRANSPORT during startup.
$serverReady = false;
$startupDeadline = microtime(true) + 8.0;
do {
    $serverState = proc_get_status($process);
    if (!$serverState['running']) break;
    $probe = @stream_socket_client('tcp://'.$address, $probeErrno, $probeError, 0.15, STREAM_CLIENT_CONNECT);
    if (is_resource($probe)) {
        fclose($probe);
        $serverReady = true;
        break;
    }
    usleep(50000);
} while (microtime(true) < $startupDeadline);
if (!$serverReady) {
    $serverState = proc_get_status($process);
    if ($serverState['running']) proc_terminate($process);
    throw new RuntimeException($serverState['running']
        ? 'CALC_HTTP_SERVER_START_TIMEOUT'
        : 'CALC_HTTP_SERVER_EXITED_DURING_START');
}
calcCheck(true, 'http_server_ready');
$cookies = [];
$send = static function(string $role,string $path,?array $form=null,array $extraHeaders=[]) use ($address,&$cookies,$process,$temp): array {
    static $request = 0;
    ++$request;
    $header = ['Content-Type: application/x-www-form-urlencoded','Origin: https://'.$address];
    if (!empty($cookies[$role])) $header[]='Cookie: '.implode('; ',array_map(static fn($key,$value)=>$key.'='.$value,array_keys($cookies[$role]),array_values($cookies[$role])));
    $context = stream_context_create(['http'=>['method'=>$form===null?'GET':'POST','follow_location'=>0,'ignore_errors'=>true,'timeout'=>10,
        'header'=>implode("\r\n",array_merge($header,$extraHeaders))."\r\n",'content'=>$form===null?'':http_build_query($form)]]);
    clearstatcache(true, $temp.'/http.log');
    $logOffset = (int)filesize($temp.'/http.log');
    $started = microtime(true);
    error_clear_last();
    $response = @file_get_contents('http://'.$address.$path,false,$context);
    if (!is_string($response)) {
        $warning = (string)(error_get_last()['message'] ?? '');
        $state = proc_get_status($process);
        clearstatcache(true, $temp.'/http.log');
        // Inspect only this request's bounded log tail before finally removes it.
        $offset = max($logOffset, (int)filesize($temp.'/http.log') - 16384);
        $log = (string)file_get_contents($temp.'/http.log', false, null, $offset, 16384);
        throw new RuntimeException(calcHttpTransportDiagnostic($state, $log, $warning, microtime(true)-$started, $request));
    }
    foreach ($http_response_header as $line) if (preg_match('/^Set-Cookie:\s*([^=]+)=([^;]*)/i',$line,$m)) $cookies[$role][$m[1]]=$m[2];
    preg_match('/^HTTP\/\S+ ([0-9]{3})/',$http_response_header[0],$status);
    return [(int)$status[1],$response,implode("\n",$http_response_header)];
};
$field = static function(string $html,string $name): string {
    if (!preg_match('/name="'.preg_quote($name,'/').'"\s+value="([^"]*)"/',$html,$m)) throw new RuntimeException('CALC_FORM_FIELD_MISSING='.$name);
    return html_entity_decode($m[1],ENT_QUOTES,'UTF-8');
};
$location=static function(string $headers):string{
    if(!preg_match('~^Location: (/office-test/calculatie[^\r\n]*)~mi',$headers,$match))throw new RuntimeException('CALC_REDIRECT_MISSING');
    return $match[1];
};
$workbench = '/office-test/calculatie?draft_id=1';
$form = static function(string $role) use ($send,$field,$workbench): array {
    [$status,$html] = $send($role,$workbench);
    calcCheck($status===200,'read_'.$role);
    return ['draft_id'=>'1','csrf'=>$field($html,'csrf'),'expected_revision'=>$field($html,'expected_revision')];
};
try {
    for ($i=0;$i<80;$i++) { $socket=@stream_socket_client('tcp://'.$address,$errno,$error,0.1); if ($socket!==false) {fclose($socket);break;} usleep(25000); }
    calcCheck($socket!==false,'http_server_ready');
    [$status] = $send('anonymous',$workbench); calcCheck($status===302,'anonymous_denied');
    foreach ($credentials as $role=>$account) {
        [$status,$page] = $send($role,'/office-test/inloggen'); calcCheck($status===200,'login_form_'.$role);
        [$status] = $send($role,'/office-test/inloggen',['csrf_token'=>$field($page,'csrf_token'),'username'=>$account['username'],'password'=>$account['password']]);
        calcCheck($status===303,'real_login_'.$role);
    }
    foreach (['outsider','reader'] as $role) {[$status]=$send($role,$workbench);calcCheck($status===403,'draft_acl_'.$role);}
    $original = $form('owner');
    $editorOriginal = $form('editor');
    $mixed = ['action'=>'save_line','line_id'=>'precise','cost_type'=>'material','description'=>'FICTIEF exact gemengd','quantity'=>'1.2345','unit'=>'st','unit_price_eur'=>'0.4050','reason'=>'FICTIEVE precisiecontrole',
        'component_labor'=>'4.3212','component_material'=>'0.4050','component_equipment'=>'1.1001','component_subcontract'=>'2.2002','component_other'=>'3.3003'];
    [$status]=$send('owner',$workbench,array_replace($original+$mixed,['csrf'=>str_repeat('0',64)]));calcCheck($status===403,'csrf_rejected');
    [$status]=$send('owner',$workbench,$original+$mixed);calcCheck($status===303,'mixed_line_saved');
    $line=$db->query("SELECT * FROM calculation_lines WHERE code='M:precise'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($line['quantity']==='1.2345' && $line['material_unit_cost']==='0.4050' && $line['labour_unit_cost']==='4.3212','exact_decimals_persisted');
    calcCheck(bccomp((string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn(),bcmul('1.2345','11.3268',8),8)===0,'five_component_canonical_total');
    $printFinancialBefore=$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $printAuditBefore=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach(['detail-v1','directie-v1','werkvoorbereiding-v1'] as $profile){
        [$status,$preview]=$send('owner',$workbench.'&print_profile='.$profile);
        calcCheck($status===200 && str_contains($preview,'data-calc-print-page="1"') && str_contains($preview,'INTERN CONCEPT') && str_contains($preview,'FICTIEF exact gemengd') && str_contains($preview,'Totaal directe kosten excl. btw: € '.number_format((float)bcmul('1.2345','11.3268',8),2,',','.')),'print_profile_'.$profile);
        calcCheck(!str_contains($preview,'name="csrf"')&&!str_contains($preview,'name="expected_revision"'),'print_has_no_write_controls_'.$profile);
    }
    [$status]=$send('editor',$workbench.'&print_profile=directie-v1');calcCheck($status===200,'print_editor_authorized');
    [$status]=$send('anonymous',$workbench.'&print_profile=detail-v1');calcCheck($status===302,'print_anonymous_denied');
    foreach(['outsider','reader'] as $role){[$status]=$send($role,$workbench.'&print_profile=detail-v1');calcCheck($status===403,'print_acl_'.$role);}
    [$status]=$send('owner',$workbench.'&print_profile=offerte');calcCheck($status===400,'print_unknown_profile_rejected');
    calcCheck($printFinancialBefore===$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)&&$printAuditBefore===$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'print_does_not_modify_costs_or_audit');
    $companyInput=['action'=>'save_company_print_profile','profile_key'=>'','expected_profile_revision'=>'0','profile_label'=>'FICTIEF bedrijfsprofiel','profile_reason'=>'Eerste sjabloon','profile_details'=>'1','profile_columns'=>['hours','material']];
    [$status]=$send('editor',$workbench,$form('editor')+$companyInput);
    calcCheck($status===403,'profile_editor_not_site_admin');
    [$status]=$send('owner',$workbench,array_replace($form('owner')+$companyInput,['csrf'=>str_repeat('0',64)]));
    calcCheck($status===403,'profile_admin_csrf_required');
    [$status]=$send('owner',$workbench,$form('owner')+$companyInput);
    calcCheck($status===303,'profile_admin_created');
    $companyKey=(string)$db->query('SELECT profile_key FROM office_calc_print_profile_revisions')->fetchColumn();
    calcCheck(preg_match('/^[a-f0-9]{32}$/D',$companyKey)===1,'profile_version_key');
    [$status,$companyPreview]=$send('editor',$workbench.'&print_profile=company-'.$companyKey.'-v1');
    calcCheck($status===200&&str_contains($companyPreview,'FICTIEF bedrijfsprofiel')&&str_contains($companyPreview,'data-print-column="labor" hidden')&&str_contains($companyPreview,'data-print-column="material">'),'profile_company_defaults_reusable');
    $companyUpdate=array_replace($companyInput,['profile_key'=>$companyKey,'expected_profile_revision'=>'1','profile_label'=>'FICTIEF nieuwe revisie','profile_reason'=>'Nieuwe standaard','profile_columns'=>['labor']]);
    [$status]=$send('owner',$workbench,$form('owner')+$companyUpdate);calcCheck($status===303,'profile_new_revision');
    [$status]=$send('owner',$workbench,$form('owner')+$companyUpdate);calcCheck($status===409,'profile_stale_revision_rejected');
    [$status,$oldPreview]=$send('owner',$workbench.'&print_profile=company-'.$companyKey.'-v1');
    calcCheck($status===200&&str_contains($oldPreview,'FICTIEF bedrijfsprofiel')&&str_contains($oldPreview,'data-print-column="labor" hidden'),'old_profile_revision_remains_exact');
    [$status,$newPreview]=$send('editor',$workbench.'&print_profile=company-'.$companyKey.'-v2');
    calcCheck($status===200&&str_contains($newPreview,'FICTIEF nieuwe revisie')&&str_contains($newPreview,'data-print-column="material" hidden'),'new_profile_revision_selectable');
    [$status]=$send('outsider',$workbench.'&print_profile=company-'.$companyKey.'-v1');calcCheck($status===403,'company_profile_does_not_grant_draft_access');
    [$status,$manager]=$send('owner',$workbench.'&manage_profile='.$companyKey);
    calcCheck($status===200&&str_contains($manager,'Nieuwe revisie opslaan')&&str_contains($manager,'Eerste sjabloon'),'profile_revision_history_available');
    calcCheck((int)$db->query('SELECT COUNT(*) FROM office_calc_print_profile_revisions')->fetchColumn()===2&&$printFinancialBefore===$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)&&$printAuditBefore===$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),'profile_management_does_not_modify_costs_or_audit');
    [$status]=$send('editor',$workbench,$editorOriginal+array_replace($mixed,['description'=>'Stale overwrite']),['X-Calc-Grid: 1']);
    calcCheck($status===409 && $db->query("SELECT description FROM calculation_lines WHERE code='M:precise'")->fetchColumn()===$mixed['description'],'stale_edit_rejected');
    $labor=['action'=>'save_line','line_id'=>'norm16','cost_type'=>'labor','description'=>'FICTIEF normwerk','quantity'=>'16','unit'=>'st','unit_price_eur'=>'0','labor_norm'=>'1.25','labor_driver'=>'norm','labor_hourly_rate'=>'52','reason'=>'FICTIEVE normcontrole'];
    [$status]=$send('owner',$workbench,$form('owner')+$labor);calcCheck($status===303,'norm_16_saved');
    $getLabor=static fn()=>$db->query("SELECT quantity,calc_labor_hours,calc_labor_norm,labour_unit_cost FROM calculation_lines WHERE code='L:norm16'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($getLabor()['calc_labor_hours']==='20.0000','sixteen_units_twenty_hours');
    $norm16Revision=(int)$db->query('SELECT MAX(id) FROM office_calc_crm_draft_changes')->fetchColumn();
    [$status]=$send('editor',$workbench,$form('editor')+array_replace($labor,['quantity'=>'17']));calcCheck($status===303,'norm_17_saved');
    $current=$getLabor();calcCheck($current['quantity']==='17.0000' && $current['calc_labor_hours']==='21.2500' && $current['labour_unit_cost']==='65.0000','seventeen_units_recalculate_hours_and_cost');
    $norm17Revision=(int)$db->query('SELECT MAX(id) FROM office_calc_crm_draft_changes')->fetchColumn();
    $financialBeforeHeadings=$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'add_heading','code_system'=>'nlsfb','heading_code'=>'31','heading_title'=>'FICTIEVE buitenwandopeningen']);
    calcCheck($status===303,'root_heading_saved');
    $rootHeading=(int)$db->query("SELECT id FROM office_calc_version_headings WHERE heading_code='31'")->fetchColumn();
    [$status]=$send('editor',$workbench,$form('editor')+['action'=>'add_heading','code_system'=>'free','heading_code'=>'K','heading_title'=>'FICTIEVE kozijnparagraaf','parent_heading_id'=>(string)$rootHeading]);
    calcCheck($status===303,'child_paragraph_saved');
    $paragraph=(int)$db->query("SELECT id FROM office_calc_version_headings WHERE heading_code='K'")->fetchColumn();
    $beforeAssignment=$form('owner');
    [$status]=$send('owner',$workbench,$beforeAssignment+['action'=>'assign_heading','heading_id'=>(string)$paragraph,'line_id'=>'norm16']);
    calcCheck($status===303 && (int)$db->query("SELECT h.heading_id FROM office_calc_heading_line_links h JOIN calculation_lines l ON l.id=h.calculation_line_id WHERE l.code='L:norm16'")->fetchColumn()===$paragraph,'canonical_line_assigned_to_leaf');
    [$status]=$send('owner',$workbench,$beforeAssignment+['action'=>'assign_heading','heading_id'=>'','line_id'=>'norm16'],['X-Calc-Grid: 1']);
    calcCheck($status===409,'stale_heading_assignment_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'assign_heading','heading_id'=>(string)$rootHeading,'line_id'=>'norm16']);
    calcCheck($status===422,'nonterminal_heading_assignment_rejected');
    calcCheck($db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn()===$financialBeforeHeadings,'headings_preserve_financial_total');
    [$status,$groupedPage]=$send('owner',$workbench);
    calcCheck($status===200 && str_contains($groupedPage,'data-calc-heading-toggle="'.$rootHeading.'"') && str_contains($groupedPage,'data-calc-heading-toggle="'.$paragraph.'"'),'inline_heading_and_paragraph_render');
    calcCheck(str_contains($groupedPage,'data-calc-heading-path="'.$rootHeading.' '.$paragraph.'"') && str_contains($groupedPage,'Nog niet ingedeeld'),'grouped_line_path_and_unassigned_render');
    $newHeadingLine=['action'=>'save_line','line_id'=>'paragraph-direct','description'=>'FICTIEF direct in paragraaf','cost_type'=>'material','quantity'=>'1','unit'=>'st','unit_price_eur'=>'1','reason'=>'FICTIEVE paragraafinvoer'];
    $beforeDirect=$form('owner');
    [$status]=$send('owner',$workbench,$beforeDirect+$newHeadingLine+['new_heading_id'=>(string)$rootHeading]);
    calcCheck($status===422 && (int)$db->query("SELECT COUNT(*) FROM calculation_lines WHERE code='M:paragraph-direct'")->fetchColumn()===0,'direct_heading_invalid_parent_rolls_back');
    [$status]=$send('owner',$workbench,$form('owner')+$newHeadingLine+['new_heading_id'=>(string)$paragraph]);
    calcCheck($status===303 && (int)$db->query("SELECT h.heading_id FROM office_calc_heading_line_links h JOIN calculation_lines l ON l.id=h.calculation_line_id WHERE l.code='M:paragraph-direct'")->fetchColumn()===$paragraph,'direct_heading_line_saved_atomically');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'delete_line','line_id'=>'paragraph-direct','confirmed'=>'1','reason'=>'FICTIEF opruimen']);
    calcCheck($status===303 && $db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn()===$financialBeforeHeadings,'direct_heading_fixture_cleanup');
    $rename=['action'=>'rename_heading','heading_id'=>(string)$paragraph,'code_system'=>'free','heading_code'=>'K','heading_title'=>'FICTIEF gewijzigde kozijnparagraaf'];
    $beforeRename=$form('owner');
    [$status]=$send('editor',$workbench,$form('editor')+$rename);
    calcCheck($status===303 && $db->query("SELECT title FROM office_calc_version_headings WHERE id=".$paragraph)->fetchColumn()===$rename['heading_title'],'heading_rename_preserves_identity');
    [$status]=$send('owner',$workbench,$beforeRename+$rename,['X-Calc-Grid: 1']);
    calcCheck($status===409,'stale_heading_rename_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'remove_empty_heading','heading_id'=>(string)$paragraph,'confirmed'=>'1']);
    calcCheck($status===422,'populated_heading_delete_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'remove_empty_heading','heading_id'=>(string)$rootHeading,'confirmed'=>'1']);
    calcCheck($status===422,'parent_heading_delete_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'add_heading','code_system'=>'free','heading_code'=>'TEMP-DELETE','heading_title'=>'FICTIEVE lege paragraaf','parent_heading_id'=>(string)$rootHeading]);
    calcCheck($status===303,'empty_heading_created');
    $emptyHeading=(int)$db->query("SELECT id FROM office_calc_version_headings WHERE heading_code='TEMP-DELETE'")->fetchColumn();
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'remove_empty_heading','heading_id'=>(string)$emptyHeading,'confirmed'=>'1']);
    calcCheck($status===303 && (int)$db->query("SELECT COUNT(*) FROM office_calc_version_headings WHERE id=".$emptyHeading)->fetchColumn()===0,'empty_heading_removed');
    calcCheck($db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn()===$financialBeforeHeadings,'heading_maintenance_preserves_financial_total');
    $beforeDelete=$form('owner');
    [$status]=$send('owner',$workbench,$beforeDelete+['action'=>'delete_line','line_id'=>'precise','confirmed'=>'1','reason'=>'FICTIEF vervallen']);calcCheck($status===303,'line_deleted');
    $audit=$db->query("SELECT before_json,after_json,content_hash FROM office_calc_crm_draft_changes WHERE event_kind='line_deleted' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    calcCheck($audit && str_contains($audit['before_json'],'1.2345') && !str_contains($audit['after_json'],'FICTIEF exact gemengd') && hash('sha256',$audit['after_json'])===$audit['content_hash'],'immutable_delete_history');
    [$status]=$send('editor',$workbench,array_replace($beforeDelete,['csrf'=>$editorOriginal['csrf']])+['action'=>'checkpoint','reason'=>'stale'],['X-Calc-Grid: 1']);calcCheck($status===409,'stale_checkpoint_rejected');
    [$status,$recipePage]=$send('owner',$workbench.'&recipe_id=new');
    calcCheck($status===200 && str_contains($recipePage,'id="calc-recipe-form"') && str_contains($recipePage,'FICTIEF gebouw'),'recipe_form_uses_building_context');
    $recipe=['action'=>'save_building_recipe','element_id'=>'19','element_revision'=>'2','recipe_instance_id'=>'http-windows','recipe_name'=>'FICTIEF kozijnrecept','recipe_quantity'=>'',
        'width_m'=>'1.2','height_m'=>'1.5','lines'=>[
            ['key'=>'install','description'=>'FICTIEVE montage','cost_type'=>'labor','unit'=>'uur','basis'=>'item','factor'=>'1.5','unit_cost'=>'45','norm_source'=>'Voorlopige aanname revisie 1'],
            ['key'=>'screws','description'=>'FICTIEVE schroeven','cost_type'=>'material','unit'=>'st','basis'=>'item','factor'=>'8','unit_cost'=>'15','package_size'=>'100','price_basis'=>'package'],
        ]];
    $recipeBefore=$form('owner');
    [$status]=$send('owner',$workbench,$recipeBefore+$recipe);calcCheck($status===303,'linked_recipe_16_saved');
    $recipeHours=static fn()=>$db->query("SELECT calc_labor_hours FROM calculation_lines WHERE code='L:rcp-http-windows-install'")->fetchColumn();
    calcCheck($recipeHours()==='24.0000','linked_recipe_16_hours');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($recipe,['recipe_quantity'=>'17']));calcCheck($status===303,'linked_recipe_17_saved');
    calcCheck($recipeHours()==='25.5000' && $db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn()==='16.0000','recipe_recalculates_without_rewriting_building');
    calcCheck((int)$db->query("SELECT COUNT(*) FROM calculation_lines WHERE code LIKE '%:rcp-http-windows-%'")->fetchColumn()===2,'recipe_regeneration_has_no_duplicates');
    [$status]=$send('owner',$workbench,$recipeBefore+$recipe,['X-Calc-Grid: 1']);calcCheck($status===409,'recipe_stale_revision_rejected');
    [$status,$page]=$send('owner',$workbench.'&recipe_id=http-windows');
    calcCheck($status===200 && str_contains($page,'Voorlopige aanname revisie 1') && str_contains($page,'save_recipe_overrides'),'recipe_and_commercial_forms_render');
    $defaults=['action'=>'save_commercial_defaults','ak'=>'10','risk'=>'5','profit'=>'20','adjustment'=>'0','reason'=>'FICTIEVE commerciële opbouw'];
    $commercialBefore=$form('owner');
    [$status]=$send('owner',$workbench,$commercialBefore+$defaults);calcCheck($status===303,'commercial_defaults_saved');
    $amounts=$db->query('SELECT direct_cost,sales_price FROM calculation_versions')->fetch(PDO::FETCH_ASSOC);
    calcCheck(bccomp($amounts['direct_cost'],'2282.5',8)===0 && bccomp($amounts['sales_price'],'3163.55',8)===0,'commercial_amounts_persist_exactly');
    [$status]=$send('owner',$workbench,$commercialBefore+$defaults,['X-Calc-Grid: 1']);calcCheck($status===409,'commercial_stale_revision_rejected');
    $override=['action'=>'save_recipe_overrides','recipe_instance_id'=>'http-windows','ak'=>'','risk'=>'','profit'=>'0','reason'=>'FICTIEVE afwijking'];
    [$status]=$send('editor',$workbench,$form('editor')+$override);calcCheck($status===303,'recipe_commercial_override_saved');
    calcCheck(bccomp((string)$db->query('SELECT sales_price FROM calculation_versions')->fetchColumn(),'2891.55',8)===0,'recipe_override_changes_only_its_margin');
    [$status]=$send('editor',$workbench,$form('editor')+array_replace($override,['profit'=>'']));calcCheck($status===303,'recipe_margin_inheritance_restored');
    calcCheck(bccomp((string)$db->query('SELECT sales_price FROM calculation_versions')->fetchColumn(),'3163.55',8)===0,'restored_inheritance_exact_price');
    $beforeComparison=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$status,$comparisonPage]=$send('editor',$workbench.'&compare_from=revision:'.$norm16Revision.'&compare_to=revision:'.$norm17Revision);
    calcCheck($status===200 && str_contains($comparisonPage,'id="calc-comparison-form"') && str_contains($comparisonPage,'<th scope="row">Arbeidsuren</th><td>20</td><td>21,25</td>'),'authenticated_audited_revision_comparison');
    calcCheck($db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeComparison,'comparison_keeps_audit_immutable');
    [$status]=$send('outsider',$workbench.'&compare_from=revision:'.$norm16Revision.'&compare_to=current');
    calcCheck($status===403,'revision_comparison_obeys_draft_acl');
    $dependent=array_replace($recipe,['recipe_quantity'=>'17']);
    $dependent['lines'][1]['basis']='line';$dependent['lines'][1]['parent_line_key']='install';
    [$status]=$send('owner',$workbench,$form('owner')+$dependent);
    calcCheck($status===303 && $db->query("SELECT quantity FROM calculation_lines WHERE code='M:rcp-http-windows-screws'")->fetchColumn()==='3.0000','dependent_recipe_recalculates_purchase_packs');
    $beforeDependencyChecks=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $parentEdit=['action'=>'save_line','line_id'=>'rcp-http-windows-install','cost_type'=>'labor','description'=>'FICTIEVE directe bronwijziging','quantity'=>'25.5','unit'=>'uur','unit_price_eur'=>'45','labor_driver'=>'hours','labor_hours'=>'26','labor_hourly_rate'=>'45','reason'=>'FICTIEVE afhankelijkheidscontrole'];
    [$status]=$send('owner',$workbench,$form('owner')+$parentEdit);
    calcCheck($status===422,'dependent_parent_grid_edit_requires_recipe_recalculation');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'delete_line','line_id'=>'rcp-http-windows-install','confirmed'=>'1','reason'=>'FICTIEF bronregel verwijderen']);
    calcCheck($status===422,'dependent_parent_delete_rejected');
    $cycle=$dependent;$cycle['lines'][0]['basis']='line';$cycle['lines'][0]['parent_line_key']='screws';
    [$status]=$send('owner',$workbench,$form('owner')+$cycle);
    calcCheck($status===422,'cyclic_recipe_dependency_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($dependent,['element_revision'=>'1']));
    calcCheck($status===422,'stale_building_source_revision_rejected');
    calcCheck($db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeDependencyChecks && $recipeHours()==='25.5000','failed_dependency_edits_preserve_audit_and_prices');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($recipe,['recipe_quantity'=>'17']));
    calcCheck($status===303 && bccomp((string)$db->query('SELECT sales_price FROM calculation_versions')->fetchColumn(),'3163.55',8)===0,'recipe_dependency_reset_restores_commercial_price');
    $propertyLine=['action'=>'save_line','line_id'=>'type-control','cost_type'=>'material','description'=>'FICTIEVE regeltypecontrole','quantity'=>'16','unit'=>'st','unit_price_eur'=>'62.5','reason'=>'FICTIEVE regeltypecontrole'];
    [$status]=$send('owner',$workbench,$form('owner')+$propertyLine);calcCheck($status===303,'rule_control_line_saved');
    $direct=static fn()=>(string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
    $propertyRow=static fn()=>$db->query("SELECT quantity,material_unit_cost,source_details FROM calculation_lines WHERE code='M:type-control'")->fetch(PDO::FETCH_ASSOC);
    $propertyToken=$form('owner');$propertyBase=['action'=>'save_line_properties','line_id'=>'type-control'];
    [$status]=$send('owner',$workbench,$propertyToken+$propertyBase+['rule_type'=>'option','vat_percent'=>'9','reviewed'=>'1']);
    $savedRule=json_decode($propertyRow()['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_rule_v1'];
    calcCheck($status===303 && bccomp($direct(),'2282.5',8)===0 && $savedRule['type']==='option' && $savedRule['vat_percent']==='9.00' && $savedRule['reviewed_by']===7,'option_excludes_base_and_records_vat_review_actor');
    [$status]=$send('owner',$workbench,$propertyToken+$propertyBase+['rule_type'=>'note'],['X-Calc-Grid: 1']);
    calcCheck($status===409,'stale_rule_property_edit_rejected');
    [$status]=$send('editor',$workbench,$form('editor')+$propertyBase+['rule_type'=>'adjustable','actual_quantity'=>'17']);
    calcCheck($status===303 && bccomp($direct(),'3345',8)===0 && $propertyRow()['quantity']==='16.0000','actual_quantity_updates_total_preserving_contract');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['actual_quantity'=>'0']);
    calcCheck($status===303 && bccomp($direct(),'2282.5',8)===0,'actual_zero_is_explicit');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['actual_quantity'=>'']);
    calcCheck($status===303 && bccomp($direct(),'3282.5',8)===0,'clearing_actual_restores_contract');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['rule_type'=>'note']);
    calcCheck($status===303 && bccomp($direct(),'2282.5',8)===0 && $propertyRow()['material_unit_cost']==='62.5000','note_excludes_cost_and_preserves_price');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['rule_type'=>'allowance']);
    calcCheck($status===303 && bccomp($direct(),'3282.5',8)===0,'allowance_included_once');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['rule_type'=>'distributed','distribution_basis'=>'equal','distribution_targets_present'=>'1','distribution_targets'=>[(string)$paragraph]]);
    calcCheck($status===303 && bccomp($direct(),'3282.5',8)===0 && (int)$db->query('SELECT COUNT(*) FROM calculation_lines')->fetchColumn()===4,'distribution_allocates_without_duplicate_financial_rows');
    $beforeInvalidProperties=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['distribution_targets_present'=>'1','distribution_targets'=>['999999']]);
    calcCheck($status===422 && $db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeInvalidProperties,'foreign_distribution_target_rejected_atomically');
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['rule_type'=>'normal','reviewed'=>'1']);
    calcCheck($status===303,'normal_rule_reviewed');
    $printVisibilityToken=$form('owner');
    $beforePrintVersion=$db->query('SELECT * FROM calculation_versions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforePrintRow=$propertyRow();
    [$status]=$send('outsider',$workbench,$printVisibilityToken+$propertyBase+['print_visibility'=>'hide']);
    calcCheck($status===403,'visibility_requires_draft_access');
    [$status]=$send('owner',$workbench,array_replace($printVisibilityToken+$propertyBase+['print_visibility'=>'hide'],['csrf'=>str_repeat('0',64)]));
    calcCheck($status===403,'visibility_csrf_required');
    [$status]=$send('owner',$workbench,$printVisibilityToken+$propertyBase+['print_visibility'=>'hide']);
    $visibilityRow=$propertyRow();
    $visibilityRule=json_decode($visibilityRow['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_rule_v1'];
    calcCheck($status===303&&$visibilityRule['print_visibility']==='hide'&&$visibilityRule['reviewed']===true&&$visibilityRule['reviewed_by']===7
        &&$visibilityRow['quantity']===$beforePrintRow['quantity']&&$visibilityRow['material_unit_cost']===$beforePrintRow['material_unit_cost']
        &&$db->query('SELECT * FROM calculation_versions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforePrintVersion,
        'persisted_visibility_preserves_financial_version_and_review');
    [$status]=$send('owner',$workbench,$printVisibilityToken+$propertyBase+['print_visibility'=>'show'],['X-Calc-Grid: 1']);
    calcCheck($status===409,'stale_print_visibility_rejected');
    [$status,$hiddenPreview]=$send('editor',$workbench.'&print_profile=detail-v1');
    calcCheck($status===200&&preg_match('/data-print-line-control="(l[0-9]+)"> FICTIEVE regeltypecontrole</',$hiddenPreview,$hiddenControl)===1
        &&preg_match('/data-print-line="'.preg_quote($hiddenControl[1],'/').'"[^>]* hidden>/', $hiddenPreview)===1
        &&str_contains($hiddenPreview,'Totaal directe kosten excl. btw: € '.number_format((float)$direct(),2,',','.')),
        'saved_visibility_applied_in_preview_without_losing_total');
    $beforeBadVisibility=$propertyRow();
    [$status]=$send('owner',$workbench,$form('owner')+$propertyBase+['print_visibility'=>'customer']);
    calcCheck($status===422&&$propertyRow()===$beforeBadVisibility,'unknown_external_visibility_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($propertyLine,['description'=>'FICTIEVE gewijzigde controle']));
    $savedRule=json_decode($propertyRow()['source_details'],true,64,JSON_THROW_ON_ERROR)['_office_rule_v1'];
    calcCheck($status===303 && $savedRule['reviewed']===false && $savedRule['type']==='normal' && $savedRule['print_visibility']==='hide','ordinary_edit_resets_review_mark_but_preserves_print_visibility');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'delete_line','line_id'=>'type-control','confirmed'=>'1','reason'=>'FICTIEVE regeltypecontrole afgerond']);
    calcCheck($status===303 && bccomp($direct(),'2282.5',8)===0 && bccomp((string)$db->query('SELECT sales_price FROM calculation_versions')->fetchColumn(),'3163.55',8)===0,'rule_control_cleanup_restores_commercial_total');
    [$status,$quantityPage]=$send('owner',$workbench);
    calcCheck($status===200 && str_contains($quantityPage,'id="calc-quantity-control"') && str_contains($quantityPage,'Register niet toegankelijk'),'quantity_control_keeps_ungranted_dwelling_count_unknown');
    if (!preg_match('/name="quantity_request\[([^\]]+)\]"/',$quantityPage,$quantityInput)) throw new RuntimeException('Quantity request input missing');
    $control=['draft_id'=>'1','csrf'=>$field($quantityPage,'csrf'),'action'=>'quantity_control','quantity_source_hash'=>$field($quantityPage,'quantity_source_hash'),'quantity_request_reference'=>'FICTIEVE aanvraag B','quantity_request'=>[$quantityInput[1]=>'15']];
    $beforeQuantityControl=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeQuantityLines=$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$status,$quantityResult]=$send('owner',$workbench,$control);
    calcCheck($status===200 && str_contains($quantityResult,'<td>1.0000</td><td>Verschil</td>') && str_contains($quantityResult,'Alle merken vergeleken'),'readonly_quantity_request_comparison');
    [$status,$emptyQuantityResult]=$send('owner',$workbench,array_replace($control,['quantity_request'=>[$quantityInput[1]=>'']]));
    calcCheck($status===200 && str_contains($emptyQuantityResult,'Onvolledige vergelijking') && str_contains($emptyQuantityResult,'Geen aanvraaghoeveelheid'),'unknown_request_not_zero');
    [$status]=$send('owner',$workbench,array_replace($control,['quantity_source_hash'=>str_repeat('0',64)]));
    calcCheck($status===422,'quantity_control_stale_source_hash_rejected');
    [$status]=$send('owner',$workbench,array_replace($control,['quantity_request'=>['foreign-scope'=>'99']]));
    calcCheck($status===422,'quantity_control_foreign_source_key_rejected');
    calcCheck($db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeQuantityControl && $db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeQuantityLines && $db->query('SELECT quantity FROM office_building_elements WHERE id=19')->fetchColumn()==='16.0000','quantity_control_has_no_writes');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'add_heading','code_system'=>'free','heading_code'=>'K2','heading_title'=>'FICTIEVE tweede paragraaf','parent_heading_id'=>(string)$rootHeading]);
    calcCheck($status===303,'second_leaf_for_block_move');
    $secondParagraph=(int)$db->query("SELECT id FROM office_calc_version_headings WHERE heading_code='K2'")->fetchColumn();
    $unchangedBlockRows=static function()use($db):array{
        $rows=$db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as &$row)unset($row['sort_order']);unset($row);
        return $rows;
    };
    $beforeBlockRows=$unchangedBlockRows();
    $beforeBlockTotals=$db->query('SELECT direct_cost,sales_price FROM calculation_versions')->fetchAll(PDO::FETCH_ASSOC);
    $beforeMove=$form('owner');
    $moveBlock=['action'=>'move_calc_block','block_key'=>'recipe:http-windows','before_block_key'=>'line:norm16','heading_id'=>(string)$paragraph];
    [$status]=$send('owner',$workbench,$beforeMove+$moveBlock);
    calcCheck($status===303,'entire_recipe_block_moved_before_standalone');
    $orderedCodes=$db->query('SELECT code FROM calculation_lines ORDER BY sort_order,id')->fetchAll(PDO::FETCH_COLUMN);
    $recipeHeadingIds=$db->query("SELECT h.heading_id FROM office_calc_heading_line_links h JOIN calculation_lines l ON l.id=h.calculation_line_id WHERE l.code LIKE '%:rcp-http-windows-%' ORDER BY l.id")->fetchAll(PDO::FETCH_COLUMN);
    calcCheck($orderedCodes===['L:rcp-http-windows-install','M:rcp-http-windows-screws','L:norm16'] && array_map('intval',$recipeHeadingIds)===[$paragraph,$paragraph],'recipe_members_remain_contiguous_and_share_target_leaf');
    [$status]=$send('owner',$workbench,$beforeMove+array_replace($moveBlock,['heading_id'=>(string)$secondParagraph,'before_block_key'=>'']),['X-Calc-Grid: 1']);
    calcCheck($status===409,'stale_whole_block_move_rejected');
    [$status]=$send('editor',$workbench,$form('editor')+array_replace($moveBlock,['heading_id'=>(string)$secondParagraph,'before_block_key'=>'']));
    calcCheck($status===303,'whole_recipe_moves_to_second_leaf');
    $recipeHeadingIds=$db->query("SELECT h.heading_id FROM office_calc_heading_line_links h JOIN calculation_lines l ON l.id=h.calculation_line_id WHERE l.code LIKE '%:rcp-http-windows-%' ORDER BY l.id")->fetchAll(PDO::FETCH_COLUMN);
    calcCheck(array_map('intval',$recipeHeadingIds)===[$secondParagraph,$secondParagraph] && $unchangedBlockRows()===$beforeBlockRows && $db->query('SELECT direct_cost,sales_price FROM calculation_versions')->fetchAll(PDO::FETCH_ASSOC)===$beforeBlockTotals,'block_move_preserves_every_price_quantity_source_and_total');
    $beforeInvalidMove=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($moveBlock,['heading_id'=>(string)$secondParagraph]));
    calcCheck($status===422,'block_reference_must_belong_to_target_leaf');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($moveBlock,['heading_id'=>'999999','before_block_key'=>'']));
    calcCheck($status===422,'foreign_block_target_heading_rejected');
    calcCheck($db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$beforeInvalidMove && $unchangedBlockRows()===$beforeBlockRows,'invalid_block_move_keeps_audit_and_source_unchanged');

    // A real, separately authorized quotation from another draft remains comparable after its source changes.
    require_once $office.'/src/Quotation/OfficeCalculationQuotationDraft.php';
    require_once $office.'/src/Calculation/OfficeCalcDraftCollaboration.php';
    foreach (['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED','OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED'] as $flag) putenv($flag.'=enabled');
    $db->exec("INSERT INTO office_crm_opportunities VALUES(12,1,'proposal','open',1,NULL,'FICTIEVE goedgekeurde referentie','EUR');
        INSERT INTO office_calc_calculations VALUES(102,NULL);
        INSERT INTO office_calc_crm_drafts(id,opportunity_id,crm_revision,created_by,calculation_id) VALUES(2,12,1,9,102);
        INSERT INTO office_calc_crm_draft_collaborators VALUES(2,7,9),(2,8,9);
        INSERT INTO office_order_number_series(calculation_id) VALUES(102);
        INSERT INTO calculations(id,office_calculation_id,code,title,status) VALUES(9001,102,'FICTIEVE-REF','FICTIEVE referentie','draft');
        INSERT INTO calculation_versions(id,calculation_id,version_no,status,direct_cost) VALUES(9001,9001,1,'draft',1264);
        INSERT INTO calculation_lines(id,version_id,sort_order,line_type,code,description,unit,quantity,labour_unit_cost,material_unit_cost,equipment_unit_cost,subcontracting_unit_cost,other_unit_cost,calc_labor_norm,calc_labor_hours,calc_labor_hourly_rate,source_details)
            VALUES(9001,9001,1,'item','L:norm16','FICTIEF historisch normwerk','st',16,65,2,3,4,5,1.25,20,52,'{}')");
    $referenceQuotation=\Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,12,2,1,9);
    $referenceAudit=new \Brebo\Office\Calculation\OfficeCalcDraftCollaboration($db);
    $referenceState=$referenceAudit->state(2);
    $db->beginTransaction();$referenceAudit->record(2,9,'revision_saved','FICTIEVE offertebron',$referenceState,$referenceState);
    $referenceEvent=(int)$db->lastInsertId();$db->commit();
    \Brebo\Office\Quotation\OfficeCalculationQuotationDraft::approve($db,12,$referenceQuotation,1,8);
    $db->beginTransaction();\Brebo\Office\Crm\OfficeOrderNumbers::reserveQuotation($db,$referenceQuotation,1,12);$db->commit();
    $db->exec("UPDATE calculation_lines SET quantity=18,calc_labor_hours=22.5 WHERE id=9001;
        UPDATE calculation_versions SET direct_cost=1422 WHERE id=9001;
        UPDATE office_quotations SET status='draft',approved_by=NULL,approved_at=NULL WHERE id=$referenceQuotation");
    \Brebo\Office\Quotation\OfficeCalculationQuotationDraft::create($db,12,2,1,9);
    $referenceEvidence=$db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC);
    $referenceChanges=$db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $referenceUrl=$workbench.'&compare_from=approved:'.$referenceQuotation.':1&compare_to=current';
    [$status,$referencePage]=$send('owner',$referenceUrl);
    if (getenv('OFFICE_CALC_CI_REVIEW_DIR') && is_dir((string)getenv('OFFICE_CALC_CI_REVIEW_DIR'))) file_put_contents(getenv('OFFICE_CALC_CI_REVIEW_DIR').'/approved-reference.html',str_replace('/office-test/assets/','assets/',$referencePage));
    calcCheck($status===200,'authenticated_reference_route');
    calcCheck($referenceEvent>0 && str_contains($referencePage,'Vastgelegde calculatieregistratie #'.$referenceEvent.' komt exact overeen'),'approved_reference_reads_verified_audit');
    calcCheck(str_contains($referencePage,'Regelhoeveelheden per eenheid')
        && str_contains($referencePage,'<th scope="row">Som effectieve regelhoeveelheden</th><td class="numeric">16</td>')
        && str_contains($referencePage,'Eerder goedgekeurd; exacte offerteversie uitgegeven'),'authenticated_other_approved_calculation_uses_exact_historical_source');
    calcCheck($db->query('SELECT * FROM office_quotation_versions ORDER BY quotation_id,version')->fetchAll(PDO::FETCH_ASSOC)===$referenceEvidence
        && $db->query('SELECT after_json,content_hash FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)===$referenceChanges
        && $db->query('SELECT quantity FROM calculation_lines WHERE id=9001')->fetchColumn()==='18.0000','reference_comparison_never_mutates_current_or_approved_source');
    [$status,$unapprovedPage]=$send('owner',$workbench.'&compare_from=approved:'.$referenceQuotation.':2&compare_to=current');
    calcCheck($status===200 && str_contains($unapprovedPage,'Deze goedgekeurde referentie is niet beschikbaar binnen je toegangsrechten.'),'newer_unapproved_reference_is_rejected');
    $db->exec('DELETE FROM office_calc_crm_draft_collaborators WHERE draft_id=2 AND operator_id=7');
    [$status,$revokedReference]=$send('owner',$referenceUrl);
    calcCheck($status===200 && str_contains($revokedReference,'Deze goedgekeurde referentie is niet beschikbaar binnen je toegangsrechten.') && !str_contains($revokedReference,'FICTIEF historisch normwerk'),'source_access_rechecked_independently_on_http_selection');
    $db->exec('INSERT INTO office_calc_crm_draft_collaborators VALUES(2,7,9)');

    // Existing native documents, private originals and explicit building grants.
    // Recognition stays in a server-side session until this actor confirms it.
    $db->exec("INSERT INTO office_projects VALUES(10),(99);
        INSERT INTO office_project_buildings VALUES(10,4);
        INSERT INTO office_project_memberships VALUES(10,7,'read');
        INSERT INTO office_building_register_grants(building_id,operator_id) VALUES(4,7);
        INSERT INTO office_building_element_grants(operator_id,building_id,opportunity_id) VALUES(7,4,11)");
    $registry->attachContext($documentId,'building','4');$registry->attachContext($documentId,'project','10');
    $registry->attachContext($hiddenDocumentId,'building','4');$registry->attachContext($hiddenDocumentId,'project','99');
    $financialState=static fn():array=>[
        $db->query('SELECT * FROM calculations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM calculation_versions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM calculation_lines ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        $db->query('SELECT * FROM office_calc_crm_draft_changes ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
    ];
    $documentFinancial=$financialState();
    $buildingState=static fn():array=>$db->query('SELECT * FROM office_building_elements ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $beforeDocument=$buildingState();
    [$status,$documentChoices]=$send('owner',$workbench.'&takeoff_building_id=4');
    calcCheck($status===200&&str_contains($documentChoices,'FICTIEVE gecontroleerde kozijnstaat')
        &&!str_contains($documentChoices,'FICTIEVE afgeschermde documenttitel'),'document_choices_require_every_context');
    [$status,$originalBytes]=$send('owner',$workbench.'&takeoff_building_id=4&document_preview_id='.$documentId);
    calcCheck($status===200&&hash('sha256',$originalBytes)===$storedDocument['sha256'],'authenticated_original_preview_matches_exact_sha');
    [$status]=$send('editor',$workbench.'&takeoff_building_id=4&document_preview_id='.$documentId);
    calcCheck($status===403,'document_preview_requires_separate_building_grant');
    [$status]=$send('owner',$workbench.'&takeoff_building_id=4&document_preview_id='.$hiddenDocumentId);
    calcCheck($status===403,'document_preview_denies_extra_unauthorized_context');
    $proposeDocument=static fn():array=>$send('owner',$workbench,$form('owner')+[
        'action'=>'propose_document_takeoff','takeoff_building_id'=>'4','document_ids'=>[(string)$documentId]]);
    [$status,,$headers]=$proposeDocument();
    calcCheck($status===303&&$buildingState()===$beforeDocument&&$financialState()===$documentFinancial
        &&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===0,'document_proposal_has_no_canonical_writes');
    [$status,$documentReview]=$send('owner',$location($headers));
    calcCheck($status===200&&str_contains($documentReview,'SOURCE_ONLY_FICTITIOUS_16')
        &&str_contains($documentReview,'name="document_rows[0][quantity]"')&&isset($cookies['owner']['brebo_calc_document_review']),'document_review_uses_authenticated_server_session');
    $reviewToken=$field($documentReview,'document_review');
    $documentRow=['reviewed'=>'1','position'=>'DOC-K01','description'=>'FICTIEF gecontroleerd documentkozijn','quantity'=>'17',
        'width_m'=>'1.2','height_m'=>'1.5','classification'=>'31','target'=>''];
    $publishDocument=['draft_id'=>'1','csrf'=>$field($documentReview,'csrf'),'action'=>'publish_document_takeoff','document_review'=>$reviewToken,
        'takeoff_building_id'=>'4','document_rows'=>[0=>$documentRow],'document_review_reason'=>'FICTIEF aantal op bron gecontroleerd','document_review_complete'=>'1'];
    [$status]=$send('owner',$workbench,array_replace($publishDocument,['csrf'=>str_repeat('0',64)]));
    calcCheck($status===403&&$buildingState()===$beforeDocument,'document_confirmation_checks_csrf');
    $truncatedDocument=$publishDocument;unset($truncatedDocument['document_review_complete']);
    [$status]=$send('owner',$workbench,$truncatedDocument);
    calcCheck($status===422&&$buildingState()===$beforeDocument
        &&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===0,'document_truncated_form_cannot_partially_publish');
    [$status,,$headers]=$send('owner',$workbench,$publishDocument);
    $documentElement=$db->query("SELECT * FROM office_building_elements WHERE element_code='DOC-K01'")->fetch(PDO::FETCH_ASSOC);
    $documentEvidence=json_decode((string)$db->query('SELECT after_json FROM office_building_audit_events ORDER BY id DESC LIMIT 1')->fetchColumn(),true,64,JSON_THROW_ON_ERROR);
    calcCheck($status===303&&$documentElement['quantity']==='17.0000'&&(int)$documentElement['revision']===1
        &&$documentEvidence['elements'][0]['source']['quantity']==='16.0000'
        &&$documentEvidence['elements'][0]['source']['source_hash']===$storedDocument['sha256']
        &&$documentEvidence['elements'][0]['area_m2']==='30.60000000','document_confirmation_stores_reviewed_17_and_immutable_detected_16');
    [$status,$documentReceipt]=$send('owner',$location($headers));
    calcCheck($status===200&&str_contains($documentReceipt,'Documentreview verwerkt')
        &&str_contains($documentReceipt,'recipe_element='.(int)$documentElement['id']),'document_receipt_links_exact_source_to_recipe');
    [$status,$geometryPage]=$send('owner',$workbench.'&recipe_id=new&recipe_element='.(int)$documentElement['id']);
    calcCheck($status===200&&$field($geometryPage,'width_m')==='1.2'&&$field($geometryPage,'height_m')==='1.5'
        &&str_contains($geometryPage,'Maatvoering uit een gecontroleerde documentreview'),'new_recipe_loads_exact_current_reviewed_geometry');
    [$status]=$send('owner',$workbench,$publishDocument);
    calcCheck($status===422&&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===1,'consumed_document_session_cannot_replay');
    [$status,,$headers]=$proposeDocument();calcCheck($status===303,'second_document_review_created');
    [$status,$updatedReview]=$send('owner',$location($headers));
    $updatedDocument=array_replace($publishDocument,['document_review'=>$field($updatedReview,'document_review'),
        'document_rows'=>[0=>array_replace($documentRow,['quantity'=>'18','target'=>$documentElement['id'].':1'])]]);
    [$status]=$send('owner',$workbench,$updatedDocument);
    $documentElement=$db->query("SELECT * FROM office_building_elements WHERE element_code='DOC-K01'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($status===303&&$documentElement['quantity']==='18.0000'&&(int)$documentElement['revision']===2
        &&$financialState()===$documentFinancial,'document_source_revision_changes_without_financial_side_effects');
    [$status,,$headers]=$proposeDocument();calcCheck($status===303,'pending_document_access_review');
    $pendingDocumentUrl=$location($headers);
    [$status,$pendingDocumentReview]=$send('owner',$pendingDocumentUrl);
    $pendingDocumentToken=$field($pendingDocumentReview,'document_review');
    $registry->attachContext($documentId,'project','99');
    [$status,$withdrawnReview]=$send('owner',$pendingDocumentUrl);
    calcCheck($status===200&&!str_contains($withdrawnReview,'SOURCE_ONLY_FICTITIOUS_16')
        &&!str_contains($withdrawnReview,'name="document_rows[0][quantity]"'),'revoked_document_context_cannot_disclose_cached_review');
    [$status]=$send('owner',$workbench,array_replace($publishDocument,['document_review'=>$pendingDocumentToken]));
    calcCheck($status===422&&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===2,'revoked_pending_document_cannot_publish');
    $db->prepare("DELETE FROM office_document_contexts WHERE document_id=? AND context_type='project' AND context_id='99'")->execute([$documentId]);
    $originalPath=$storage->authorizedPath($storedDocument['storage_key']);file_put_contents($originalPath,'FICTIEF beschadigd origineel');
    [$status]=$send('owner',$workbench.'&takeoff_building_id=4&document_preview_id='.$documentId);
    calcCheck($status===403&&$financialState()===$documentFinancial,'document_preview_fails_closed_on_original_byte_drift');
    file_put_contents($originalPath,$documentBytes);

    // Two actual connections reproduce a source commit after the transaction's
    // first RR snapshot, before it obtains the building lock. A stale snapshot
    // must not allow publication of a second element with the same mark.
    require_once $office.'/src/Documents/OfficeBuildingDocumentTakeoff.php';
    foreach(['OFFICE_CALC_DRAFT_COLLABORATION_ENABLED','OFFICE_CALC_DRAFT_COLLABORATION_SCHEMA_VERIFIED',
        'OFFICE_CRM_DEAL_BUILDINGS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENTS_SCHEMA_VERIFIED','OFFICE_BUILDING_ELEMENT_GRANTS_SCHEMA_VERIFIED',
        'OFFICE_BUILDING_AUDIT_SCHEMA_VERIFIED','OFFICE_NATIVE_PROJECTS_ENABLED','OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED',
        'OFFICE_BUILDING_REGISTER_GRANTS_SCHEMA_VERIFIED'] as $flag)putenv($flag.'=enabled');
    putenv('OFFICE_BASE_PATH=/office-test');
    $raceDb=new PDO($dsn,$user,$password,$options);$injectSource=false;$raceElementId=0;
    $raceRights=static function(PDO $connection,int $actorId,int $dealId)use($raceDb,&$injectSource,&$raceElementId):bool{
        if($injectSource){
            $injectSource=false;
            $raceDb->exec("INSERT INTO office_building_elements(building_id,classification_code,element_code,description,unit,quantity,source_kind)
                VALUES(4,'31','DOC-RACE','FICTIEVE gelijktijdige bron','st',9,'manual')");
            $raceElementId=(int)$raceDb->lastInsertId();
        }
        return $actorId===7&&$dealId===11;
    };
    $raceService=new \Brebo\Office\Documents\OfficeBuildingDocumentTakeoff($db,$raceRights,$storage);
    $raceAudit=new \Brebo\Office\Calculation\OfficeCalcDraftCollaboration($db);
    $raceProposal=$raceService->propose(7,1,4,[$documentId],$raceAudit->token($raceAudit->state(1)));
    $sourcesBeforeRace=$buildingState();$injectSource=true;$raceRejected=false;
    try{
        try{$raceService->publish(7,1,$raceProposal,[0=>array_replace($documentRow,['position'=>'DOC-RACE'])],'FICTIEVE gelijktijdigheid');}
        catch(DomainException $error){if(!str_contains($error->getMessage(),'bouwdelenregister is gewijzigd'))throw $error;$raceRejected=true;}
        catch(PDOException $error){if((int)($error->errorInfo[1]??0)!==1020)throw $error;$raceRejected=true;}
        calcCheck($raceRejected&&$raceElementId>0&&(int)$db->query("SELECT COUNT(*) FROM office_building_elements WHERE element_code='DOC-RACE'")->fetchColumn()===1
            &&(int)$db->query('SELECT COUNT(*) FROM office_building_audit_events')->fetchColumn()===2&&$financialState()===$documentFinancial,
            'document_current_lock_rejects_source_committed_after_rr_snapshot');
    }finally{if($raceElementId>0)$raceDb->prepare('DELETE FROM office_building_elements WHERE id=?')->execute([$raceElementId]);}
    calcCheck($buildingState()===$sourcesBeforeRace,'document_race_keeps_existing_sources_byte_identical');

    // The existing recipe form loads explicit native dwelling identities without saving.
    $db->exec("INSERT INTO office_housing_types VALUES(701,4,'HTTP-A','FICTIEF woningtype A'),(702,4,'HTTP-B','FICTIEF woningtype B');
        INSERT INTO office_building_elements(id,building_id,housing_type_id,classification_code,element_code,description,unit,quantity,source_kind,source_reference)
            VALUES(190,4,701,'31','TYPE01','FICTIEVE typekozijnen','st',16,'manual','FICTIEVE woningtypebron');
        INSERT INTO office_building_dwellings(id,building_id,housing_type_id,dwelling_code,house_number,floor_label,active)
            VALUES(7001,4,701,'HTTP-A01','1','0',1),(7002,4,701,'HTTP-A02','2','0',1),(7003,4,702,'HTTP-B01','3','1',1)");
    $dwellingRecipe=array_replace($recipe,['action'=>'review_recipe_dwellings','element_id'=>'190','element_revision'=>'1',
        'recipe_instance_id'=>'http-dwellings','recipe_name'=>'FICTIEF woningrecept','recipe_quantity'=>'',
        'dwelling_application'=>['mode'=>'selection','form_contract'=>'1','form_complete'=>'1','quantity_per_dwelling'=>'2']]);
    $dwellingBefore=$financialState();
    [$status,$dwellingReview]=$send('owner',$workbench,$form('owner')+$dwellingRecipe);
    calcCheck($status===200&&str_contains($dwellingReview,'name="dwelling_application[objects][7001][selected]"')
        &&str_contains($dwellingReview,'name="dwelling_application[objects][7002][selected]"')
        &&!str_contains($dwellingReview,'name="dwelling_application[objects][7003][selected]"')
        &&$financialState()===$dwellingBefore,'dwelling_review_loads_only_matching_native_type_without_writes');
    $dwellingRecipe['action']='save_building_recipe';
    $dwellingRecipe['dwelling_application']['source_hash']=$field($dwellingReview,'dwelling_application[source_hash]');
    $dwellingRecipe['dwelling_application']['objects']=[7001=>['selected'=>'1','quantity'=>'','reason'=>'FICTIEF type erven'],
        7002=>['selected'=>'1','quantity'=>'3','reason'=>'FICTIEF montage elders','line_quantities'=>['install'=>'0']]];
    $wrongDwelling=$dwellingRecipe;$wrongDwelling['dwelling_application']['objects'][7003]=['selected'=>'1'];
    [$status]=$send('owner',$workbench,$form('owner')+$wrongDwelling);
    calcCheck($status===422&&$financialState()===$dwellingBefore,'foreign_type_dwelling_rejected_atomically_over_http');
    [$status]=$send('owner',$workbench,$form('owner')+$dwellingRecipe);
    $dwellingLabor=$db->query("SELECT * FROM calculation_lines WHERE code='L:rcp-http-dwellings-install'")->fetch(PDO::FETCH_ASSOC);
    $dwellingMaterial=$db->query("SELECT * FROM calculation_lines WHERE code='M:rcp-http-dwellings-screws'")->fetch(PDO::FETCH_ASSOC);
    $dwellingMetadata=json_decode($dwellingLabor['source_details']??'{}',true,64,JSON_THROW_ON_ERROR)['_office_recipe_v1']['input']['dwelling_application']??null;
    calcCheck($status===303&&$dwellingLabor['quantity']==='3.0000'&&$dwellingLabor['calc_labor_hours']==='3.0000'
        &&$dwellingMaterial['quantity']==='1.0000'&&$dwellingMetadata['quantity_per_dwelling']==='2.0000'
        &&$dwellingMetadata['objects'][7002]['line_quantities']['install']==='0.0000'
        &&$db->query('SELECT quantity FROM office_building_elements WHERE id=190')->fetchColumn()==='16.0000','dwelling_selection_applies_overrides_without_changing_type_source');
    [$status,$dwellingPage]=$send('owner',$workbench.'&recipe_id=http-dwellings');
    calcCheck($status===200&&str_contains($dwellingPage,'2 concrete woningen')&&str_contains($dwellingPage,'FICTIEF montage elders'),'saved_dwelling_selection_renders_review_evidence');
    $beforeDwellingPrices=$financialState();
    calcCheck(str_contains($dwellingPage,'data-dwelling-price-count="3"')
        &&str_contains($dwellingPage,'Verkoop / woning (gem. excl. btw)')
        &&str_contains($dwellingPage,'data-dwelling-price-type="4:701"')
        &&str_contains($dwellingPage,'data-dwelling-price-home="7001"')
        &&str_contains($dwellingPage,'data-dwelling-price-home="7002"')
        &&!str_contains($dwellingPage,'data-dwelling-price-home="7003"')
        &&str_contains($dwellingPage,'Niet aan woningen toegerekend'),'dwelling_price_visible_with_current_selection_and_separate_common_costs');
    [$status,$editorPrices]=$send('editor',$workbench);
    calcCheck($status===200&&!str_contains($editorPrices,'data-dwelling-price-home="7001"')
        &&str_contains($editorPrices,'data-dwelling-price-count="unknown"')&&$financialState()===$beforeDwellingPrices,
        'dwelling_price_requires_register_rights_and_has_no_writes');
    $beforeDwellingWithdrawal=$financialState();$db->exec('UPDATE office_building_dwellings SET active=0 WHERE id=7002');
    [$status,$staleDwellingPage]=$send('owner',$workbench.'&recipe_id=http-dwellings');
    calcCheck($status===200&&str_contains($staleDwellingPage,'De woningbron is gewijzigd sinds deze selectie')
        &&str_contains($staleDwellingPage,'Niet meer actief in dit woningtype')&&$financialState()===$beforeDwellingWithdrawal,'withdrawn_dwelling_retains_snapshot_and_requires_review');
    calcCheck(!str_contains($staleDwellingPage,'data-dwelling-price-home="7001"')
        &&!str_contains($staleDwellingPage,'data-dwelling-price-home="7002"')
        &&str_contains($staleDwellingPage,'woningrecept(en) niet toegerekend'),'stale_dwelling_price_allocation_suppressed');
    [$status]=$send('owner',$workbench,$form('owner')+$dwellingRecipe);
    calcCheck($status===422&&$financialState()===$beforeDwellingWithdrawal,'stale_dwelling_source_cannot_silently_reapply');
    $db->exec('UPDATE office_building_dwellings SET active=1 WHERE id=7002');
    if (getenv('OFFICE_CALC_CI_REVIEW_DIR')) {
        $review=(string)getenv('OFFICE_CALC_CI_REVIEW_DIR');
        if (!is_dir($review)) throw new RuntimeException('Review directory must already exist');
        [$status,$page]=$send('owner',$workbench.'&recipe_id=http-windows');
        calcCheck($status===200,'review_render');
        file_put_contents($review.'/workbench.html',str_replace('/office-test/assets/','assets/',$page));
        file_put_contents($review.'/comparison.html',str_replace('/office-test/assets/','assets/',$comparisonPage));
        file_put_contents($review.'/approved-reference.html',str_replace('/office-test/assets/','assets/',$referencePage));
        file_put_contents($review.'/quantity-control.html',str_replace('/office-test/assets/','assets/',$quantityResult));
        foreach(['document-review.html'=>$documentReview,'document-receipt.html'=>$documentReceipt,'document-geometry.html'=>$geometryPage,
            'dwelling-review.html'=>$dwellingReview,'dwelling-selection.html'=>$dwellingPage,'dwelling-stale.html'=>$staleDwellingPage] as $name=>$html)
            file_put_contents($review.'/'.$name,str_replace('/office-test/assets/','assets/',$html));
        if (!is_dir($review.'/assets')) mkdir($review.'/assets');
        foreach (['office-calc-workbench.js','office-calc-grid.js'] as $name) copy($office.'/public/'.$name,$review.'/assets/'.$name);
        copy($office.'/resources/office-calculation.css',$review.'/assets/office-calculation.css');
    }
    // Actual worksheet submission without a visible primary-cost selector.
    [$status,$sheet]=$send('owner',$workbench);
    calcCheck($status===200&&str_contains($sheet,'list="calc-worksheet-units"')
        &&str_contains($sheet,'type="hidden" name="cost_type" value="labor"')
        &&str_contains($sheet,'name="component_adjustment_mode"')&&str_contains($sheet,'aria-label="Extra arbeidsuren"'),'combined_worksheet_controls');
    foreach(['labor','material','equipment','subcontract','other'] as $kind)
        calcCheck(str_contains($sheet,'name="component_'.$kind.'"'),'combined_control_'.$kind);
    $worksheet=['action'=>'save_line','line_id'=>'','combined_entry'=>'1','cost_type'=>'labor','description'=>'FICTIEF vijf kosten in één regel',
        'quantity'=>'10','unit'=>'m¹','component_labor'=>'125','component_material'=>'450','component_equipment'=>'25',
        'component_subcontract'=>'5','component_other'=>'10','labor_driver'=>'norm','labor_norm'=>'2.5','labor_hourly_rate'=>'50',
        'reason'=>'FICTIEVE werkbladinvoer'];
    $before=(string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
    [$status]=$send('owner',$workbench,$form('owner')+$worksheet);
    $stored=$db->query("SELECT * FROM calculation_lines WHERE description='FICTIEF vijf kosten in één regel'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($status===303&&$stored['calc_labor_hours']==='25.0000'&&$stored['subcontracting_unit_cost']==='5.0000'
        &&bccomp(bcsub((string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn(),$before,8),'6150',8)===0,'new_combined_line_with_norm_exact');
    $editWorksheet=array_replace($worksheet,['line_id'=>substr($stored['code'],2),'worksheet_entry'=>'1','unit'=>'cm','labor_hours'=>'25','labor_norm'=>'2.5']);
    [$status]=$send('owner',$workbench,$form('owner')+$editWorksheet);
    $converted=$db->query("SELECT * FROM calculation_lines WHERE description='FICTIEF vijf kosten in één regel'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($status===303&&$converted['quantity']==='1000.0000'&&$converted['unit']==='cm'
        &&$converted['labour_unit_cost']==='1.2500'&&$converted['material_unit_cost']==='4.5000'
        &&$converted['calc_labor_hours']==='25.0000'
        &&bccomp(bcsub((string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn(),$before,8),'6150',8)===0,'unit_conversion_preserves_each_cost_and_norm_hours');
    $unknown=array_replace($editWorksheet,['unit'=>'m²','quantity'=>'1000','labor_norm'=>'0.025',
        'component_labor'=>'1.25','component_material'=>'4.5','component_equipment'=>'0.25','component_subcontract'=>'0.05','component_other'=>'0.1']);
    [$status,$reason]=$send('owner',$workbench,$form('owner')+$unknown);
    calcCheck($status===422&&str_contains($reason,'gecontroleerde maatvoering of conversiefactor')
        &&$converted===$db->query("SELECT * FROM calculation_lines WHERE description='FICTIEF vijf kosten in één regel'")->fetch(PDO::FETCH_ASSOC),
        'unknown_unit_conversion_does_not_write');
    $adjustedWorksheet=array_replace($worksheet,['description'=>'FICTIEF afzonderlijke componentcorrecties','component_adjustment_mode'=>'1',
        'material_loss_percent'=>'10','extra_labor_hours'=>'5']);
    $beforeAdjusted=(string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
    [$status]=$send('owner',$workbench,$form('owner')+$adjustedWorksheet);
    $readAdjusted=static fn()=>$db->query("SELECT * FROM calculation_lines WHERE description='FICTIEF afzonderlijke componentcorrecties'")->fetch(PDO::FETCH_ASSOC);
    $adjusted=$readAdjusted();
    calcCheck($status===303&&$adjusted['quantity']==='10.0000'&&$adjusted['material_unit_cost']==='495.0000'
        &&$adjusted['labour_unit_cost']==='150.0000'&&$adjusted['calc_labor_hours']==='30.0000'
        &&$adjusted['equipment_unit_cost']==='25.0000'&&$adjusted['subcontracting_unit_cost']==='5.0000'&&$adjusted['other_unit_cost']==='10.0000'
        &&bccomp(bcsub((string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn(),$beforeAdjusted,8),'6850',8)===0,
        'mixed_material_loss_extra_hours_only_own_components');
    $editAdjusted=array_replace($adjustedWorksheet,['line_id'=>substr($adjusted['code'],2),'worksheet_entry'=>'1','labor_hours'=>'25']);
    [$status]=$send('owner',$workbench,$form('owner')+$editAdjusted);
    calcCheck($status===303&&$readAdjusted()===$adjusted,'mixed_adjustment_repeat_does_not_compound');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($editAdjusted,['component_adjustment_mode'=>'0','material_loss_percent'=>'','extra_labor_hours'=>'']));
    calcCheck($status===422&&$readAdjusted()===$adjusted,'missing_explicit_component_mode_cannot_erase_evidence');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($editAdjusted,['quantity'=>'3','extra_labor_hours'=>'1']));
    calcCheck($status===422&&$readAdjusted()===$adjusted,'inexact_component_adjustment_does_not_write');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($editAdjusted,['material_loss_percent'=>'','extra_labor_hours'=>'']));
    $cleared=$readAdjusted();
    calcCheck($status===303&&$cleared['calc_labor_hours']==='25.0000'&&$cleared['material_unit_cost']==='450.0000'
        &&!str_contains((string)$cleared['source_details'],'_office_component_adjustment_v1'),'explicit_clear_restores_base_values');
    // Review: a pre-existing material row acquires a zero-tariff labor norm
    // through ordinary worksheet editing, with no component corrections.
    $freeLabor=['action'=>'save_line','line_id'=>'review-free-labor','cost_type'=>'material',
        'description'=>'FICTIEF materiaal met onbetaalde arbeid','quantity'=>'10','unit'=>'m¹',
        'component_labor'=>'0','component_material'=>'10','component_equipment'=>'0',
        'component_subcontract'=>'0','component_other'=>'0','reason'=>'FICTIEVE reviewproef'];
    [$status]=$send('owner',$workbench,$form('owner')+$freeLabor);
    calcCheck($status===303,'zero_tariff_review_existing_material_row_created');
    [$status,$page]=$send('owner',$workbench);
    calcCheck($status===200&&preg_match('/<strong>([0-9.]+) begrote arbeidsuren<\/strong>/',$page,$beforeHours)===1,'zero_tariff_review_before_hours_read');
    $beforeFreeCost=(string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn();
    $editFree=array_replace($freeLabor,['worksheet_entry'=>'1','labor_driver'=>'norm','labor_norm'=>'2.5','labor_hourly_rate'=>'0']);
    [$status]=$send('owner',$workbench,$form('owner')+$editFree);
    $freeRow=$db->query("SELECT * FROM calculation_lines WHERE code='M:review-free-labor'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($status===303&&$freeRow['calc_labor_hours']==='25.0000'&&$freeRow['calc_labor_hourly_rate']==='0.0000'
        &&$freeRow['labour_unit_cost']==='0.0000'&&$freeRow['material_unit_cost']==='10.0000'
        &&!str_contains((string)$freeRow['source_details'],'_office_component_adjustment_v1')
        &&bccomp((string)$db->query('SELECT direct_cost FROM calculation_versions')->fetchColumn(),$beforeFreeCost,8)===0,
        'zero_tariff_review_stores_25_hours_without_financial_change');
    [$status,$page]=$send('owner',$workbench);
    calcCheck($status===200&&preg_match('/<strong>([0-9.]+) begrote arbeidsuren<\/strong>/',$page,$afterHours)===1
        &&bccomp(bcsub($afterHours[1],$beforeHours[1],4),'25',4)===0,'zero_tariff_review_project_total_increases_by_exactly_25_hours');
    $unitInput=['action'=>'save_company_unit','unit_code'=>'montagepakket','unit_label'=>'FICTIEF Montagepakket','unit_reason'=>'FICTIEVE keuze','unit_active'=>'1','expected_unit_revision'=>'0'];
    $unitFinancial=$financialState();
    [$status]=$send('editor',$workbench,$form('editor')+$unitInput);
    calcCheck($status===403,'unit_editor_cannot_manage_company_list');
    [$status]=$send('owner',$workbench,array_replace($form('owner')+$unitInput,['csrf'=>str_repeat('0',64)]));
    calcCheck($status===403,'unit_admin_csrf_required');
    [$status]=$send('owner',$workbench,$form('owner')+$unitInput);
    calcCheck($status===303&&$financialState()===$unitFinancial,'unit_created_without_calculation_changes');
    [$status,$unitPage]=$send('editor',$workbench);
    calcCheck($status===200&&str_contains($unitPage,'value="montagepakket" label="FICTIEF Montagepakket"'),'active_company_unit_available_to_editors');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($unitInput,['unit_code'=>'m2']));
    calcCheck($status===409,'standard_alias_cannot_be_overwritten');
    $customLine=array_replace($worksheet,['description'=>'FICTIEF eigen eenheid','unit'=>'montagepakket']);
    [$status]=$send('owner',$workbench,$form('owner')+$customLine);
    $custom=$db->query("SELECT * FROM calculation_lines WHERE description='FICTIEF eigen eenheid'")->fetch(PDO::FETCH_ASSOC);
    calcCheck($status===303&&$custom['unit']==='montagepakket','active_custom_unit_saves_exact_literal');
    $disable=array_replace($unitInput,['expected_unit_revision'=>'1','unit_active'=>'0','unit_reason'=>'FICTIEF uitfaseren']);
    [$status]=$send('owner',$workbench,$form('owner')+$disable);
    calcCheck($status===303,'unit_deactivated_by_revision');
    [$status]=$send('owner',$workbench,$form('owner')+$disable);
    calcCheck($status===409,'unit_stale_revision_rejected');
    [$status,$unitPage]=$send('owner',$workbench.'&manage_unit=montagepakket');
    calcCheck($status===200&&!str_contains($unitPage,'value="montagepakket" label=')&&str_contains($unitPage,'FICTIEF uitfaseren'),'inactive_choice_removed_and_history_retained');
    $beforeInvalid=$financialState();
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($customLine,['description'=>'FICTIEF inactief nieuw']));
    calcCheck($status===422&&$financialState()===$beforeInvalid,'inactive_custom_unit_blocks_new_row');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($customLine,['description'=>'FICTIEF vrije nieuw','unit'=>'unknown_test']));
    calcCheck($status===422&&$financialState()===$beforeInvalid,'unknown_custom_unit_blocks_new_row');
    [$status]=$send('owner',$workbench,$form('owner')+array_replace($customLine,['line_id'=>substr($custom['code'],2),'worksheet_entry'=>'1','description'=>'FICTIEF historische eenheid']));
    calcCheck($status===303&&$db->query("SELECT unit FROM calculation_lines WHERE id=".$custom['id'])->fetchColumn()==='montagepakket','inactive_existing_literal_retained');
    // Current reviewed element is 18 pieces, width 1.2, height 1.5.
    $sourceLine=['action'=>'save_line','line_id'=>'geometry-unit-source','cost_type'=>'material','description'=>'FICTIEF meetomrekening',
        'unit'=>'st','quantity'=>'18','unit_price_eur'=>'18','component_labor'=>'9','component_material'=>'18','component_equipment'=>'3.6',
        'component_subcontract'=>'5.4','component_other'=>'1.8','labor_driver'=>'hours','labor_hours'=>'16.2','labor_hourly_rate'=>'10',
        'building_element_id'=>(string)$documentElement['id'],
        'building_element_revision'=>'2','source_building_id'=>'4','reason'=>'FICTIEVE exacte gebouwbron'];
    [$status]=$send('owner',$workbench,$form('owner')+$sourceLine);
    calcCheck($status===303,'measured_conversion_fixture_linked_to_current_reviewed_element');
    $beforeGeometryConversion=$financialState();
    $geometryUrl=$workbench.'&edit_line_id=geometry-unit-source&geometry_basis=area';
    [$status,$geo]=$send('owner',$geometryUrl);
    calcCheck($status===200&&str_contains($geo,'data-calc-measured-conversion="verified"')&&str_contains($geo,'32.4000 m²')
        &&str_contains($geo,'10.0000')&&$financialState()===$beforeGeometryConversion,'reviewed_area_conversion_preserves_component_total_without_writes');
    $conversion=$form('owner')+['action'=>'save_measured_conversion','line_id'=>'geometry-unit-source','geometry_basis'=>'area',
        'geometry_proposal_hash'=>$field($geo,'geometry_proposal_hash')];
    [$status,$geo]=$send('editor',$geometryUrl);
    calcCheck($status===200&&!str_contains($geo,'data-calc-measured-conversion="verified"')&&$financialState()===$beforeGeometryConversion,'measured_conversion_requires_document_and_building_acl');
    [$status]=$send('editor',$workbench,array_replace($conversion,$form('editor')));
    calcCheck($status===422&&$financialState()===$beforeGeometryConversion,'measured_conversion_post_requires_document_and_building_acl');
    [$status]=$send('owner',$workbench,array_replace($conversion,['geometry_proposal_hash'=>str_repeat('0',64)]));
    calcCheck($status===422&&$financialState()===$beforeGeometryConversion,'measured_conversion_tampered_proposal_rejected');
    $db->prepare('UPDATE office_building_elements SET revision=revision+1 WHERE id=?')->execute([$documentElement['id']]);
    [$status,$geo]=$send('owner',$geometryUrl);
    calcCheck($status===200&&!str_contains($geo,'data-calc-measured-conversion="verified"')&&$financialState()===$beforeGeometryConversion,'stale_measured_conversion_blocked_without_writes');
    [$status]=$send('owner',$workbench,$conversion);
    calcCheck($status===422&&$financialState()===$beforeGeometryConversion,'stale_measured_conversion_post_rolled_back');
    $db->prepare('UPDATE office_building_elements SET revision=2 WHERE id=?')->execute([$documentElement['id']]);
    file_put_contents($originalPath,'FICTIEF gewijzigd origineel');
    [$status]=$send('owner',$workbench,$conversion);
    calcCheck($status===422&&$financialState()===$beforeGeometryConversion,'measured_conversion_original_bytes_rechecked_at_confirmation');
    file_put_contents($originalPath,$documentBytes);
    $prior=$db->query("SELECT * FROM calculation_lines WHERE code='M:geometry-unit-source'")->fetch(PDO::FETCH_ASSOC);
    [$status]=$send('owner',$workbench,$conversion);
    $converted=$db->query("SELECT * FROM calculation_lines WHERE code='M:geometry-unit-source'")->fetch(PDO::FETCH_ASSOC);
    $evidence=json_decode($converted['source_details'],true)['_office_measured_conversion_v1']??null;
    calcCheck($status===303&&$converted['id']===$prior['id']&&$converted['unit']==='m²'&&$converted['quantity']==='32.4000'
        &&$converted['calc_net_quantity']==='32.4000'&&$converted['calc_quantity_source_ref']===$prior['calc_quantity_source_ref']
        &&$converted['material_unit_cost']==='10.0000'&&$converted['labour_unit_cost']==='5.0000'
        &&$converted['equipment_unit_cost']==='2.0000'&&$converted['subcontracting_unit_cost']==='3.0000'
        &&$converted['other_unit_cost']==='1.0000'&&$converted['calc_labor_hours']==='16.2000'&&$converted['calc_labor_norm']==='0.5000'
        &&$converted['calc_labor_hourly_rate']==='10.0000'&&($evidence['proposal_hash']??null)===$conversion['geometry_proposal_hash']
        &&(int)$db->query("SELECT building_element_revision FROM office_calc_line_building_sources WHERE calculation_line_id=".$converted['id'])->fetchColumn()===2,
        'measured_conversion_confirmed_in_same_canonical_row_with_source_and_labor');
    $afterConversion=$financialState();
    calcCheck($afterConversion[1]===$beforeGeometryConversion[1]&&count($afterConversion[3])===count($beforeGeometryConversion[3])+1,
        'measured_conversion_preserves_version_total_and_records_one_audit');
    [$status]=$send('owner',$workbench,$conversion);
    calcCheck($status===409&&$financialState()===$afterConversion,'measured_conversion_replay_rejected');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'save_line','line_id'=>'geometry-unit-source','cost_type'=>'material',
        'description'=>'FICTIEF vrije scope','unit'=>'m²','quantity'=>'33','component_labor'=>'5','component_material'=>'10',
        'component_equipment'=>'2','component_subcontract'=>'3','component_other'=>'1','labor_driver'=>'hours','labor_hours'=>'16.2','labor_hourly_rate'=>'10']);
    calcCheck($status===422&&$financialState()===$afterConversion,'measured_conversion_scope_cannot_be_overwritten');
    $db->exec("UPDATE office_crm_opportunities SET revision=2 WHERE id=11");
    [$status,$page]=$send('owner',$workbench);calcCheck($status===200 && str_contains($page,'Deal gewijzigd'),'changed_deal_keeps_workbench_access');
    [$status]=$send('owner',$workbench,$form('owner')+['action'=>'review_deal_revision','deal_revision'=>'2']);calcCheck($status===303,'deal_revision_reviewed');
    calcCheck((int)$db->query('SELECT reviewed_by FROM office_calc_deal_revision_reviews WHERE draft_id=1 AND deal_revision=2')->fetchColumn()===7,'review_actor_persisted');
    require_once __DIR__.'/test_calc_external_history.php';
    exerciseExternalCalcHistory($db,1,7);
    [$status,$page]=$send('owner',$workbench);
    calcCheck($status===200&&!str_contains($page,'FICTIEF historische importregel'),'history_append_does_not_replace_active_workbench');
    $db->exec("UPDATE calculation_versions SET status='accepted' WHERE status<>'external_history'");
    [$status]=$send('owner',$workbench);calcCheck($status===403,'accepted_version_locked');
    echo "CALC_WORKBENCH_REAL_LOGIN_HTTP=PASS\n";
} finally {
    $db->exec('UPDATE office_operator_accounts SET active=0');
    $db->exec('UPDATE office_operator_sessions SET revoked_at=UTC_TIMESTAMP() WHERE revoked_at IS NULL');
    proc_terminate($process);proc_close($process);
    $cleanup=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($cleanup as $file){if($file->isDir())rmdir($file->getPathname());else unlink($file->getPathname());}
    rmdir($temp);
}
