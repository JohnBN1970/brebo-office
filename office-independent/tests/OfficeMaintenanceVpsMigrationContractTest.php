<?php
declare(strict_types=1);

// Structural checks only: no VPS, root execution, credentials, or live writes.
$script = file_get_contents(__DIR__.'/../deployment/vps/maintenance-migrate.php');
$schema = file_get_contents(__DIR__.'/../src/Maintenance/OfficeMaintenanceSchema.php');
if (!is_string($script) || !is_string($schema)) throw new RuntimeException('MJOP migration missing');
$hash = sha1('blob '.strlen($schema)."\0".$schema);
if (!str_contains($script, "'".$hash."'")) throw new RuntimeException('Review-pinned schema blob is stale');
foreach ([
    "PHP_SAPI !== 'cli'",'posix_geteuid',"'--plan'","'--apply'","'--verify'",
    'CONFIRM-OFFICE-TEST-MAINTENANCE',
    '/usr/local/sbin/office-test-maintenance-migrate.php',
    'ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED',
    '/srv/brebo/office-test/current','/.office-source-sha',
    'REVIEWED_MAINTENANCE_SCHEMA_BLOB_MISMATCH',
    '/etc/brebo/office-test-db.env','brebo_office_test',
    'BUILDING_PARENT_KEY_UNVERIFIED',
    'PARTIAL_MAINTENANCE_SCHEMA_MANUAL_REVIEW_REQUIRED',
    'UNREGISTERED_MAINTENANCE_SCHEMA_MANUAL_REVIEW_REQUIRED',
    'MAINTENANCE_MIGRATION_CHECKSUM_CHANGED',
    'REGISTERED_MAINTENANCE_TABLES_MISSING',
    '/var/backups/brebo-office-test','--single-transaction',
    '--defaults-extra-file=','BACKUP_FAILED_NO_SCHEMA_WRITES',
    'MJOP_BACKUP=PRIVATE_ARCHIVE_GZIP_VERIFIED','MJOP_BACKUP_RESTORE=NOT_TESTED',
    'RELEASE_CHANGED_DURING_OPERATION',
    'POST_INSTALL_MAINTENANCE_SCHEMA_UNVERIFIED',
    'MJOP_AUTHENTICATED_ACCEPTANCE=STILL_REQUIRED',
] as $token) {
    if (!str_contains($script, $token)) throw new RuntimeException('Missing MJOP VPS safety contract: '.$token);
}
$posPlan = strpos($script, "if (\$mode === '--plan')");
$posVerify = strpos($script, "if (\$mode === '--verify')");
$posBackup = strpos($script, 'MJOP_BACKUP=PRIVATE_ARCHIVE_GZIP_VERIFIED');
$posMigrate = strpos($script, '$schemaClass::migrate($db)');
if (!is_int($posPlan) || !is_int($posVerify) || !is_int($posBackup) || !is_int($posMigrate)
    || !($posPlan < $posVerify && $posVerify < $posBackup && $posBackup < $posMigrate)) {
    throw new RuntimeException('Read-only checks and verified backup must precede DDL');
}
if (str_contains($script,'putenv(') || str_contains($script,'systemctl') || str_contains($script,'exec("mysql')) {
    throw new RuntimeException('Migration may not alter FPM flags or bypass DB boundary');
}
// Root helper loads every transitive migration dependency from a
// hash-pinned private copy; never run it from CI or use live credentials.
foreach ([
    'Documents/OfficeReportBuildingApprovalSchema.php',
    'Documents/OfficeReportBuildingIssuanceSchema.php',
    'Mail/OfficeMailBuildingReportEvidence.php',
] as $path) {
    $source=file_get_contents(__DIR__.'/../src/'.$path);
    if (!is_string($source) || !str_contains($script,"'".$path."'=>'".sha1('blob '.strlen($source)."\0".$source)."'")) {
        throw new RuntimeException('Stale reviewed report-chain blob: '.$path);
    }
}
foreach ([
    "'--plan-report-chain'","'--apply-report-chain'","'--verify-report-chain'",
    'CONFIRM-OFFICE-TEST-REPORT-CHAIN','REPORT_CHAIN_MAINTENANCE_SCHEMA_REQUIRED',
    'REPORT_CHAIN_REVIEWED_SOURCE_HASH_MISMATCH','REPORT_CHAIN_PRIVATE_STAGE_UNSAFE',
    'REPORT_CHAIN_PREREQUISITE_STRUCTURE_','REPORT_CHAIN_PREREQUISITE_UNIQUE_',
    'REPORT_CHAIN_SCHEMA_DRIFT_','REPORT_CHAIN_ACTIVATION_LOCK_UNAVAILABLE',
    'MJOP_REPORT_CHAIN_SCHEMA=VERIFIED','REPORT_CHAIN_POST_INSTALL_UNVERIFIED_',
    'MJOP_RUNTIME_FLAGS=UNCHANGED','register_shutdown_function',
] as $token) {
    if (!str_contains($script,$token)) throw new RuntimeException('Missing report-chain safety contract: '.$token);
}
$copy=strpos($script,"file_put_contents(\$copy,\$bytes,LOCK_EX)");
$load=strpos($script,"require_once \$stage.'/Mail/OfficeMailBuildingReportEvidence.php'");
$preflight=strpos($script,'REPORT_CHAIN_SCHEMA_DRIFT_');
$reportMigrate=strpos($script,'$class::migrate($db)');
if (!is_int($copy)||!is_int($load)||!is_int($preflight)||!is_int($reportMigrate)
    || !($copy<$load && $load<$preflight && $preflight<$posPlan && $posBackup<$reportMigrate)) {
    throw new RuntimeException('Report-chain source verification and read-only preflight must precede backup/DDL');
}
if (str_contains($script,'require_once $release')||str_contains($script,'require $release')) {
    throw new RuntimeException('Root helper may not include directly from deploy-writable release');
}
$activationDoc=file_get_contents(__DIR__.'/../../docs/OFFICE_MAINTENANCE_ACTIVATION.md');
if (!is_string($activationDoc) || !str_contains($activationDoc,'EXPECTED_BLOB="'.sha1('blob '.strlen($script)."\0".$script).'"')) {
    throw new RuntimeException('Root helper documentation pin is stale');
}
echo "MJOP_VPS_SCHEMA_ACTIVATION_CONTRACT=PASS\nMJOP_VPS_REPORT_CHAIN_ACTIVATION_CONTRACT=PASS\n";
