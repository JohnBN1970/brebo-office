<?php
declare(strict_types=1);
/** Source contract for reviewed Calc FPM activation; never runs server commands in CI. */
$source=(string)file_get_contents(dirname(__DIR__).'/deployment/vps/calc-activate-flags.php');
$check=static function(bool $ok,string $why):void {
    if (!$ok) throw new RuntimeException('CALC_FPM_GUARD: '.$why);
};
foreach ([
    'posix_geteuid() !== 0'=>'root-only',
    'CONFIRM-OFFICE-TEST-CALC-FLAGS'=>'explicit apply consent',
    'CALC_SCHEMA=VERIFIED'=>'database schema prerequisite',
    'c5726232b9e7798ee913f2f48f2f2ff968ee45f7'=>'reviewed migrator blob',
    'OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED'=>'explicit unit catalog schema flag',
    'OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED'=>'explicit print profile schema flag',
    '/etc/php/8.3/fpm/pool.d/brebo-office-test.conf'=>'dedicated test pool',
    '/usr/local/sbin/office-test-calc-migrate.php'=>'root-owned schema verifier',
    'EXPLICITLY_DISABLED_'=>'never overwrite disabled',
    'DUPLICATE_OR_INVALID_FLAG_'=>'reject duplicate flags',
    '/var/backups/brebo-office-test'=>'private backup',
    'FPM_SYNTAX_TEST_FAILED'=>'lint before reload',
    'FPM_ACTIVATION_FAILED_CONFIG_RESTORED'=>'rollback on error',
    'CALC_FPM_PROCESS_FLAGS=REQUIRE_AUTHENTICATED_ACCEPTANCE'=>'do not claim runtime acceptance',
] as $token=>$why) $check(str_contains($source,$token),$why);
$schemaAt=strpos($source,'CALC_SCHEMA=VERIFIED');
$backupAt=strpos($source,'CALC_FPM_BACKUP=VERIFIED');
$replaceAt=strpos($source,'rename($temporary,$poolPath)');
$lintAt=strpos($source,'/usr/sbin/php-fpm8.3 -t');
$reloadAt=strpos($source,'/usr/bin/systemctl reload php8.3-fpm');
$check($schemaAt!==false&&$backupAt!==false&&$replaceAt!==false
    &&$lintAt!==false&&$reloadAt!==false&&$schemaAt<$backupAt
    &&$backupAt<$replaceAt&&$replaceAt<$lintAt&&$lintAt<$reloadAt,
    'verification, private backup, atomic replace, syntax and reload ordering');
$check(substr_count($source,'OFFICE_CALC_')===7,'only seven reviewed Calc flags are activated');
echo "CALC_VPS_FPM_FLAG_ACTIVATION_CONTRACT=PASS\n";
