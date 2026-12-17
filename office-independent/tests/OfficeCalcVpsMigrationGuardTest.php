<?php
declare(strict_types=1);

/** Contract-only test: a CI runner must never activate the VPS database. */
$path=dirname(__DIR__).'/deployment/vps/calc-migrate.php';
$source=file_get_contents($path);
if (!is_string($source)) throw new RuntimeException('Calc VPS source absent');
$assert=static function(bool $truth,string $message):void{
    if(!$truth)throw new RuntimeException('CALC_VPS_GUARD: '.$message);
};
$assert(str_contains($source,"posix_geteuid() !== 0"),'root only');
$assert(str_contains($source,"CONFIRM-OFFICE-TEST-CALC"),'explicit apply confirmation');
$assert(str_contains($source,"'/usr/local/sbin/office-test-calc-migrate.php'"),'root-owned installed entry point');
$assert(str_contains($source,"'/etc/brebo/office-test-db.env'"),'isolated private config');
$assert(str_contains($source,"'brebo_office_test'"),'isolated database');
$assert(str_contains($source,"'--single-transaction'"),'consistent backup');
$assert(str_contains($source,"BACKUP_FAILED_NO_SCHEMA_WRITES"),'backup must fail closed');
$assert(str_contains($source,"CALC_BACKUP_RESTORE=NOT_TESTED"),'backup is not a restore rehearsal');
$assert(str_contains($source,"OfficeCalcWorkbenchSchemaPlan::plan("),'registered schema plan');
$assert(str_contains($source,"OfficeCalcWorkbenchSchemaPlan::source("),'reviewed SQL checksum registry');
$assert(str_contains($source,"CALC_FPM_FLAGS=UNCHANGED"),'no silent FPM activation');
$assert(str_contains($source,"'unit_catalog'=>['OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED']"),'unit migration and premature-flag guard use the same feature identity');
$assert(str_contains($source,"'--plan-external','--apply-external','--verify-external'"),'isolated external schema mode');
$assert(str_contains($source,"CONFIRM-OFFICE-TEST-CALC-EXTERNAL"),'separate external apply confirmation');
$assert(str_contains($source,"['external_labor','external_history']"),'only the reviewed external dependencies');
$backupAt=strpos($source,'CALC_BACKUP=PRIVATE_GZIP_VERIFIED');
$ddlAt=strpos($source,'$db->exec($statement)');
$assert($backupAt!==false && $ddlAt!==false && $backupAt<$ddlAt,'backup before first possible DDL');
$planFile=dirname(__DIR__).'/deployment/vps/OfficeCalcWorkbenchSchemaPlan.php';
$plan=file_get_contents($planFile);
$assert(is_string($plan),'schema plan present');
$hash=sha1('blob '.strlen($plan)."\0".$plan);
$assert(str_contains($source, '$planGitBlob = '."'".$hash."'"),'pin exact reviewed schema-plan blob');
echo "CALC_VPS_ROOT_BACKUP_SCHEMA_GUARD_CONTRACT=PASS\n";
