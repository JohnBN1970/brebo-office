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
echo "MJOP_VPS_SCHEMA_ACTIVATION_CONTRACT=PASS\n";
