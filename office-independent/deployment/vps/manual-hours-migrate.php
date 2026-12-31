<?php
declare(strict_types=1);

/** Root-only, reviewed Office-test manual hours migration. No flag changes. */
function deny(string $code): never {
    fwrite(STDERR, 'MANUAL_HOURS_VPS=BLOCKED '.$code.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) deny('ROOT_CLI_REQUIRED');
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirm = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirm !== 'CONFIRM-OFFICE-TEST-MANUAL-HOURS')
    || (in_array($mode, ['--plan','--verify'], true) && $confirm !== '')) {
    deny('USAGE_PLAN_APPLY_VERIFY_EXPECTED_RELEASE_SHA');
}

// A root process must never execute a script from the brebo-deploy-writable
// release tree. First install the reviewed Git blob as a root-owned 0700 file.
$trustedDir = '/usr/local/sbin/office-test-manual-hours';
$trustedScript = $trustedDir.'/manual-hours-migrate.php';
if (!is_dir($trustedDir) || is_link($trustedDir) || realpath($trustedDir)!==$trustedDir
    || fileowner($trustedDir)!==0 || (fileperms($trustedDir)&0077)!==0) deny('ROOT_PRIVATE_DIRECTORY_REQUIRED');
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

    $liveInstaller=$release.'/deployment/vps/manual-hours-migrate.php';
    if (!is_file($liveInstaller) || is_link($liveInstaller) || realpath($liveInstaller)!==$liveInstaller
        || !hash_equals(hash_file('sha256',$trustedScript),hash_file('sha256',$liveInstaller))) deny('ACTIVE_INSTALLER_HASH_MISMATCH');

    // All three immutable class files are reviewed and copied into the same
    // root-private directory. Never require PHP from deploy-writable releases.
    $reviewed=[
        'OfficeManualHoursMigration.php'=>'65269e88ef58d6b90cb8ef74179b498abaa88c1e',
        'OfficeManualHoursSchema.php'=>'71cfd6b9d732007da6ac7d281ab0b926fffeda0b',
        'OfficeManualHoursDecisionSchema.php'=>'ddc09beca8f69ba322c921428dcca8d1e106eeff',
    ];
    foreach ($reviewed as $name=>$expectedBlob) {
        $class=$trustedDir.'/'.$name;
        $live=$release.'/src/Inzet/'.$name;
        if(!is_file($class)||is_link($class)||realpath($class)!==$class||fileowner($class)!==0||(fileperms($class)&0077)!==0) deny('ROOT_SCHEMA_CLASS_REQUIRED');
        if(!is_file($live)||is_link($live)||realpath($live)!==$live) deny('ACTIVE_SCHEMA_CLASS_REQUIRED');
        foreach ([$class,$live] as $path) {
            $bytes=file_get_contents($path);
            if(!is_string($bytes)||!hash_equals($expectedBlob,sha1('blob '.strlen($bytes)."\0".$bytes))) deny('REVIEWED_SCHEMA_CLASS_HASH_MISMATCH');
        }
    }
    require_once $trustedDir.'/OfficeManualHoursMigration.php';
    $plan=\Brebo\Office\Inzet\OfficeManualHoursMigration::plan($db);
    echo 'MANUAL_HOURS_RELEASE='.$expectedSha.PHP_EOL;
    echo 'MANUAL_HOURS_MIGRATION='.\Brebo\Office\Inzet\OfficeManualHoursMigration::ID.':'.$plan.PHP_EOL;
    if($mode==='--plan'){echo "PLAN_ONLY_NO_DATABASE_WRITES=YES\n";exit(0);}
    if($mode==='--verify'){
        if($plan!=='VERIFIED')deny('MANUAL_HOURS_SCHEMA_NOT_VERIFIED');
        echo "MANUAL_HOURS_SCHEMA=VERIFIED\n";exit(0);
    }
    if($plan==='VERIFIED'){echo "MANUAL_HOURS_SCHEMA=VERIFIED\nFLAGS_NOT_CHANGED=YES\n";exit(0);}
    $backupDir='/var/backups/brebo-office-test';
    if(!is_dir($backupDir)&&!mkdir($backupDir,0700,true))deny('BACKUP_DIRECTORY_CREATE_FAILED');
    if(is_link($backupDir)||fileowner($backupDir)!==0||(fileperms($backupDir)&0077)!==0)deny('BACKUP_DIRECTORY_UNSAFE');
    $lockPath=$backupDir.'/.manual-hours-migrate.lock';
    if(is_link($lockPath))deny('LOCK_PATH_UNSAFE');
    $lock=fopen($lockPath,'c');
    if(!$lock||!chmod($lockPath,0600)||fileowner($lockPath)!==0||!flock($lock,LOCK_EX|LOCK_NB))deny('MIGRATION_LOCK_UNAVAILABLE');
    try {
        if(realpath('/srv/brebo/office-test/current')!==$release)throw new RuntimeException('RELEASE_CHANGED_DURING_OPERATION');
        $plan=\Brebo\Office\Inzet\OfficeManualHoursMigration::plan($db);
        if($plan==='PENDING'){
            $backupDir = '/var/backups/brebo-office-test';
            if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) throw new RuntimeException('BACKUP_DIRECTORY_CREATE_FAILED');
            if (is_link($backupDir) || fileowner($backupDir) !== 0
                || (fileperms($backupDir) & 0077) !== 0) throw new RuntimeException('BACKUP_DIRECTORY_UNSAFE');
            $dump = is_executable('/usr/bin/mariadb-dump')?'/usr/bin/mariadb-dump':
                (is_executable('/usr/bin/mysqldump')?'/usr/bin/mysqldump':'');
            if ($dump === '') throw new RuntimeException('MYSQL_DUMP_NOT_AVAILABLE');
            $defaults = tempnam($backupDir, '.manual-hours-client-');
            if (!is_string($defaults)) throw new RuntimeException('BACKUP_DEFAULTS_UNAVAILABLE');
            $tmpBackup = tempnam($backupDir, '.manual-hours-dump-');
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
                $name='office-test-manual-hours-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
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
            \Brebo\Office\Inzet\OfficeManualHoursMigration::install($db);
        }
        if(\Brebo\Office\Inzet\OfficeManualHoursMigration::plan($db)!=='VERIFIED')throw new RuntimeException('MANUAL_HOURS_POST_INSTALL_UNVERIFIED');
        echo "MANUAL_HOURS_SCHEMA=VERIFIED\nFLAGS_NOT_CHANGED=YES\n";
    } finally {flock($lock,LOCK_UN);fclose($lock);}
} catch(Throwable $e) {
    // No DB credentials or raw SQL exception detail in command output.
    $code=$e instanceof RuntimeException && preg_match('/^[A-Z][A-Z0-9_]+$/D',$e->getMessage()) ? $e->getMessage() : get_class($e);
    fwrite(STDERR,'MANUAL_HOURS_VPS=BLOCKED '.$code.PHP_EOL);exit(1);
}
