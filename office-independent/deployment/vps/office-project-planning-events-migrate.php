<?php
declare(strict_types=1);

/**
 * Root-owned, explicit Office-test-only migration for the canonical WBS event ledger.
 * --plan and --verify are read-only. --apply requires an exact active release SHA
 * and an explicit confirmation token. No feature flags or project data are changed.
 */
function planningEventsDeny(string $code): never
{
    fwrite(STDERR, 'PROJECT_PLANNING_EVENTS_VPS=BLOCKED '.$code.PHP_EOL);
    exit(2);
}

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    planningEventsDeny('ROOT_CLI_REQUIRED');
}
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirmation = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || ($mode === '--apply' && $confirmation !== 'CONFIRM-OFFICE-TEST-PLAN-EVENTS')
    || ($mode !== '--apply' && $confirmation !== '')
    || count($argv) !== ($mode === '--apply' ? 4 : 3)) {
    planningEventsDeny('USAGE_PLAN_APPLY_VERIFY_RELEASE_SHA');
}

$trustedScript = '/usr/local/sbin/office-test-project-planning-events-migrate.php';
clearstatcache(true, $trustedScript);
if (realpath(__FILE__) !== $trustedScript || is_link($trustedScript)
    || !is_file($trustedScript) || fileowner($trustedScript) !== 0
    || (fileperms($trustedScript) & 0077) !== 0) {
    planningEventsDeny('ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED');
}

$root = '/srv/brebo/office-test';
$release = realpath($root.'/current');
if (!is_string($release)
    || preg_match('~^/srv/brebo/office-test/releases/([a-f0-9]{40})$~D', $release, $match) !== 1
    || $match[1] !== $expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha')) !== $expectedSha) {
    planningEventsDeny('ACTIVE_RELEASE_IDENTITY_MISMATCH');
}

try {
    $config = '/etc/brebo/office-test-db.env';
    clearstatcache(true, $config);
    if (!is_file($config) || is_link($config) || fileowner($config) !== 0
        || (fileperms($config) & 0077) !== 0) {
        planningEventsDeny('PRIVATE_TEST_DB_CONFIG_REQUIRED');
    }
    $raw = file_get_contents($config);
    if (!is_string($raw)) planningEventsDeny('PRIVATE_TEST_DB_CONFIG_UNREADABLE');
    $env = [];
    foreach (explode("\n", $raw) as $line) {
        if (!preg_match('/^\s*(?:export\s+)?(OFFICE_TEST_DB_[A-Z_]+)=(.*)$/D', $line, $m)) continue;
        $value = trim($m[2]);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'")
            && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        $env[$m[1]] = $value;
    }
    if (($env['OFFICE_TEST_DB_NAME'] ?? '') !== 'brebo_office_test'
        || ($env['OFFICE_TEST_DB_USER'] ?? '') !== 'brebo_office_test'
        || !in_array($env['OFFICE_TEST_DB_HOST'] ?? '', ['localhost','127.0.0.1'], true)
        || !isset($env['OFFICE_TEST_DB_PASSWORD']) || $env['OFFICE_TEST_DB_PASSWORD'] === '') {
        planningEventsDeny('ISOLATED_TEST_DATABASE_REQUIRED');
    }

    $db = new PDO(
        'mysql:host='.$env['OFFICE_TEST_DB_HOST'].';dbname=brebo_office_test;charset=utf8mb4',
        $env['OFFICE_TEST_DB_USER'], $env['OFFICE_TEST_DB_PASSWORD'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES=>false]
    );
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_test') {
        planningEventsDeny('DATABASE_IDENTITY_MISMATCH');
    }

    $schemaPath = $release.'/schema/office-project-planning-events.sql';
    if (!is_file($schemaPath) || is_link($schemaPath)) planningEventsDeny('PINNED_SCHEMA_FILE_MISSING');
    $schema = file_get_contents($schemaPath);
    $expectedBlob = '08d85f78f7c9cacfea961437281243757897d4db';
    if (!is_string($schema)
        || !hash_equals($expectedBlob, sha1('blob '.strlen($schema)."\0".$schema))) {
        planningEventsDeny('PINNED_SCHEMA_BLOB_MISMATCH');
    }
    $ddl = preg_replace('/^--[^\r\n]*$/m', '', $schema);
    if (!is_string($ddl)) planningEventsDeny('SCHEMA_PARSE_FAILED');
    $ddl = trim($ddl);
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS office_project_plan_events\s*\(/D', $ddl)
        || !preg_match('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;\s*$/D', $ddl)
        || substr_count($ddl, 'CREATE TABLE') !== 1) {
        planningEventsDeny('UNREVIEWED_SCHEMA_DDL');
    }
    $checksum = hash('sha256', $schema);
    $migrationId = 'project-planning-events-v1';

    $parent = $db->query(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_activities'
           AND COLUMN_NAME IN ('project_id','id','revision','status')"
    )->fetchColumn();
    if ((int)$parent !== 4) planningEventsDeny('PLANNING_ACTIVITY_SCHEMA_REQUIRED');
    $parentIndex = $db->query(
        "SELECT INDEX_NAME FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_activities'
           AND NON_UNIQUE=0 GROUP BY INDEX_NAME
         HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')='project_id,id'"
    )->fetchColumn();
    if ($parentIndex === false) planningEventsDeny('PLANNING_ACTIVITY_COMPOSITE_KEY_REQUIRED');

    $ledger = $db->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_development_migrations'"
    )->fetchColumn();
    if ((int)$ledger !== 1) planningEventsDeny('MIGRATION_LEDGER_REQUIRED');
    $ledgerColumns = $db->query(
        "SELECT COLUMN_NAME FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_development_migrations'"
    )->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(['migration_id','checksum'], $ledgerColumns) !== []) {
        planningEventsDeny('MIGRATION_LEDGER_SCHEMA_MISMATCH');
    }

    $tableExists = (int)$db->query(
        "SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'"
    )->fetchColumn() === 1;
    $lookup = $db->prepare('SELECT checksum FROM office_development_migrations WHERE migration_id=?');
    $lookup->execute([$migrationId]);
    $registered = $lookup->fetchColumn();

    $verifyTable = static function(PDO $db): void {
        $columns = $db->query(
            "SELECT COLUMN_NAME,DATA_TYPE,COLUMN_TYPE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'
             ORDER BY ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_ASSOC);
        $expected = [
            'id'=>'bigint(20) unsigned','project_id'=>'bigint(20) unsigned',
            'activity_id'=>'bigint(20) unsigned','revision_before'=>'int(10) unsigned',
            'revision_after'=>'int(10) unsigned','actor_user_id'=>'bigint(20) unsigned',
            'event_type'=>'varchar(40)','created_at'=>'timestamp',
        ];
        $actual = [];
        $jsonTypes = [];
        foreach ($columns as $column) {
            $name = (string)$column['COLUMN_NAME'];
            $actual[$name] = strtolower((string)$column['COLUMN_TYPE']);
            if (in_array($name,['before_json','after_json'],true)) {
                $jsonTypes[$name] = strtolower((string)$column['DATA_TYPE']);
            }
        }
        foreach ($expected as $name=>$type) {
            if (($actual[$name]??null) !== $type) planningEventsDeny('EVENT_TABLE_COLUMNS_MISMATCH');
        }
        if (count($columns)!==10 || count($jsonTypes)!==2
            || !in_array($jsonTypes['before_json']??'', ['json','longtext'],true)
            || !in_array($jsonTypes['after_json']??'', ['json','longtext'],true)) {
            planningEventsDeny('EVENT_TABLE_JSON_COLUMNS_MISMATCH');
        }
        // MySQL exposes native JSON; MariaDB implements its JSON alias as
        // LONGTEXT with an automatic JSON_VALID check. Verify the latter too.
        if (($jsonTypes['before_json']??'')==='longtext' || ($jsonTypes['after_json']??'')==='longtext') {
            $create = $db->query('SHOW CREATE TABLE office_project_plan_events')->fetch(PDO::FETCH_NUM);
            $definition = is_array($create) ? (string)($create[1]??'') : '';
            foreach (['before_json','after_json'] as $name) {
                if (!preg_match('/CHECK\\s*\\(\\s*json_valid\\s*\\(\\s*\`?'.preg_quote($name,'/').'\`?\\s*\\)\\s*\\)/i',$definition)) {
                    planningEventsDeny('EVENT_TABLE_JSON_VALIDATION_MISSING');
                }
            }
        }
        $engine = $db->query(
            "SELECT ENGINE FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'"
        )->fetchColumn();
        if ($engine !== 'InnoDB') planningEventsDeny('EVENT_TABLE_ENGINE_MISMATCH');
        $fkRows = $db->query(
            "SELECT COLUMN_NAME,REFERENCED_COLUMN_NAME
             FROM information_schema.KEY_COLUMN_USAGE
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'
               AND CONSTRAINT_NAME='fk_plan_event_activity'
               AND REFERENCED_TABLE_NAME='office_project_plan_activities'
             ORDER BY ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        if ($fkRows !== ['project_id'=>'project_id','activity_id'=>'id']) {
            planningEventsDeny('EVENT_TABLE_FOREIGN_KEY_MISMATCH');
        }
        $uniqueColumns = $db->query(
            "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'
               AND INDEX_NAME='uq_plan_event_revision' AND NON_UNIQUE=0
             GROUP BY INDEX_NAME"
        )->fetchColumn();
        if ($uniqueColumns !== 'project_id,activity_id,revision_after') {
            planningEventsDeny('EVENT_TABLE_UNIQUE_KEY_MISMATCH');
        }
    };

    if ($tableExists && $registered !== false) {
        if (!hash_equals((string)$registered, $checksum)) planningEventsDeny('MIGRATION_CHECKSUM_CHANGED');
        $verifyTable($db);
        echo "PROJECT_PLANNING_EVENTS_SCHEMA=VERIFIED\n";
        echo "PROJECT_PLANNING_EVENTS_MIGRATION=REGISTERED\n";
        exit(0);
    }
    if ($tableExists || $registered !== false) planningEventsDeny('PARTIAL_INSTALL_REQUIRES_MANUAL_REVIEW');

    echo 'OFFICE_TEST_RELEASE='.$expectedSha.PHP_EOL;
    echo 'MIGRATION_ID='.$migrationId.PHP_EOL;
    echo 'SCHEMA_SHA256='.$checksum.PHP_EOL;
    echo "DATABASE=brebo_office_test\n";
    if ($mode === '--plan') {
        echo "PROJECT_PLANNING_EVENTS_PLAN=CREATE_ONE_ADDITIVE_TABLE\n";
        echo "PLAN_ONLY_NO_DATABASE_WRITES=YES\n";
        exit(0);
    }
    if ($mode === '--verify') planningEventsDeny('SCHEMA_NOT_INSTALLED');

    if ((int)$db->query("SELECT GET_LOCK('office_test_project_planning_events_v1',0)")->fetchColumn() !== 1) {
        planningEventsDeny('MIGRATION_LOCK_UNAVAILABLE');
    }
    try {
        clearstatcache(true);
        if (realpath($root.'/current') !== $release) planningEventsDeny('RELEASE_CHANGED_DURING_OPERATION');
        $recheck = $db->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='office_project_plan_events'"
        )->fetchColumn();
        $lookup->execute([$migrationId]);
        if ((int)$recheck !== 0 || $lookup->fetchColumn() !== false) {
            planningEventsDeny('DATABASE_CHANGED_SINCE_PLAN');
        }

        $backupDir = '/var/backups/brebo-office-test';
        if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) planningEventsDeny('BACKUP_DIRECTORY_CREATE_FAILED');
        if (is_link($backupDir) || fileowner($backupDir) !== 0 || (fileperms($backupDir) & 0077) !== 0) {
            planningEventsDeny('BACKUP_DIRECTORY_UNSAFE');
        }
        $dump = is_executable('/usr/bin/mariadb-dump') ? '/usr/bin/mariadb-dump'
            : (is_executable('/usr/bin/mysqldump') ? '/usr/bin/mysqldump' : '');
        if ($dump === '') planningEventsDeny('DATABASE_BACKUP_TOOL_REQUIRED');
        $defaults = tempnam($backupDir, '.project-planning-client-');
        $temporary = tempnam($backupDir, '.project-planning-dump-');
        if (!is_string($defaults) || !is_string($temporary)) planningEventsDeny('BACKUP_TEMPORARY_FILE_FAILED');
        try {
            if (!chmod($defaults, 0600)) planningEventsDeny('BACKUP_CLIENT_PERMISSIONS_FAILED');
            $escaped = static fn(string $value): string => '"'.str_replace(['\\','"',"\n","\r"],['\\\\','\\"','',''],$value).'"';
            $client = "[client]\nuser=".$escaped($env['OFFICE_TEST_DB_USER'])."\npassword=".$escaped($env['OFFICE_TEST_DB_PASSWORD'])."\nhost=".$escaped($env['OFFICE_TEST_DB_HOST'])."\n";
            if (file_put_contents($defaults, $client, LOCK_EX) === false) planningEventsDeny('BACKUP_CLIENT_WRITE_FAILED');
            $process = proc_open(
                [$dump,'--defaults-extra-file='.$defaults,'--single-transaction','--quick','--skip-lock-tables','--no-tablespaces','brebo_office_test'],
                [0=>['pipe','r'],1=>['file',$temporary,'w'],2=>['file','/dev/null','w']],
                $pipes
            );
            if (!is_resource($process)) planningEventsDeny('BACKUP_PROCESS_UNAVAILABLE');
            fclose($pipes[0]);
            $status = proc_close($process);
            clearstatcache(true, $temporary);
            if ($status !== 0 || !is_file($temporary) || filesize($temporary) < 1024) {
                planningEventsDeny('PRE_MIGRATION_BACKUP_FAILED');
            }
            $backupName = 'office-test-project-planning-events-'.gmdate('Ymd-His').'-'.substr($expectedSha,0,12).'.sql';
            $backupPath = $backupDir.'/'.$backupName;
            if (file_exists($backupPath) || !rename($temporary, $backupPath) || !chmod($backupPath,0600)) {
                planningEventsDeny('PRE_MIGRATION_BACKUP_FINALIZE_FAILED');
            }
            echo 'PRE_MIGRATION_BACKUP=CREATED_VERIFIED SHA256='.hash_file('sha256',$backupPath).PHP_EOL;
        } finally {
            @unlink($defaults);
            @unlink($temporary);
        }

        clearstatcache(true);
        if (realpath($root.'/current') !== $release) planningEventsDeny('RELEASE_CHANGED_BEFORE_DDL');
        $db->exec($ddl);
        $verifyTable($db);
        $record = $db->prepare('INSERT INTO office_development_migrations (migration_id,checksum) VALUES (?,?)');
        $record->execute([$migrationId,$checksum]);
        $verifyTable($db);
        echo "PROJECT_PLANNING_EVENTS_SCHEMA=INSTALLED\n";
        echo "FEATURE_FLAGS_CHANGED=NO\n";
        echo "PROJECT_OR_FINANCE_DATA_CHANGED=NO\n";
    } finally {
        $db->query("SELECT RELEASE_LOCK('office_test_project_planning_events_v1')");
    }
} catch (Throwable $error) {
    $code = $error instanceof RuntimeException && preg_match('/^[A-Z][A-Z0-9_]+$/D',$error->getMessage()) === 1
        ? $error->getMessage() : get_class($error);
    fwrite(STDERR, 'PROJECT_PLANNING_EVENTS_VPS=BLOCKED '.$code.PHP_EOL);
    exit(1);
}
