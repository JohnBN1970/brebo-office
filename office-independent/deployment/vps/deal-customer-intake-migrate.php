<?php
declare(strict_types=1);

/**
 * Office-test-only, explicitly authorized Deal customer intake schema installation.
 * No HTTP execution, no production database, no changes to CRM business rows.
 * --plan and --verify are read-only; --apply makes a private verified backup
 * before exactly one additive CREATE TABLE statement.
 * This installer never changes FPM flags, mail settings or public access.
 */
function deny(string $code): never {
    fwrite(STDERR, 'DEAL_CUSTOMER_INTAKE_VPS=BLOCKED '.$code.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) deny('ROOT_CLI_REQUIRED');
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirm = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirm !== 'CONFIRM-OFFICE-TEST-DEAL-CUSTOMER-INTAKE')
    || (in_array($mode, ['--plan','--verify'], true) && $confirm !== '')) {
    deny('USAGE_PLAN_APPLY_VERIFY_EXPECTED_RELEASE_SHA');
}

// A root process must never execute a script from the brebo-deploy-writable
// release tree. First install the reviewed Git blob as a root-owned 0700 file.
$trustedScript = '/usr/local/sbin/office-test-deal-customer-intake-migrate.php';
clearstatcache(true, $trustedScript);
if (realpath(__FILE__) !== $trustedScript || is_link($trustedScript)
    || fileowner($trustedScript) !== 0 || (fileperms($trustedScript) & 0077) !== 0) {
    deny('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}
$release = realpath('/srv/brebo/office-test/current');
if (!is_string($release)
    || preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D', $release, $match) !== 1
    || $match[1] !== $expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha')) !== $expectedSha) {
    deny('ACTIVE_RELEASE_IDENTITY_MISMATCH');
}

try {
    $config = '/etc/brebo/office-test-db.env';
    clearstatcache(true, $config);
    if (!is_file($config) || is_link($config) || fileowner($config) !== 0
        || (fileperms($config) & 0077) !== 0) deny('PRIVATE_CONFIG_REQUIRED');
    $raw = file_get_contents($config);
    if (!is_string($raw)) deny('CONFIG_UNREADABLE');
    $env = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $m)) continue;
        $value = trim($m[2]);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")
            && substr($value, -1) === $value[0]) $value = substr($value, 1, -1);
        $env[$m[1]] = $value;
    }
    if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
        || ($env['OFFICE_TEST_DB_USER'] ?? '') !== 'brebo_office_test'
        || !in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost','127.0.0.1'], true)
        || !isset($env['OFFICE_TEST_DB_PASSWORD']) || $env['OFFICE_TEST_DB_PASSWORD'] === '') deny('ISOLATED_DB_REQUIRED');

    $db = new PDO('mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') deny('DATABASE_IDENTITY_MISMATCH');
    $parent = $db->query("SELECT c.COLUMN_TYPE,t.ENGINE,c.COLUMN_KEY FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME
        WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME='office_crm_opportunities' AND c.COLUMN_NAME='id'")->fetch(PDO::FETCH_ASSOC);
    if (!$parent || !in_array(strtolower((string)$parent['COLUMN_TYPE']),['bigint unsigned','bigint(20) unsigned'],true)
        || $parent['ENGINE'] !== 'InnoDB' || $parent['COLUMN_KEY'] !== 'PRI') deny('CRM_PARENT_UNVERIFIED');

    $sqlFile = $release.'/deployment/sql/office-crm-deal-customer-intake.sql';
    // Pin the exact reviewed SQL blob; hash the bytes actually read before executing them.
    $reviewedBlob = 'd15b87177980ca0119b78d398e4dbac43de3e160';
    if (!is_file($sqlFile) || is_link($sqlFile)) deny('REVIEWED_SQL_MISSING');
    $sql=file_get_contents($sqlFile);
    if (!is_string($sql)||!hash_equals($reviewedBlob,hash('sha1','blob '.strlen($sql)."\0".$sql))) deny('REVIEWED_SQL_HASH_MISMATCH');
    $reviewedHash=hash('sha256',$sql);
    if (substr_count($sql,';')!==1||!str_starts_with(trim($sql),'CREATE TABLE IF NOT EXISTS office_crm_deal_customer_intake (')
        ||!str_ends_with(trim($sql),') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;')) deny('UNREVIEWED_SQL');
    $table='office_crm_deal_customer_intake';
    $tables=[$table];
    // Require canonical CRM/replay structures, not a second set of tables.
    $required=[
        'office_crm_opportunities'=>['id','relation_id','status','stage','revision'],
        'office_crm_relations'=>['id','status'],
        'office_crm_contact_people'=>['id','email','status'],
        'office_crm_relation_contacts'=>['relation_id','contact_id'],
        'office_operator_accounts'=>['id','active','can_edit_crm'],
        'office_crm_deal_categories'=>['opportunity_id','category_code'],
        'office_crm_deal_intake'=>['opportunity_id','revision','data_json','updated_by'],
        'office_crm_deal_intake_events'=>['opportunity_id','revision','actor_operator_id','reason','data_json'],
        'office_intake_signed_nonces'=>['source','nonce','received_at'],
    ];
    $columnQuery=$db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
    foreach ($required as $name=>$columns) {
        $columnQuery->execute([$name]);
        if (array_diff($columns,$columnQuery->fetchAll(PDO::FETCH_COLUMN))!==[]) deny('PREREQUISITE_SCHEMA_MISSING_'.$name);
    }
    $nonceKey=$db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_intake_signed_nonces' AND INDEX_NAME='PRIMARY' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    if ($nonceKey!==['source','nonce']) deny('REPLAY_KEY_UNVERIFIED');

    $ledger = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_development_migrations' AND COLUMN_NAME IN ('migration_id','checksum')")->fetchColumn();
    if ((int)$ledger !== 2) deny('MIGRATION_LEDGER_REQUIRED');
    // Serialize apply operations in the target database. The connection releases the lock on exit.
    if ($mode==='--apply' && (int)$db->query("SELECT GET_LOCK('brebo_office_test_deal_customer_intake_v1',0)")->fetchColumn()!==1) deny('MIGRATION_LOCK_UNAVAILABLE');
    $migrationId = 'crm-deal-customer-intake-v1';
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$migrationId]); $previous = $lookup->fetchColumn();
    if ($previous !== false && !hash_equals((string)$previous, hash('sha256', $sql))) deny('MIGRATION_CHECKSUM_CHANGED');

    $existing = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_crm_deal_customer_intake'")->fetchAll(PDO::FETCH_COLUMN);
    if ($existing === [] && $previous !== false) deny('MISSING_REGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED');
    if ($existing !== [] && $previous === false) deny('UNREGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED');

    $verify = static function(PDO $db): bool {
        $rows=$db->query("SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,CHARACTER_SET_NAME,COLLATION_NAME,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
        $expected=[
            'id'=>['bigint unsigned','NO'],'opportunity_id'=>['bigint unsigned','NO'],
            'relation_id'=>['bigint unsigned','NO'],'contact_id'=>['bigint unsigned','NO'],
            'email_hash'=>['char(64)','NO'],'invitation_hash'=>['char(64)','NO'],'session_hash'=>['char(64)','YES'],
            'scope_revision'=>['int unsigned','NO'],'deal_revision'=>['bigint unsigned','NO'],
            'categories_json'=>['text','NO'],'questions_json'=>['longtext','NO'],'draft_json'=>['longtext','NO'],
            'draft_revision'=>['int unsigned','NO'],'issued_by'=>['bigint unsigned','NO'],'issued_at'=>['bigint unsigned','NO'],
            'expires_at'=>['bigint unsigned','NO'],'token_used_at'=>['bigint unsigned','YES'],'submitted_at'=>['bigint unsigned','YES'],
            'revoked_at'=>['bigint unsigned','YES'],'revoked_by'=>['bigint unsigned','YES'],'reviewed_at'=>['bigint unsigned','YES'],
            'reviewed_by'=>['bigint unsigned','YES'],'review_decision'=>['varchar(16)','YES'],'review_reason'=>['varchar(500)','YES'],
            'accepted_keys_json'=>['text','YES'],'accepted_intake_revision'=>['int unsigned','YES'],
        ];
        if (array_column($rows,'COLUMN_NAME')!==array_keys($expected)) return false;
        foreach ($rows as $row) {
            $name=$row['COLUMN_NAME'];
            $type=preg_replace('/^(bigint|int)\([0-9]+\) unsigned$/D','$1 unsigned',strtolower($row['COLUMN_TYPE']));
            if ([$type,$row['IS_NULLABLE']]!==$expected[$name]) return false;
            if (in_array($name,['email_hash','invitation_hash','session_hash'],true)&&($row['CHARACTER_SET_NAME']!=='ascii'||$row['COLLATION_NAME']!=='ascii_bin')) return false;
            if ($name==='id'&&!str_contains($row['EXTRA'],'auto_increment')) return false;
        }
        $engine=$db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake'")->fetchColumn();
        if ($engine!=='InnoDB') return false;
        $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' AND INDEX_NAME=? AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
        foreach (['PRIMARY'=>'id','uq_deal_customer_invitation_hash'=>'invitation_hash','uq_deal_customer_session_hash'=>'session_hash'] as $name=>$column) {
            $q->execute([$name]);if ($q->fetchAll(PDO::FETCH_COLUMN)!==[$column]) return false;
        }
        $fk=$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_crm_deal_customer_intake' AND COLUMN_NAME='opportunity_id' AND REFERENCED_TABLE_NAME='office_crm_opportunities' AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
        return (int)$fk===1;
    };
    echo 'DEAL_CUSTOMER_INTAKE_RELEASE='.$expectedSha.PHP_EOL;
    echo 'DEAL_CUSTOMER_INTAKE_DATABASE=brebo_office_test'.PHP_EOL;
    foreach ($tables as $table) echo 'SCHEMA_TABLE='.$table.' '.(in_array($table,$existing,true)?'PRESENT':'MISSING').PHP_EOL;
    echo 'SCHEMA_SHA256='.$reviewedHash.PHP_EOL;
    if ($mode === '--plan') {
        echo 'DEAL_CUSTOMER_INTAKE_SCHEMA='.($existing === []?'PENDING':($verify($db)?'VERIFIED':'MISMATCH')).PHP_EOL;
        echo "PLAN_ONLY_NO_WRITES=YES\n";
        exit($existing === [] || $verify($db) ? 0 : 2);
    }
    if ($mode === '--verify') {
        if (count($existing) !== 1 || !$verify($db) || $previous === false) deny('INSTALLED_SCHEMA_NOT_VERIFIED');
        echo "DEAL_CUSTOMER_INTAKE_SCHEMA_VERIFIED=YES\n";
        exit(0);
    }
    if ($mode === '--apply') {
        if (realpath('/srv/brebo/office-test/current') !== $release) deny('RELEASE_CHANGED_DURING_OPERATION');
        if ($existing!==[]&&!$verify($db)) deny('SCHEMA_DRIFT_MANUAL_REVIEW_REQUIRED');
        if ($existing === [] ) {
            // Backup *before* MySQL DDL (which auto-commits). Credentials are in a
            // private temporary defaults file, never in the command line or logs.
            $backupDir = '/var/backups/brebo-office-test';
            if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) deny('BACKUP_DIRECTORY_CREATE_FAILED');
            if (is_link($backupDir) || fileowner($backupDir) !== 0
                || (fileperms($backupDir) & 0077) !== 0) deny('BACKUP_DIRECTORY_UNSAFE');
            $dump = is_executable('/usr/bin/mariadb-dump')?'/usr/bin/mariadb-dump':
                (is_executable('/usr/bin/mysqldump')?'/usr/bin/mysqldump':'');
            if ($dump === '') deny('MYSQL_DUMP_NOT_AVAILABLE');
            $defaults = tempnam($backupDir, '.deal-customer-intake-client-');
            if (!is_string($defaults)) deny('BACKUP_DEFAULTS_UNAVAILABLE');
            $tmpBackup = tempnam($backupDir, '.deal-customer-intake-dump-');
            if (!is_string($tmpBackup)) deny('BACKUP_TEMP_UNAVAILABLE');
            $esc = static fn(string $v): string=>'"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$v).'"';
            try {
                chmod($defaults, 0600);
                $clientConfig="[client]\nuser=".$esc($env['OFFICE_TEST_DB_USER'])."\npassword=".$esc($env['OFFICE_TEST_DB_PASSWORD'])."\nhost=".$esc($env['OFFICE_TEST_DB_HOST'])."\n";
                if (file_put_contents($defaults,$clientConfig,LOCK_EX)!==strlen($clientConfig)) throw new RuntimeException('BACKUP_DEFAULTS_WRITE_FAILED');
                unset($clientConfig);
                $command = [$dump, '--defaults-extra-file='.$defaults,
                    '--single-transaction','--quick','--skip-lock-tables','--no-tablespaces',
                    'brebo_office_test'];
                $pipes=[];
                $process=proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']], $pipes);
                if (!is_resource($process)) throw new RuntimeException('BACKUP_PROCESS_UNAVAILABLE');
                fclose($pipes[0]);
                $gz=gzopen($tmpBackup, 'wb9');
                if ($gz===false) throw new RuntimeException('BACKUP_ARCHIVE_OPEN_FAILED');
                $bytes=0;
                $complete=true;
                while (!feof($pipes[1])) {
                    $chunk=fread($pipes[1], 65536);
                    if ($chunk===false) { $complete=false; break; }
                    if ($chunk==='') { usleep(1000); continue; }
                    $bytes+=strlen($chunk);
                    if (gzwrite($gz,$chunk)!==strlen($chunk)) { $complete=false; break; }
                }
                fclose($pipes[1]);
                gzclose($gz);
                $status=proc_close($process);
                clearstatcache(true,$tmpBackup);
                if (!$complete || $status !== 0 || $bytes < 1024 || filesize($tmpBackup) < 128) throw new RuntimeException('BACKUP_FAILED_NO_SCHEMA_WRITES');
                $name='office-test-deal-customer-intake-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
                $backup=$backupDir.'/'.$name;
                if (file_exists($backup) || !rename($tmpBackup, $backup)) throw new RuntimeException('BACKUP_FINALIZE_FAILED');
                chmod($backup,0600);
                $check=gzopen($backup,'rb');
                if ($check===false) throw new RuntimeException('BACKUP_GZIP_UNREADABLE');
                while (!gzeof($check)) { if (gzread($check,65536)===false) throw new RuntimeException('BACKUP_GZIP_FAILED'); }
                gzclose($check);
                echo 'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE SHA256='.hash_file('sha256',$backup).PHP_EOL;
            } finally {
                @unlink($defaults);
                @unlink($tmpBackup);
            }
        }
        if (realpath('/srv/brebo/office-test/current')!==$release) deny('RELEASE_CHANGED_DURING_OPERATION');
        if ($existing===[]) $db->exec($sql);
        if (!$verify($db)) deny('POST_INSTALL_SCHEMA_UNVERIFIED');
        $record=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
        $record->execute([$migrationId,hash('sha256',$sql)]);
        $lookup->execute([$migrationId]);
        if (!hash_equals($reviewedHash,(string)$lookup->fetchColumn())) deny('POST_INSTALL_LEDGER_UNVERIFIED');
        echo "DEAL_CUSTOMER_INTAKE_SCHEMA=INSTALLED_VERIFIED\n";
        echo "DEAL_CUSTOMER_INTAKE_FLAG=NOT_CHANGED\nDEAL_CUSTOMER_INTAKE_MAIL=NOT_CHANGED\n";
        exit(0);
    }
} catch (Throwable $e) {
    // No DB credentials, paths containing personal data or SQL error bodies in output.
    $code=$e instanceof RuntimeException&&preg_match('/^BACKUP_[A-Z_]+$/D',$e->getMessage()) ? $e->getMessage() : get_class($e);
    fwrite(STDERR, 'DEAL_CUSTOMER_INTAKE_VPS=BLOCKED '.$code.PHP_EOL);
    exit(1);
}
