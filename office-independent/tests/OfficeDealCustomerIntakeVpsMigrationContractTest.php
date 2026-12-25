<?php
declare(strict_types=1);

$root=dirname(__DIR__);
$scriptPath=$root.'/deployment/vps/deal-customer-intake-migrate.php';
$sql=file_get_contents($root.'/deployment/sql/office-crm-deal-customer-intake.sql');
$source=file_get_contents($scriptPath);
if (!is_string($source)||!is_string($sql)) throw new RuntimeException('Customer intake migration source missing');
$assert=static function(bool $ok,string $label):void {if (!$ok) throw new RuntimeException('CUSTOMER_VPS: '.$label);};
foreach ([
    'ROOT_CLI_REQUIRED','ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED','ACTIVE_RELEASE_IDENTITY_MISMATCH',
    '/usr/local/sbin/office-test-deal-customer-intake-migrate.php','/srv/brebo/office-test/current',
    '/etc/brebo/office-test-db.env','ISOLATED_DB_REQUIRED','DATABASE_IDENTITY_MISMATCH',
    'PREREQUISITE_SCHEMA_MISSING_','REPLAY_KEY_UNVERIFIED','MIGRATION_LOCK_UNAVAILABLE',
    'MIGRATION_CHECKSUM_CHANGED','UNREGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED','MISSING_REGISTERED_SCHEMA_MANUAL_REVIEW_REQUIRED',
    'REVIEWED_SQL_HASH_MISMATCH','SCHEMA_DRIFT_MANUAL_REVIEW_REQUIRED','POST_INSTALL_SCHEMA_UNVERIFIED',
    'POST_INSTALL_LEDGER_UNVERIFIED','PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE',
    'BACKUP_FAILED_NO_SCHEMA_WRITES','RELEASE_CHANGED_DURING_OPERATION',
    '--defaults-extra-file=','--single-transaction','CONFIRM-OFFICE-TEST-DEAL-CUSTOMER-INTAKE',
    'DEAL_CUSTOMER_INTAKE_FLAG=NOT_CHANGED','DEAL_CUSTOMER_INTAKE_MAIL=NOT_CHANGED',
] as $gate) $assert(str_contains($source,$gate),'missing gate '.$gate);
$assert(str_contains($source,"'".hash('sha1','blob '.strlen($sql)."\0".$sql)."'"),'pin exact SQL blob');
$assert(substr_count($sql,';')===1&&str_starts_with(trim($sql),'CREATE TABLE IF NOT EXISTS office_crm_deal_customer_intake ('),'single additive table');
$assert(!preg_match('/\b(?:DROP|ALTER|TRUNCATE|DELETE)\s+TABLE\b/i',$sql),'no destructive DDL');
$write=strpos($source,'$db->exec($sql)');
$assert($write!==false&&strpos($source,"if (\$mode === '--plan')")<$write&&strpos($source,"if (\$mode === '--verify')")<$write,'read-only plan/verify precede DDL');
$assert(strpos($source,'PRE_MIGRATION_BACKUP=CREATED_VERIFIED_PRIVATE')<$write,'private backup precedes DDL');
$assert(!str_contains($source,'--enable')&&!str_contains($source,'systemctl')&&!str_contains($source,'putenv('),'never enable FPM/mail');
$proc=proc_open([PHP_BINARY,$scriptPath,'--apply',str_repeat('a',40),'CONFIRM-OFFICE-TEST-DEAL-CUSTOMER-INTAKE'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
if (!is_resource($proc)) throw new RuntimeException('Cannot run denial probe');
fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[2]);$code=proc_close($proc);
$assert($code===2&&$out===''&&(str_contains($err,'ROOT_CLI_REQUIRED')||str_contains($err,'ROOT_OWNED_REVIEWED_INSTALLER_REQUIRED')),'checkout execution denied before DB access');
echo "DEAL_CUSTOMER_INTAKE_VPS_CONTRACT_PASS\n";
