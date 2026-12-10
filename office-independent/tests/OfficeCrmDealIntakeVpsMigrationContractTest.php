<?php
declare(strict_types=1);

// Structural boundary tests only; this deliberately never opens the VPS or applies DDL.
$root=dirname(__DIR__);
$script=file_get_contents($root.'/deployment/vps/deal-intake-migrate.php');
$sql=file_get_contents($root.'/deployment/sql/office-crm-deal-intake.sql');
if (!is_string($script) || !is_string($sql)) throw new RuntimeException('VPS migration sources missing');
foreach ([
    "PHP_SAPI !== 'cli'",'posix_geteuid',"'--plan'","'--apply'","'--verify'","'--enable'",
    'CONFIRM-OFFICE-TEST-DEAL-INTAKE','CONFIRM-OFFICE-TEST-DEAL-INTAKE-ENABLE',
    '/srv/brebo/office-test/current','/.office-source-sha',
    '/usr/local/sbin/office-test-deal-intake-migrate.php','ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED',
    'RELEASE_CHANGED_DURING_OPERATION',
    '/etc/brebo/office-test-db.env','brebo_office_test',
    'ACTIVE_RELEASE_IDENTITY_MISMATCH','PRIVATE_CONFIG_REQUIRED','ISOLATED_DB_REQUIRED',
    'MIGRATION_CHECKSUM_CHANGED','PARTIAL_SCHEMA_MANUAL_REVIEW_REQUIRED',
    'UNREGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED','MISSING_REGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED','REVIEWED_SQL_HASH_MISMATCH',
    '/var/backups/brebo-office-test','--single-transaction','--defaults-extra-file=',
    'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE','BACKUP_FAILED_NO_SCHEMA_WRITES','POST_INSTALL_SCHEMA_UNVERIFIED',
    '/etc/php/8.3/fpm/pool.d/brebo-office-test.conf','php-fpm8.3 -t',
    'systemctl reload php8.3-fpm','FPM_RELOAD_FAILED_ROLLED_BACK',
    'DEAL_INTAKE_AUTHENTICATED_ACCEPTANCE=STILL_REQUIRED',
] as $required) {
    if (!str_contains($script,$required)) throw new RuntimeException('Missing safety gate: '.$required);
}
$hash=hash('sha256',$sql);
if (!str_contains($script,"'".$hash."'")) throw new RuntimeException('Pinned reviewed SQL mismatch');
if (substr_count($sql,';')!==2
    || !str_contains($sql,'CREATE TABLE IF NOT EXISTS office_crm_deal_intake (')
    || !str_contains($sql,'CREATE TABLE IF NOT EXISTS office_crm_deal_intake_events (')
    || str_contains(strtoupper($sql),'DROP TABLE')
    || str_contains(strtoupper($sql),'ALTER TABLE')) {
    throw new RuntimeException('Unexpected DDL');
}
if (strpos($script,"if (\$mode === '--plan')") >= strpos($script,'foreach ($statements as $statement) $db->exec($statement)')) {
    throw new RuntimeException('Planning must precede DDL');
}
if (strpos($script,'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE') >= strpos($script,'foreach ($statements as $statement) $db->exec($statement)')) {
    throw new RuntimeException('Backup must precede DDL');
}
if (strpos($script,'DEAL_INTAKE_SCHEMA_VERIFIED=YES') >= strpos($script,"// --enable:")) {
    throw new RuntimeException('Feature activation must follow schema verification');
}
echo "DEAL_INTAKE_VPS_ACTIVATION_CONTRACT=PASS\n";
