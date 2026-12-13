<?php
declare(strict_types=1);

/**
 * Office-test-only, explicitly authorized Innovation ideas schema installation.
 * No HTTP execution, no production database, no changes to CRM business rows.
 * --plan and --verify are read-only; --apply makes a private verified backup
 * before exactly two additive CREATE TABLE statements.
 * --enable is a separately confirmed, reversible PHP-FPM flag change.
 */
function deny(string $code): never {
    fwrite(STDERR, 'INNOVATION_IDEA_VPS=BLOCKED '.$code.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) deny('ROOT_CLI_REQUIRED');
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirm = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify','--enable'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirm !== 'CONFIRM-OFFICE-TEST-INNOVATION-IDEAS')
    || ($mode === '--enable' && $confirm !== 'CONFIRM-OFFICE-TEST-INNOVATION-IDEAS-ENABLE')
    || (in_array($mode, ['--plan','--verify'], true) && $confirm !== '')) {
    deny('USAGE_PLAN_APPLY_VERIFY_ENABLE_EXPECTED_RELEASE_SHA');
}

// A root process must never execute a script from the brebo-deploy-writable
// release tree. First install the reviewed Git blob as a root-owned 0700 file.
$trustedScript = '/usr/local/sbin/office-test-innovation-ideas-migrate.php';
clearstatcache(true, $trustedScript);
if (realpath(__FILE__) !== $trustedScript || is_link($trustedScript)
    || fileowner($trustedScript) !== 0 || (fileperms($trustedScript) & 0077) !== 0) {
    deny('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}
$release = realpath('/srv/brebo/office-test/current');
$active = $release;
if (!is_string($release) || $release !== $active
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
    $sqlFile = $release.'/deployment/sql/office-crm-innovation-ideas.sql';
    $reviewedHash = '5d48355f93b4f9b260ac932918551128e2afeb74eecc3129dac47e3054736ddb';
    if (!is_file($sqlFile) || is_link($sqlFile)
        || !hash_equals($reviewedHash, (string)hash_file('sha256', $sqlFile))) deny('REVIEWED_SQL_HASH_MISMATCH');
    $sql = file_get_contents($sqlFile);
    if (!is_string($sql) || substr_count($sql, ';') !== 2) deny('UNREVIEWED_SQL');
    $statements = array_values(array_filter(array_map('trim', explode(';', $sql))));
    $tables = ['office_crm_innovation_idea','office_crm_innovation_idea_events'];
    if (count($statements) !== 2) deny('SCHEMA_STATEMENT_COUNT');
    foreach ($tables as $i=>$table) {
        if (!str_starts_with($statements[$i], 'CREATE TABLE IF NOT EXISTS '.$table.' (')
            || !str_ends_with($statements[$i], ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4')) deny('UNREVIEWED_TABLE_'.$table);
    }

    $ledger = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='office_development_migrations' AND COLUMN_NAME IN ('migration_id','checksum')")->fetchColumn();
    if ((int)$ledger !== 2) deny('MIGRATION_LEDGER_REQUIRED');
    $migrationId = 'crm-innovation-ideas-v1';
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$migrationId]); $previous = $lookup->fetchColumn();
    if ($previous !== false && !hash_equals((string)$previous, hash('sha256', $sql))) deny('MIGRATION_CHECKSUM_CHANGED');

    $existing = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME IN ('office_crm_innovation_idea','office_crm_innovation_idea_events')")->fetchAll(PDO::FETCH_COLUMN);
    if (count($existing) === 1) deny('PARTIAL_SCHEMA_MANUAL_REVIEW_REQUIRED');
    if ($existing === [] && $previous !== false) deny('MISSING_REGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED');
    if ($existing !== [] && $previous === false) deny('UNREGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED');
    if ($existing !== [] && $previous === false) deny('UNREGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED');

    $verify = static function(PDO $db): bool {
        $columns = $db->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION");
        foreach ([
            'office_innovation_ideas'=>['id','idea_uuid','created_by_operator_id','category','title','problem',
                'proposal','expected_benefit','status','priority','assessment','decision_reason','revision','created_at','updated_at'],
            'office_innovation_idea_events'=>['id','event_uuid','idea_id','revision','action','from_status','to_status',
                'assessment','reason','priority','operator_id','created_at'],
        ] as $table=>$names) {
            $columns->execute([$table]);
            if ($columns->fetchAll(PDO::FETCH_COLUMN)!==$names) return false;
            $engine=$db->prepare("SELECT ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
            $engine->execute([$table]);
            if ($engine->fetchColumn()!=='InnoDB') return false;
        }
        foreach ([
            'office_innovation_ideas'=>['uq_innovation_idea_uuid'=>['idea_uuid']],
            'office_innovation_idea_events'=>[
                'uq_innovation_event_uuid'=>['event_uuid'],
                'uq_innovation_idea_revision'=>['idea_id','revision'],
            ],
        ] as $table=>$indexes) {
            foreach ($indexes as $index=>$expected) {
                $q=$db->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
                    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=? AND NON_UNIQUE=0
                    ORDER BY SEQ_IN_INDEX");
                $q->execute([$table,$index]);
                if ($q->fetchAll(PDO::FETCH_COLUMN)!==$expected) return false;
            }
        }
        $fk=$db->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_innovation_idea_events'
              AND COLUMN_NAME='idea_id' AND REFERENCED_TABLE_NAME='office_innovation_ideas'
              AND REFERENCED_COLUMN_NAME='id'")->fetchColumn();
        return (int)$fk===1;
    };
    echo 'INNOVATION_IDEA_RELEASE='.$expectedSha.PHP_EOL;
    echo 'INNOVATION_IDEA_DATABASE=brebo_office_test'.PHP_EOL;
    foreach ($tables as $table) echo 'SCHEMA_TABLE='.$table.' '.(in_array($table,$existing,true)?'PRESENT':'MISSING').PHP_EOL;
    echo 'SCHEMA_SHA256='.$reviewedHash.PHP_EOL;
    if ($mode === '--plan') {
        echo 'INNOVATION_IDEA_SCHEMA='.($existing === []?'PENDING':($verify($db)?'VERIFIED':'MISMATCH')).PHP_EOL;
        echo "PLAN_ONLY_NO_WRITES=YES\n";
        exit($existing === [] || $verify($db) ? 0 : 2);
    }
    if ($mode === '--verify' || $mode === '--enable') {
        if (count($existing) !== 2 || !$verify($db) || $previous === false) deny('INSTALLED_SCHEMA_NOT_VERIFIED');
        echo "INNOVATION_IDEA_SCHEMA_VERIFIED=YES\n";
        if ($mode === '--verify') exit(0);
    }
    if ($mode === '--apply') {
        if (realpath('/srv/brebo/office-test/current') !== $release) deny('RELEASE_CHANGED_DURING_OPERATION');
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
            $defaults = tempnam($backupDir, '.innovation-ideas-client-');
            if (!is_string($defaults)) deny('BACKUP_DEFAULTS_UNAVAILABLE');
            $tmpBackup = tempnam($backupDir, '.innovation-ideas-dump-');
            if (!is_string($tmpBackup)) deny('BACKUP_TEMP_UNAVAILABLE');
            $esc = static fn(string $v): string=>'"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$v).'"';
            try {
                chmod($defaults, 0600);
                file_put_contents($defaults, "[client]\nuser=".$esc($env['OFFICE_TEST_DB_USER'])."\npassword=".$esc($env['OFFICE_TEST_DB_PASSWORD'])."\nhost=".$esc($env['OFFICE_TEST_DB_HOST'])."\n", LOCK_EX);
                $command = [$dump, '--defaults-extra-file='.$defaults,
                    '--single-transaction','--quick','--skip-lock-tables','--no-tablespaces',
                    'brebo_office_test'];
                $pipes=[];
                $process=proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']], $pipes);
                if (!is_resource($process)) deny('BACKUP_PROCESS_UNAVAILABLE');
                fclose($pipes[0]);
                $gz=gzopen($tmpBackup, 'wb9');
                if ($gz===false) deny('BACKUP_ARCHIVE_OPEN_FAILED');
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
                if (!$complete || $status !== 0 || $bytes < 1024 || filesize($tmpBackup) < 128) deny('BACKUP_FAILED_NO_SCHEMA_WRITES');
                $name='office-test-innovation-ideas-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
                $backup=$backupDir.'/'.$name;
                if (file_exists($backup) || !rename($tmpBackup, $backup)) deny('BACKUP_FINALIZE_FAILED');
                chmod($backup,0600);
                $check=gzopen($backup,'rb');
                if ($check===false) deny('BACKUP_GZIP_UNREADABLE');
                while (!gzeof($check)) { if (gzread($check,65536)===false) deny('BACKUP_GZIP_FAILED'); }
                gzclose($check);
                echo 'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE SHA256='.hash_file('sha256',$backup).PHP_EOL;
            } finally {
                @unlink($defaults);
                @unlink($tmpBackup);
            }
        }
        foreach ($statements as $statement) $db->exec($statement);
        if (!$verify($db)) deny('POST_INSTALL_SCHEMA_UNVERIFIED');
        $record=$db->prepare('INSERT IGNORE INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
        $record->execute([$migrationId,hash('sha256',$sql)]);
        echo "INNOVATION_IDEA_SCHEMA=INSTALLED_VERIFIED\n";
        echo "INNOVATION_IDEA_FLAG=NOT_CHANGED\n";
        exit(0);
    }
    // --enable: the same privileged, reversible FPM configuration boundary.
    if (realpath('/srv/brebo/office-test/current') !== $release) deny('RELEASE_CHANGED_DURING_OPERATION');
    $pool='/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
    clearstatcache(true,$pool);
    if (!is_file($pool) || is_link($pool) || fileowner($pool)!==0
        || (fileperms($pool)&0022)!==0) deny('FPM_POOL_UNTRUSTED');
    $previousPool=file_get_contents($pool);
    if (!is_string($previousPool) || substr_count($previousPool,'[brebo-office-test]')!==1) deny('FPM_POOL_IDENTITY');
    $flag='env[OFFICE_CRM_INNOVATION_IDEA_SCHEMA_VERIFIED] = enabled';
    if (preg_match('/^env\[OFFICE_CRM_INNOVATION_IDEA_SCHEMA_VERIFIED\]\s*=/m', $previousPool)) {
        if (!str_contains($previousPool,$flag)) deny('CONFLICTING_FPM_FLAG');
        echo "INNOVATION_IDEA_FPM_FLAG=ALREADY_ENABLED\n";
        exit(0);
    }
    $newPool=preg_replace('/^clear_env\s*=\s*yes\s*$/m', '$0'."\n".$flag, $previousPool, 1, $changes);
    if ($changes!==1 || !is_string($newPool)) deny('FPM_INSERTION_POINT_MISSING');
    $temp=tempnam(dirname($pool),'.office-innovation-ideas-');
    $rollback=tempnam(dirname($pool),'.office-innovation-ideas-rollback-');
    if (!is_string($temp) || !is_string($rollback)) deny('FPM_TEMP_UNAVAILABLE');
    try {
        if (file_put_contents($temp,$newPool,LOCK_EX)===false
            || file_put_contents($rollback,$previousPool,LOCK_EX)===false) deny('FPM_WRITE_FAILED');
        chmod($temp,0600); chown($temp,0); chgrp($temp,0);
        chmod($rollback,0600); chown($rollback,0); chgrp($rollback,0);
        if (!rename($temp,$pool)) deny('FPM_SWAP_FAILED');
        exec('/usr/sbin/php-fpm8.3 -t -y /etc/php/8.3/fpm/php-fpm.conf -c /etc/php/8.3/fpm 2>/dev/null',$out,$check);
        if ($check!==0) {
            if (!rename($rollback,$pool)) deny('FPM_CONFIG_INVALID_RESTORE_FAILED');
            deny('FPM_CONFIG_INVALID_ROLLED_BACK');
        }
        exec('/usr/bin/systemctl reload php8.3-fpm 2>/dev/null',$out,$reload);
        if ($reload!==0) {
            if (!rename($rollback,$pool)) deny('FPM_RELOAD_FAILED_RESTORE_FAILED');
            exec('/usr/bin/systemctl reload php8.3-fpm 2>/dev/null');
            deny('FPM_RELOAD_FAILED_ROLLED_BACK');
        }
        echo "INNOVATION_IDEA_FPM_FLAG=ENABLED\n";
        echo "INNOVATION_IDEA_AUTHENTICATED_ACCEPTANCE=STILL_REQUIRED\n";
    } finally { @unlink($temp); @unlink($rollback); }
} catch (Throwable $e) {
    fwrite(STDERR, 'INNOVATION_IDEA_VPS=BLOCKED '.get_class($e).' '.$e->getMessage().PHP_EOL);
    exit(1);
}
