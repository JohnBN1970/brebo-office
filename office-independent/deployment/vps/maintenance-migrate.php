<?php
declare(strict_types=1);

/**
 * Explicit additive MJOP activation for isolated Office-test.
 * Install this reviewed Git blob as a root-owned 0700 file before executing:
 * /usr/local/sbin/office-test-maintenance-migrate.php
 * --plan and --verify are read-only; --apply backs up first and never changes
 * runtime flags, access grants, project membership, or production.
 * Separate --plan-report-chain / --apply-report-chain / --verify-report-chain
 * extend only the existing central approval, issuance and mail ledger schemas.
 * All three reviewed migration classes are loaded from a root-private copy.
 */
function mjopBlock(string $reason): never
{
    fwrite(STDERR, 'MJOP_VPS=BLOCKED '.$reason.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    mjopBlock('ROOT_CLI_REQUIRED');
}
$requestedMode = $argv[1] ?? '';
$reportChain = in_array($requestedMode, ['--plan-report-chain','--apply-report-chain','--verify-report-chain'], true);
$mode = $reportChain ? substr($requestedMode, 0, -strlen('-report-chain')) : $requestedMode;
$expectedSha = $argv[2] ?? '';
$confirmation = $argv[3] ?? '';
$requiredConfirmation = $reportChain ? 'CONFIRM-OFFICE-TEST-REPORT-CHAIN' : 'CONFIRM-OFFICE-TEST-MAINTENANCE';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirmation !== $requiredConfirmation)
    || ($mode !== '--apply' && $confirmation !== '')) {
    mjopBlock('USAGE_PLAN_VERIFY_APPLY_SHA');
}
$trustedScript = '/usr/local/sbin/office-test-maintenance-migrate.php';
clearstatcache(true, $trustedScript);
if (realpath(__FILE__) !== $trustedScript || is_link($trustedScript)
    || fileowner($trustedScript) !== 0 || (fileperms($trustedScript) & 0077) !== 0) {
    mjopBlock('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}
$release = realpath('/srv/brebo/office-test/current');
if (!is_string($release)
    || preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D', $release, $match) !== 1
    || $match[1] !== $expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha')) !== $expectedSha) {
    mjopBlock('ACTIVE_TEST_RELEASE_REQUIRED');
}

try {
    // The deploy account owns the source release, not this root-only helper.
    // Verify the exact reviewed Git blob, copy into an exclusive root-owned file
    // and only include that immutable copy as root (never include from release).
    $schemaPath = $release.'/src/Maintenance/OfficeMaintenanceSchema.php';
    if (!is_file($schemaPath) || is_link($schemaPath)) mjopBlock('MAINTENANCE_SCHEMA_SOURCE_MISSING');
    $schemaBytes = file_get_contents($schemaPath);
    $reviewedBlob = 'c7606a04222b4fc297fedae28672033fc7f04505';
    if (!is_string($schemaBytes)
        || !hash_equals($reviewedBlob, sha1('blob '.strlen($schemaBytes)."\0".$schemaBytes))) {
        mjopBlock('REVIEWED_MAINTENANCE_SCHEMA_BLOB_MISMATCH');
    }
    $temporary = tempnam('/run', '.mjop-reviewed-schema-');
    if (!is_string($temporary) || dirname($temporary) !== '/run') mjopBlock('TRUSTED_COPY_UNAVAILABLE');
    try {
        chmod($temporary, 0600);
        if (file_put_contents($temporary, $schemaBytes, LOCK_EX) !== strlen($schemaBytes)) {
            mjopBlock('TRUSTED_COPY_INCOMPLETE');
        }
        require $temporary;
    } finally {
        @unlink($temporary);
    }
    $schemaClass = \Brebo\Office\Maintenance\OfficeMaintenanceSchema::class;
    $statements = $schemaClass::statements('mysql');
    if (count($statements) !== 3
        || array_keys($schemaClass::COLUMNS) !== [
            'office_maintenance_dossiers','office_maintenance_revisions','office_maintenance_reports'
        ]) mjopBlock('REVIEWED_MAINTENANCE_DDL_MISMATCH');

    $config = '/etc/brebo/office-test-db.env';
    clearstatcache(true, $config);
    if (!is_file($config) || is_link($config) || fileowner($config) !== 0
        || (fileperms($config) & 0077) !== 0) mjopBlock('PRIVATE_TEST_DB_CONFIG_REQUIRED');
    $raw = file_get_contents($config);
    if (!is_string($raw)) mjopBlock('PRIVATE_TEST_DB_CONFIG_UNREADABLE');
    $env = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $m)) continue;
        $value = trim($m[2]);
        if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'")
            && substr($value, -1) === $value[0]) $value = substr($value, 1, -1);
        $env[$m[1]] = $value;
    }
    if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
        || ($env['OFFICE_TEST_DB_USER'] ?? '') !== 'brebo_office_test'
        || !in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost','127.0.0.1'], true)
        || !isset($env['OFFICE_TEST_DB_PASSWORD']) || $env['OFFICE_TEST_DB_PASSWORD'] === '') {
        mjopBlock('ISOLATED_OFFICE_TEST_DATABASE_REQUIRED');
    }
    $db = new PDO(
        'mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]
    );
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        mjopBlock('DATABASE_IDENTITY_MISMATCH');
    }
    $parent = $db->query("SELECT c.COLUMN_TYPE,c.COLUMN_KEY,t.ENGINE
        FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
        WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME='office_buildings' AND c.COLUMN_NAME='id'")->fetch(PDO::FETCH_ASSOC);
    if (!$parent || !preg_match('/^bigint(?:\([0-9]+\))? unsigned$/Di', (string)$parent['COLUMN_TYPE'])
        || $parent['COLUMN_KEY'] !== 'PRI' || $parent['ENGINE'] !== 'InnoDB') {
        mjopBlock('BUILDING_PARENT_KEY_UNVERIFIED');
    }

    $targets = array_keys($schemaClass::COLUMNS);
    $present = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN
        ('office_maintenance_dossiers','office_maintenance_revisions','office_maintenance_reports')")->fetchAll(PDO::FETCH_COLUMN);
    if (count($present) !== 0 && count($present) !== 3) mjopBlock('PARTIAL_MAINTENANCE_SCHEMA_MANUAL_REVIEW_REQUIRED');

    $ledgerColumns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_development_migrations'")->fetchAll(PDO::FETCH_COLUMN);
    if ($ledgerColumns !== [] && !in_array('migration_id', $ledgerColumns, true)) mjopBlock('MIGRATION_LEDGER_INVALID');
    if ($ledgerColumns !== [] && !in_array('checksum', $ledgerColumns, true)) mjopBlock('MIGRATION_LEDGER_INVALID');
    $checksum = hash('sha256', implode(";\n", $statements));
    $previous = false;
    if ($ledgerColumns !== []) {
        $find = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $find->execute([$schemaClass::MIGRATION]);
        $previous = $find->fetchColumn();
    }
    if ($previous !== false && !hash_equals((string)$previous, $checksum)) mjopBlock('MAINTENANCE_MIGRATION_CHECKSUM_CHANGED');
    if ($present === [] && $previous !== false) mjopBlock('REGISTERED_MAINTENANCE_TABLES_MISSING');
    if ($present !== [] && $previous === false) mjopBlock('UNREGISTERED_MAINTENANCE_SCHEMA_MANUAL_REVIEW_REQUIRED');

    $verified = static function(PDO $db) use ($schemaClass, $checksum): bool {
        if (!$schemaClass::ready($db)) return false;
        $q = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
        foreach ($schemaClass::COLUMNS as $table => $names) {
            $q->execute([$table]);
            if ($q->fetchAll(PDO::FETCH_COLUMN) !== $names) return false;
            $engine = $db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $engine->execute([$table]);
            if ($engine->fetchColumn() !== 'InnoDB') return false;
        }
        foreach ([
            ['office_maintenance_dossiers','office_buildings'],
            ['office_maintenance_revisions','office_maintenance_dossiers'],
            ['office_maintenance_reports','office_maintenance_dossiers'],
        ] as [$child,$parentTable]) {
            $fk = $db->prepare("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND REFERENCED_TABLE_NAME=?");
            $fk->execute([$child,$parentTable]);
            if ((int)$fk->fetchColumn() !== 1) return false;
        }
        foreach ([
            'office_maintenance_dossiers'=>['building_id'],
            'office_maintenance_revisions'=>['building_id','revision'],
            'office_maintenance_reports'=>['report_id'],
        ] as $table=>$columns) {
            $pk = $db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY'
                AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
            $pk->execute([$table]);
            if ($pk->fetchAll(PDO::FETCH_COLUMN) !== $columns) return false;
        }
        $entry = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $entry->execute([$schemaClass::MIGRATION]);
        $recorded = $entry->fetchColumn();
        return is_string($recorded) && hash_equals($recorded, $checksum);
    };

    $reportClasses = [];
    $reportReady = [];
    if ($reportChain) {
        if (count($present) !== 3 || !$verified($db)) mjopBlock('REPORT_CHAIN_MAINTENANCE_SCHEMA_REQUIRED');
        // Pin every PHP dependency before executing any of these classes as root.
        // The relative require_once chain must resolve inside a private staging tree.
        $reviewedReportSources = [
            'Documents/OfficeReportBuildingApprovalSchema.php'=>'a6eab6d8e054faaec639112b4c7d771de1b78963',
            'Documents/OfficeReportBuildingIssuanceSchema.php'=>'094894f24f43f86ee686b2e492feb3dfeddca7ac',
            'Mail/OfficeMailBuildingReportEvidence.php'=>'7903684ab9e793dddcfa655be51a1f71a2163062',
        ];
        $stage = '/run/.mjop-report-chain-'.bin2hex(random_bytes(16));
        if (!mkdir($stage,0700)) mjopBlock('REPORT_CHAIN_PRIVATE_STAGE_FAILED');
        register_shutdown_function(static function() use ($stage,$reviewedReportSources): void {
            foreach (array_keys($reviewedReportSources) as $relative) @unlink($stage.'/'.$relative);
            @rmdir($stage.'/Documents'); @rmdir($stage.'/Mail'); @rmdir($stage);
        });
        if (is_link($stage) || fileowner($stage)!==0 || (fileperms($stage)&0077)!==0
            || !mkdir($stage.'/Documents',0700) || !mkdir($stage.'/Mail',0700)) {
            mjopBlock('REPORT_CHAIN_PRIVATE_STAGE_UNSAFE');
        }
        foreach ($reviewedReportSources as $relative=>$expectedBlob) {
            $source = $release.'/src/'.$relative;
            if (!is_file($source) || is_link($source)) mjopBlock('REPORT_CHAIN_REVIEWED_SOURCE_MISSING');
            $bytes = file_get_contents($source);
            if (!is_string($bytes) || !hash_equals($expectedBlob,sha1('blob '.strlen($bytes)."\0".$bytes))) {
                mjopBlock('REPORT_CHAIN_REVIEWED_SOURCE_HASH_MISMATCH');
            }
            $copy = $stage.'/'.$relative;
            if (file_put_contents($copy,$bytes,LOCK_EX)!==strlen($bytes) || !chmod($copy,0600)) {
                mjopBlock('REPORT_CHAIN_TRUSTED_COPY_FAILED');
            }
        }
        // No release PHP is included directly. This require loads only the three
        // hash-verified immutable private copies via their existing dependencies.
        require_once $stage.'/Mail/OfficeMailBuildingReportEvidence.php';
        $reportClasses = [
            \Brebo\Office\Documents\OfficeReportBuildingApprovalSchema::class,
            \Brebo\Office\Documents\OfficeReportBuildingIssuanceSchema::class,
            \Brebo\Office\Mail\OfficeMailBuildingReportEvidence::class,
        ];
        // Do not bootstrap unrelated central schemas, users, permissions or mail.
        // Missing prerequisites are reported before backup or DDL.
        $requiredTables = [
            'office_development_migrations','office_documents','office_document_originals',
            'office_document_sources','office_document_contexts','office_report_approvals',
            'office_report_number_sequences','office_report_number_receipts','office_report_issuances',
            'office_mail_outbound_deliveries',
        ];
        $engine=$db->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
        foreach ($requiredTables as $table) {
            $engine->execute([$table]);
            if ($engine->fetchColumn()!=='InnoDB') mjopBlock('REPORT_CHAIN_PREREQUISITE_'.$table);
        }
        $columns=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
        $primary=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX");
        $originals=[
            'office_report_number_sequences'=>[['administration_code','issue_year','last_sequence'],['administration_code','issue_year']],
            'office_report_number_receipts'=>[['administration_code','project_id','report_id','revision','report_number','issue_year','sequence_number','actor_id','created_at'],['administration_code','project_id','report_id','revision']],
            'office_report_issuances'=>[['project_id','report_id','revision','administration_code','report_number','document_id','snapshot_hash','manifest_hash','pdf_hash','issued_by','issued_at'],['project_id','report_id','revision']],
            'office_mail_outbound_deliveries'=>[['id','idempotency_key','mailbox_id','operator_id','recipient','subject','body_sha256','status','transport_reference','created_at','updated_at'],['id']],
        ];
        foreach ($originals as $table=>[$names,$pk]) {
            $columns->execute([$table]); $actual=$columns->fetchAll(PDO::FETCH_COLUMN);
            $primary->execute([$table]);
            $allowBuilding=in_array($table,['office_report_number_receipts','office_report_issuances'],true);
            if (($actual!==$names && (!$allowBuilding || $actual!==[...$names,'building_id']))
                || $primary->fetchAll(PDO::FETCH_COLUMN)!==$pk) {
                mjopBlock('REPORT_CHAIN_PREREQUISITE_STRUCTURE_'.$table);
            }
        }
        $indexes=$db->prepare("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND NON_UNIQUE=0 ORDER BY INDEX_NAME,SEQ_IN_INDEX");
        $requiredUnique=[
            'office_report_number_receipts'=>[['administration_code','report_number'],['administration_code','issue_year','sequence_number']],
            'office_report_issuances'=>[['administration_code','report_number'],['document_id']],
            'office_mail_outbound_deliveries'=>[['idempotency_key']],
        ];
        foreach ($requiredUnique as $table=>$keys) {
            $indexes->execute([$table]); $actual=[];
            foreach ($indexes->fetchAll(PDO::FETCH_ASSOC) as $row) $actual[$row['INDEX_NAME']][]=$row['COLUMN_NAME'];
            foreach ($keys as $key) if (!in_array($key,$actual,true)) mjopBlock('REPORT_CHAIN_PREREQUISITE_UNIQUE_'.$table);
        }
        $ledger=$db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
        $predecessorsReady=true;
        foreach ($reportClasses as $class) {
            $ready=$class::ready($db);
            $ledger->execute([$class::ID]); $recorded=$ledger->fetchColumn();
            if ((!$ready && $recorded!==false) || ($ready && !$predecessorsReady)) {
                mjopBlock('REPORT_CHAIN_SCHEMA_DRIFT_'.$class::ID);
            }
            $reportReady[$class::ID]=$ready;
            $predecessorsReady=$predecessorsReady && $ready;
            echo 'MJOP_REPORT_MIGRATION='.$class::ID.' STATE='.($ready?'VERIFIED':'PENDING').PHP_EOL;
        }
    }
    $reportPending = $reportChain && in_array(false,$reportReady,true);

    echo 'MJOP_RELEASE='.$expectedSha.PHP_EOL;
    echo 'MJOP_TEST_DATABASE=brebo_office_test'.PHP_EOL;
    foreach ($statements as $i=>$sql) {
        echo 'MJOP_REVIEW_TABLE='.$targets[$i].' SHA256='.hash('sha256',$sql).PHP_EOL;
    }
    if ($mode === '--plan') {
        if ($present !== [] && !$verified($db)) mjopBlock('EXISTING_MAINTENANCE_SCHEMA_UNVERIFIED');
        echo 'MJOP_SCHEMA='.($present === [] ? 'PLAN_CREATE_THREE_TABLES' : 'ALREADY_VERIFIED').PHP_EOL;
        if ($reportChain) echo 'MJOP_REPORT_CHAIN_SCHEMA='.($reportPending?'PLAN_PENDING':'VERIFIED').PHP_EOL;
        echo "MJOP_PLAN_ONLY=YES NO_WRITES=YES\n";
        exit(0);
    }
    if ($mode === '--verify') {
        if (count($present) !== 3 || !$verified($db)) mjopBlock('MAINTENANCE_SCHEMA_NOT_VERIFIED');
        if ($reportPending) mjopBlock('REPORT_CHAIN_SCHEMA_NOT_VERIFIED');
        if ($reportChain) echo "MJOP_REPORT_CHAIN_SCHEMA=VERIFIED\n";
        echo "MJOP_SCHEMA=VERIFIED\nMJOP_AUTHENTICATED_ACCEPTANCE=STILL_REQUIRED\n";
        exit(0);
    }
    if ($present !== [] && !$reportPending) {
        if (!$verified($db)) mjopBlock('EXISTING_MAINTENANCE_SCHEMA_UNVERIFIED');
        if ($reportChain) echo "MJOP_REPORT_CHAIN_SCHEMA=ALREADY_VERIFIED\n";
        echo "MJOP_SCHEMA=ALREADY_INSTALLED_VERIFIED\n";
        exit(0);
    }
    if ($reportChain && (int)$db->query("SELECT GET_LOCK('office_mjop_report_chain_activation',0)")->fetchColumn()!==1) {
        mjopBlock('REPORT_CHAIN_ACTIVATION_LOCK_UNAVAILABLE');
    }

    if (realpath('/srv/brebo/office-test/current') !== $release) mjopBlock('RELEASE_CHANGED_DURING_OPERATION');
    $backupDir = '/var/backups/brebo-office-test';
    if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) mjopBlock('BACKUP_DIRECTORY_CREATE_FAILED');
    if (is_link($backupDir) || fileowner($backupDir) !== 0
        || (fileperms($backupDir) & 0077) !== 0) mjopBlock('BACKUP_DIRECTORY_UNSAFE');
    $dump = is_executable('/usr/bin/mariadb-dump') ? '/usr/bin/mariadb-dump'
        : (is_executable('/usr/bin/mysqldump') ? '/usr/bin/mysqldump' : '');
    if ($dump === '') mjopBlock('MYSQL_DUMP_UNAVAILABLE');
    $defaults = tempnam($backupDir, '.mjop-client-');
    $partial = tempnam($backupDir, '.mjop-backup-');
    // exit() on a failed safety gate must not strand the temporary client file.
    register_shutdown_function(static function() use ($defaults,$partial): void {
        if (is_string($defaults)) @unlink($defaults);
        if (is_string($partial)) @unlink($partial);
    });
    if (!is_string($defaults) || !is_string($partial)) mjopBlock('BACKUP_TEMPORARY_FILE_FAILED');
    try {
        chmod($defaults,0600); chmod($partial,0600);
        $quote = static fn(string $v): string => '"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$v).'"';
        $settings = "[client]\nuser=".$quote($env['OFFICE_TEST_DB_USER'])
            ."\npassword=".$quote($env['OFFICE_TEST_DB_PASSWORD'])
            ."\nhost=".$quote($env['OFFICE_TEST_DB_HOST'])."\n";
        if (file_put_contents($defaults, $settings, LOCK_EX) !== strlen($settings)) mjopBlock('BACKUP_CREDENTIAL_FILE_FAILED');
        $command = [$dump,'--defaults-extra-file='.$defaults,
            '--single-transaction','--quick','--skip-lock-tables','--no-tablespaces',
            '--skip-add-drop-database','brebo_office_test'];
        $pipes = [];
        $process = proc_open($command,
            [0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']], $pipes);
        if (!is_resource($process)) mjopBlock('BACKUP_PROCESS_UNAVAILABLE');
        fclose($pipes[0]);
        $output = gzopen($partial,'wb9');
        if ($output === false) mjopBlock('BACKUP_ARCHIVE_OPEN_FAILED');
        $bytes = 0;
        $complete = true;
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 65536);
            if ($chunk === false) { $complete = false; break; }
            if ($chunk === '') { usleep(1000); continue; }
            $bytes += strlen($chunk);
            if (gzwrite($output,$chunk) !== strlen($chunk)) { $complete = false; break; }
        }
        fclose($pipes[1]);
        gzclose($output);
        $status = proc_close($process);
        clearstatcache(true,$partial);
        if (!$complete || $status !== 0 || $bytes < 1024 || filesize($partial) < 128) {
            mjopBlock('BACKUP_FAILED_NO_SCHEMA_WRITES');
        }
        $backup = $backupDir.'/office-test-pre-mjop-'.($reportChain?'report-chain-':'').gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
        if (file_exists($backup) || !rename($partial,$backup)) mjopBlock('BACKUP_FINALIZE_FAILED');
        chmod($backup,0600);
        $gz = gzopen($backup,'rb');
        if ($gz === false) mjopBlock('BACKUP_VERIFY_OPEN_FAILED');
        $ok = true;
        while (!gzeof($gz)) {
            if (gzread($gz,65536) === false) { $ok = false; break; }
        }
        gzclose($gz);
        if (!$ok) mjopBlock('BACKUP_VERIFY_FAILED');
        echo 'MJOP_BACKUP=PRIVATE_ARCHIVE_GZIP_VERIFIED SHA256='.hash_file('sha256',$backup).PHP_EOL;
        echo "MJOP_BACKUP_RESTORE=NOT_TESTED\n";
    } finally {
        @unlink($defaults);
        @unlink($partial);
    }

    if (realpath('/srv/brebo/office-test/current') !== $release) mjopBlock('RELEASE_CHANGED_DURING_OPERATION');
    if ($reportChain) {
        foreach ($reportClasses as $class) {
            if (realpath('/srv/brebo/office-test/current') !== $release) mjopBlock('RELEASE_CHANGED_DURING_OPERATION');
            // Each existing registered migration revalidates its own exact
            // schema and checksum, then runs the bounded additive DDL.
            if (!$class::ready($db)) $class::migrate($db);
            if (!$class::ready($db)) mjopBlock('REPORT_CHAIN_POST_INSTALL_UNVERIFIED_'.$class::ID);
        }
        echo "MJOP_REPORT_CHAIN_SCHEMA=VERIFIED\n";
    } else {
        $schemaClass::migrate($db);
    }
    if (!$verified($db)) mjopBlock('POST_INSTALL_MAINTENANCE_SCHEMA_UNVERIFIED');
    echo "MJOP_SCHEMA=INSTALLED_VERIFIED\nMJOP_RUNTIME_FLAGS=UNCHANGED\nMJOP_AUTHENTICATED_ACCEPTANCE=STILL_REQUIRED\n";
} catch (Throwable $e) {
    fwrite(STDERR,'MJOP_VPS=BLOCKED '.get_class($e).PHP_EOL);
    exit(1);
}
