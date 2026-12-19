<?php
declare(strict_types=1);

/**
 * Explicit, reviewed and root-only additive Calc schema activation on Office-test.
 * Install a verified Git blob as /usr/local/sbin/office-test-calc-migrate.php
 * owned by root (0700). --plan and --verify never write anything.
 * --apply creates and verifies a private database backup before the first DDL.
 * This is NOT a second deployment pipeline and never changes FPM flags.
 */
function calcVpsBlock(string $reason): never
{
    fwrite(STDERR, 'CALC_VPS=BLOCKED '.$reason.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    calcVpsBlock('ROOT_CLI_REQUIRED');
}
$requestedMode = $argv[1] ?? '';
$externalOnly = in_array($requestedMode,['--plan-external','--apply-external','--verify-external'],true);
$orderedTailOnly = in_array($requestedMode,['--plan-ordered-tail','--apply-ordered-tail','--verify-ordered-tail'],true);
$mode = $externalOnly ? substr($requestedMode,0,-9) : ($orderedTailOnly ? substr($requestedMode,0,-13) : $requestedMode);
$requiredConfirmation = $externalOnly ? 'CONFIRM-OFFICE-TEST-CALC-EXTERNAL' : ($orderedTailOnly ? 'CONFIRM-OFFICE-TEST-CALC-ORDERED-TAIL' : 'CONFIRM-OFFICE-TEST-CALC');
$expectedSha = $argv[2] ?? '';
$confirmation = $argv[3] ?? '';
if (!in_array($mode, ['--plan', '--apply', '--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirmation !== $requiredConfirmation)
    || ($mode !== '--apply' && $confirmation !== '')
    || count($argv) !== ($mode === '--apply' ? 4 : 3)) {
    calcVpsBlock('USAGE_PLAN_VERIFY_APPLY_SHA');
}
$trustedScript = '/usr/local/sbin/office-test-calc-migrate.php';
clearstatcache(true, $trustedScript);
if (realpath(__FILE__) !== $trustedScript || is_link($trustedScript)
    || !is_file($trustedScript) || fileowner($trustedScript) !== 0
    || (fileperms($trustedScript) & 0077) !== 0) {
    calcVpsBlock('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}
umask(0077);
$base = '/srv/brebo/office-test';
$release = realpath($base.'/current');
if (!is_string($release)
    || preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D', $release, $match) !== 1
    || $match[1] !== $expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha')) !== $expectedSha) {
    calcVpsBlock('ACTIVE_TEST_RELEASE_REQUIRED');
}

try {
    // Never execute the deploy-account-owned plan class as root. Verify its
    // reviewed Git blob and require only a root-owned ephemeral private copy.
    $planFile = $release.'/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';
    if (!is_file($planFile) || is_link($planFile)) calcVpsBlock('SCHEMA_PLAN_SOURCE_MISSING');
    $planBytes = file_get_contents($planFile);
    $planGitBlob = '4c9702e9371d00a15146d3db8b50e474881afd2d';
    if (!is_string($planBytes)
        || !hash_equals($planGitBlob, sha1('blob '.strlen($planBytes)."\0".$planBytes))) {
        calcVpsBlock('REVIEWED_SCHEMA_PLAN_BLOB_CHANGED');
    }
    $temporary = tempnam('/run', '.calc-reviewed-plan-');
    if (!is_string($temporary) || dirname($temporary) !== '/run') calcVpsBlock('PRIVATE_SOURCE_COPY_FAILED');
    try {
        chmod($temporary, 0600);
        if (file_put_contents($temporary, $planBytes, LOCK_EX) !== strlen($planBytes)) {
            calcVpsBlock('PRIVATE_SOURCE_COPY_INCOMPLETE');
        }
        require $temporary;
    } finally {
        @unlink($temporary);
    }

    $config = '/etc/brebo/office-test-db.env';
    clearstatcache(true, $config);
    if (!is_file($config) || is_link($config) || fileowner($config) !== 0
        || (fileperms($config) & 0077) !== 0) {
        calcVpsBlock('ROOT_PRIVATE_TEST_DATABASE_CONFIG_REQUIRED');
    }
    $raw = file_get_contents($config);
    if (!is_string($raw)) calcVpsBlock('PRIVATE_CONFIG_UNREADABLE');
    $env = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $match)) continue;
        $value = trim($match[2]);
        if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'")
            && substr($value, -1) === $value[0]) $value = substr($value, 1, -1);
        $env[$match[1]] = $value;
    }
    if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
        || ($env['OFFICE_TEST_DB_USER'] ?? '') !== 'brebo_office_test'
        || !in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost','127.0.0.1'], true)
        || ($env['OFFICE_TEST_DB_PASSWORD'] ?? '') === '') {
        calcVpsBlock('ISOLATED_TEST_DATABASE_IDENTITY_REQUIRED');
    }
    $db = new PDO(
        'mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]
    );
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        calcVpsBlock('CONNECTED_DATABASE_IDENTITY_MISMATCH');
    }

    $poolPath='/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
    clearstatcache(true, $poolPath);
    if (!is_file($poolPath) || is_link($poolPath) || fileowner($poolPath) !== 0
        || (fileperms($poolPath) & 0022) !== 0) calcVpsBlock('ROOT_FPM_POOL_REQUIRED');
    $pool=file_get_contents($poolPath);
    if (!is_string($pool) || preg_match('/^\[brebo-office-test\]\s*$/m',$pool) !== 1
        || preg_match_all('/^\[[^\]]+\]/m',$pool) !== 1) calcVpsBlock('ISOLATED_FPM_POOL_REQUIRED');
    $flags=OfficeCalcWorkbenchSchemaPlan::flags($pool);
    $features=['commercial','structure','ai_proposals','commercial_method','print_profiles','unit_catalog','price_sources'];
    $flagMap=[
        'commercial'=>['OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED'],
        'structure'=>['OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED','OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED'],
        'ai_proposals'=>['OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED'],
        'commercial_method'=>['OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED'],
        'print_profiles'=>['OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED'],
        'unit_catalog'=>['OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED'],
        'price_sources'=>[],
    ];
    if($externalOnly){
        // Narrow repair for #2616: never apply unrelated Calc migrations in this mode.
        $features=['external_labor','external_history'];
        $flagMap=['external_labor'=>['OFFICE_CALC_LABOR_SCHEMA_VERIFIED'],
            'external_history'=>['OFFICE_CALC_EXTERNAL_HISTORY_SCHEMA_VERIFIED']];
    }
    if($orderedTailOnly){
        $features=['ordered_tail'];
        $flagMap=['ordered_tail'=>['OFFICE_CALC_ORDERED_TAIL_SCHEMA_VERIFIED']];
    }
    $states=OfficeCalcWorkbenchSchemaPlan::plan($db,$release,$features);
    foreach ($features as $feature) {
        $state=$states[$feature];
        if (!in_array($state['status'],['READY','PENDING','REGISTER_EXISTING'],true)) {
            calcVpsBlock('UNREVIEWED_OR_PARTIAL_SCHEMA_'.$feature);
        }
        if ($state['status']==='READY' && !$state['registered']) calcVpsBlock('LEDGER_STATE_INVALID_'.$feature);
        foreach ($flagMap[$feature] as $flag) {
            if ($flags[$flag]==='enabled' && $state['status']!=='READY') {
                calcVpsBlock('PREMATURE_FPM_FLAG_'.$flag);
            }
        }
        // Never print credentials, raw rows or SQL. Registry identity and
        // checksums were verified by the shared reviewed schema-plan class.
        echo 'CALC_MIGRATION_'.$feature.'='.$state['migration_id'].':'.$state['status'].PHP_EOL;
        echo 'CALC_SOURCE_SHA256_'.$feature.'='.$state['checksum'].PHP_EOL;
    }
    foreach ($flagMap as $featureFlags) {
        foreach ($featureFlags as $flag) {
            echo 'CALC_FLAG_'.$flag.'='.$flags[$flag].PHP_EOL;
        }
    }
    echo 'CALC_RELEASE='.$expectedSha.PHP_EOL;
    echo "CALC_DATABASE=brebo_office_test\n";
    if ($mode==='--plan') {
        echo "CALC_PLAN=PASS NO_WRITES=YES\n";
        exit(0);
    }
    if ($mode==='--verify') {
        foreach ($features as $feature) {
            if ($states[$feature]['status']!=='READY' || !$states[$feature]['registered']) {
                calcVpsBlock('SCHEMA_NOT_REGISTERED_'.$feature);
            }
        }
        echo "CALC_SCHEMA=VERIFIED\nCALC_FPM_FLAGS=NOT_CHANGED_BY_SCHEMA_INSTALLER\n";
        if($externalOnly)echo "CALC_EXTERNAL_SCHEMA=VERIFIED\n";
        echo "CALC_AUTHENTICATED_WRITE_ACCEPTANCE=STILL_REQUIRED\n";
        exit(0);
    }
    $needed=false;
    foreach ($features as $feature) {
        if ($states[$feature]['status']!=='READY') $needed=true;
    }
    if (!$needed) {
        echo "CALC_SCHEMA=ALREADY_INSTALLED_AND_REGISTERED\n";
        exit(0);
    }

    // Keep the exclusive migration lock inside the private root-only backup
    // directory, never in the potentially shared /run/lock namespace.
    $backupDir='/var/backups/brebo-office-test';
    if (!is_dir($backupDir) && !mkdir($backupDir,0700,true)) calcVpsBlock('BACKUP_DIRECTORY_CREATE_FAILED');
    if (is_link($backupDir) || fileowner($backupDir)!==0 || (fileperms($backupDir)&0077)!==0) {
        calcVpsBlock('BACKUP_DIRECTORY_UNSAFE');
    }
    $lockPath=$backupDir.'/.calc-migration.lock';
    if (is_link($lockPath)) calcVpsBlock('MIGRATION_LOCK_UNSAFE');
    $lock=fopen($lockPath,'c');
    if ($lock===false || !flock($lock,LOCK_EX|LOCK_NB)
        || is_link($lockPath) || fileowner($lockPath)!==0 || (fileperms($lockPath)&0077)!==0) {
        calcVpsBlock('MIGRATION_LOCK_UNAVAILABLE');
    }
    if (realpath($base.'/current')!==$release) calcVpsBlock('RELEASE_CHANGED');

    // Take and verify a full, private database dump before ANY schema DDL.
    // The existing test DB identity and migration registry are checked first.
    $dump=is_executable('/usr/bin/mariadb-dump')?'/usr/bin/mariadb-dump':
        (is_executable('/usr/bin/mysqldump')?'/usr/bin/mysqldump':'');
    if ($dump==='') calcVpsBlock('MYSQL_DUMP_UNAVAILABLE');
    $defaults=tempnam($backupDir,'.calc-client-');
    $partial=tempnam($backupDir,'.calc-backup-');
    if (!is_string($defaults) || !is_string($partial)) calcVpsBlock('BACKUP_TEMPORARY_FILE_FAILED');
    try {
        chmod($defaults,0600); chmod($partial,0600);
        $quoted=static fn(string $v): string=>'"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$v).'"';
        $settings="[client]\nuser=".$quoted($env['OFFICE_TEST_DB_USER'])
            ."\npassword=".$quoted($env['OFFICE_TEST_DB_PASSWORD'])
            ."\nhost=".$quoted($env['OFFICE_TEST_DB_HOST'])."\n";
        if (file_put_contents($defaults,$settings,LOCK_EX)!==strlen($settings)) calcVpsBlock('BACKUP_AUTH_FILE_FAILED');
        $command=[$dump,'--defaults-extra-file='.$defaults,'--single-transaction','--quick',
            '--skip-lock-tables','--no-tablespaces','--skip-add-drop-database','brebo_office_test'];
        $pipes=[];
        $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','w']],$pipes);
        if (!is_resource($process)) calcVpsBlock('BACKUP_PROCESS_UNAVAILABLE');
        fclose($pipes[0]);
        $gzip=gzopen($partial,'wb9');
        if ($gzip===false) calcVpsBlock('BACKUP_ARCHIVE_OPEN_FAILED');
        $bytes=0;$complete=true;
        while (!feof($pipes[1])) {
            $chunk=fread($pipes[1],65536);
            if ($chunk===false) {$complete=false;break;}
            if ($chunk==='') {usleep(1000);continue;}
            $bytes+=strlen($chunk);
            if (gzwrite($gzip,$chunk)!==strlen($chunk)) {$complete=false;break;}
        }
        fclose($pipes[1]);gzclose($gzip);
        $exit=proc_close($process);
        clearstatcache(true,$partial);
        if (!$complete || $exit!==0 || $bytes<1024 || filesize($partial)<128) {
            calcVpsBlock('BACKUP_FAILED_NO_SCHEMA_WRITES');
        }
        $backup=$backupDir.'/office-test-pre-calc-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql.gz';
        if (file_exists($backup) || !rename($partial,$backup)) calcVpsBlock('BACKUP_FINALIZE_FAILED');
        chmod($backup,0600);
        $gz=gzopen($backup,'rb');
        if ($gz===false) calcVpsBlock('BACKUP_VERIFY_OPEN_FAILED');
        $valid=true;
        while (!gzeof($gz)) {
            if (gzread($gz,65536)===false) {$valid=false;break;}
        }
        gzclose($gz);
        if (!$valid) calcVpsBlock('BACKUP_GZIP_INTEGRITY_FAILED');
        echo 'CALC_BACKUP=PRIVATE_GZIP_VERIFIED SHA256='.hash_file('sha256',$backup).PHP_EOL;
        echo "CALC_BACKUP_RESTORE=NOT_TESTED\n";
    } finally {
        @unlink($defaults);
        @unlink($partial);
    }

    if (realpath($base.'/current')!==$release) calcVpsBlock('RELEASE_CHANGED_AFTER_BACKUP');
    $verify=OfficeCalcWorkbenchSchemaPlan::plan($db,$release,$features);
    foreach ($features as $feature) {
        if ($verify[$feature]['status']!==$states[$feature]['status']
            || $verify[$feature]['checksum']!==$states[$feature]['checksum']) {
            calcVpsBlock('SCHEMA_CHANGED_DURING_BACKUP_'.$feature);
        }
    }
    foreach ($features as $feature) {
        $state=OfficeCalcWorkbenchSchemaPlan::plan($db,$release,[$feature])[$feature];
        if (!in_array($state['status'],['READY','PENDING','REGISTER_EXISTING'],true)) {
            calcVpsBlock('SCHEMA_DRIFT_DURING_APPLY_'.$feature);
        }
        if ($state['status']!=='READY') {
            if ($state['status']==='PENDING') {
                // SQL was already checked against the exact reviewed SHA256
                // source allowlist. No arbitrary SQL input is accepted.
                $source=OfficeCalcWorkbenchSchemaPlan::source($release,$feature);
                foreach ($source['statements'] as $statement) $db->exec($statement);
            }
            OfficeCalcWorkbenchSchemaPlan::verify($db,$feature);
            $record=$db->prepare('INSERT IGNORE INTO office_development_migrations(migration_id,checksum) VALUES(?,?)');
            $record->execute([$state['migration_id'],$state['checksum']]);
        }
        $after=OfficeCalcWorkbenchSchemaPlan::plan($db,$release,[$feature])[$feature];
        if ($after['status']!=='READY' || !$after['registered']) calcVpsBlock('POST_INSTALL_VERIFY_'.$feature);
        echo 'CALC_MIGRATION_VERIFIED='.$feature.PHP_EOL;
    }
    echo "CALC_SCHEMA=INSTALLED_AND_REGISTERED\nCALC_FPM_FLAGS=UNCHANGED\n";
    if($externalOnly)echo "CALC_EXTERNAL_SCHEMA=INSTALLED_AND_REGISTERED\n";
    echo "CALC_AUTHENTICATED_WRITE_ACCEPTANCE=STILL_REQUIRED\n";
} catch (Throwable $e) {
    // Never print raw PDO exception text (it may contain DSNs, SQL or values).
    fwrite(STDERR,'CALC_VPS=BLOCKED '.get_class($e).PHP_EOL);
    exit(1);
}
