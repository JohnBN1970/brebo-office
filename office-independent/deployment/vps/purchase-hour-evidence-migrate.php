<?php
declare(strict_types=1);

/** Root-only, reviewed Office-test purchase-hour-evidence migration. No flag changes. */
function deny(string $code): never {
    fwrite(STDERR, 'PURCHASE_HOUR_EVIDENCE_VPS=BLOCKED '.$code.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) deny('ROOT_CLI_REQUIRED');
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirm = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirm !== 'CONFIRM-OFFICE-TEST-PURCHASE-HOUR-EVIDENCE')
    || (in_array($mode, ['--plan','--verify'], true) && $confirm !== '')) {
    deny('USAGE_PLAN_APPLY_VERIFY_EXPECTED_RELEASE_SHA');
}

// A root process must never execute a script from the brebo-deploy-writable
// release tree. First install the reviewed Git blob as a root-owned 0700 file.
$trustedScript = '/usr/local/sbin/office-test-purchase-hour-evidence-migrate.php';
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

    // The reviewed class is installed separately, root-owned and non-writable
    // by the deploy account. Never execute PHP from the release tree as root.
    $class='/usr/local/sbin/office-test-purchase-hour-evidence-schema.php';
    $expectedBlob='056661b4a980055764216eb1a01232d6a836b15a';
    if (!is_file($class)||is_link($class)||fileowner($class)!==0||(fileperms($class)&0077)!==0) deny('ROOT_SCHEMA_CLASS_REQUIRED');
    $classBytes=file_get_contents($class);
    if(!is_string($classBytes)||!hash_equals($expectedBlob,sha1('blob '.strlen($classBytes)."\0".$classBytes)))deny('ROOT_SCHEMA_CLASS_HASH_MISMATCH');
    require_once $class;
    $plan=\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::plan($db);
    echo 'PURCHASE_HOUR_EVIDENCE_RELEASE='.$expectedSha.PHP_EOL;
    echo 'PURCHASE_HOUR_EVIDENCE_MIGRATION='.\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::ID.':'.$plan.PHP_EOL;
    echo 'PURCHASE_HOUR_EVIDENCE_SQL_SHA256=' .\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::checksum().PHP_EOL;
    if($mode==='--plan'){echo "PLAN_ONLY_NO_DATABASE_WRITES=YES\n";exit(0);}
    if($mode==='--verify'){
        if($plan!=='VERIFIED')deny('HOUR_EVIDENCE_SCHEMA_NOT_VERIFIED');
        echo "PURCHASE_HOUR_EVIDENCE_SCHEMA=VERIFIED\n";exit(0);
    }
    if($plan==='VERIFIED'){echo "PURCHASE_HOUR_EVIDENCE_SCHEMA=VERIFIED\nFLAGS_NOT_CHANGED=YES\n";exit(0);}
    $backupDir='/var/backups/brebo-office-test';
    if(!is_dir($backupDir)&&!mkdir($backupDir,0700,true))deny('BACKUP_DIRECTORY_CREATE_FAILED');
    if(is_link($backupDir)||fileowner($backupDir)!==0||(fileperms($backupDir)&0077)!==0)deny('BACKUP_DIRECTORY_UNSAFE');
    $lockPath=$backupDir.'/.purchase-hour-evidence-migrate.lock';
    if(is_link($lockPath))deny('LOCK_PATH_UNSAFE');
    $lock=fopen($lockPath,'c');
    if(!$lock||!chmod($lockPath,0600)||fileowner($lockPath)!==0||!flock($lock,LOCK_EX|LOCK_NB))deny('MIGRATION_LOCK_UNAVAILABLE');
    try {
        if(realpath('/srv/brebo/office-test/current')!==$release)throw new RuntimeException('RELEASE_CHANGED_DURING_OPERATION');
        $plan=\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::plan($db);
        if($plan==='PENDING'){
            $backupDir = '/var/backups/brebo-office-test';
            if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) throw new RuntimeException('BACKUP_DIRECTORY_CREATE_FAILED');
            if (is_link($backupDir) || fileowner($backupDir) !== 0
                || (fileperms($backupDir) & 0077) !== 0) throw new RuntimeException('BACKUP_DIRECTORY_UNSAFE');
            $dump = is_executable('/usr/bin/mariadb-dump')?'/usr/bin/mariadb-dump':
                (is_executable('/usr/bin/mysqldump')?'/usr/bin/mysqldump':'');
            if ($dump === '') throw new RuntimeException('MYSQL_DUMP_NOT_AVAILABLE');
            $defaults = tempnam($backupDir, '.purchase-hour-evidence-client-');
            if (!is_string($defaults)) throw new RuntimeException('BACKUP_DEFAULTS_UNAVAILABLE');
            $tmpBackup = tempnam($backupDir, '.purchase-hour-evidence-dump-');
            if (!is_string($tmpBackup)) throw new RuntimeException('BACKUP_TEMP_UNAVAILABLE');
            $esc = static fn(string $v): string=>'"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$v).'"';
            try {
                if(!chmod($defaults,0600))throw new RuntimeException("BACKUP_DEFAULTS_PERMISSION_FAILED");
                if(file_put_contents($defaults, "[client]\nuser=".$esc($env['OFFICE_TEST_DB_USER'])."\npassword=".$esc($env['OFFICE_TEST_DB_PASSWORD'])."\nhost=".$esc($env['OFFICE_TEST_DB_HOST'])."\n", LOCK_EX)===false)throw new RuntimeException("BACKUP_DEFAULTS_WRITE_FAILED");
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
                $name='office-test-purchase-hour-evidence-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
                $backup=$backupDir.'/'.$name;
                if (file_exists($backup) || !rename($tmpBackup, $backup)) throw new RuntimeException('BACKUP_FINALIZE_FAILED');
                chmod($backup,0600);
                $check=gzopen($backup,'rb');
                if ($check===false) throw new RuntimeException('BACKUP_GZIP_UNREADABLE');
                while (!gzeof($check)) { if (gzread($check,65536)===false) throw new RuntimeException('BACKUP_GZIP_FAILED'); }
                gzclose($check);
                if(!is_executable("/usr/bin/gzip"))throw new RuntimeException("BACKUP_GZIP_TOOL_REQUIRED");
                exec("/usr/bin/gzip -t -- ".escapeshellarg($backup)." 2>/dev/null",$ignored,$gzipStatus);
                if($gzipStatus!==0)throw new RuntimeException("BACKUP_GZIP_INTEGRITY_FAILED");
                echo 'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE SHA256='.hash_file('sha256',$backup).PHP_EOL;
            } finally {
                @unlink($defaults);
                @unlink($tmpBackup);
            }
            // The gzip stream and successful dump exit were checked above. No DDL
            // before a private backup, and no flags are written by this command.
            if(realpath('/srv/brebo/office-test/current')!==$release)throw new RuntimeException('RELEASE_CHANGED_DURING_OPERATION');
            \Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::install($db);
        }
        if(\Brebo\Office\Finance\Center\PurchaseHourEvidenceSchema::plan($db)!=='VERIFIED')throw new RuntimeException('HOUR_EVIDENCE_POST_INSTALL_UNVERIFIED');
        echo "PURCHASE_HOUR_EVIDENCE_SCHEMA=VERIFIED\nFLAGS_NOT_CHANGED=YES\n";
    } finally {flock($lock,LOCK_UN);fclose($lock);}
} catch(Throwable $e) {
    // No DB credentials or raw SQL exception detail in command output.
    $code=$e instanceof RuntimeException && preg_match('/^[A-Z][A-Z0-9_]+$/D',$e->getMessage()) ? $e->getMessage() : get_class($e);
    fwrite(STDERR,'PURCHASE_HOUR_EVIDENCE_VPS=BLOCKED '.$code.PHP_EOL);exit(1);
}
