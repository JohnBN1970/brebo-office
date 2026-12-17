<?php
declare(strict_types=1);

/**
 * Explicit Office-test-only Calc FPM flag activation.
 * Root-only installed copy; no DB writes, no external AI or production toggles.
 * Requires the prior reviewed Calc migration CLI to verify the database.
 */
function calcFlagsBlock(string $reason): never
{
    fwrite(STDERR, 'CALC_FPM=BLOCKED '.$reason.PHP_EOL);
    exit(2);
}
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    calcFlagsBlock('ROOT_CLI_REQUIRED');
}
$mode = $argv[1] ?? '';
$expectedSha = $argv[2] ?? '';
$confirmation = $argv[3] ?? '';
if (!in_array($mode, ['--plan','--apply','--verify'], true)
    || preg_match('/^[a-f0-9]{40}$/D', $expectedSha) !== 1
    || count($argv) !== ($mode === '--apply' ? 4 : 3)
    || ($mode === '--apply' && $confirmation !== 'CONFIRM-OFFICE-TEST-CALC-FLAGS')) {
    calcFlagsBlock('USAGE_MODE_RELEASE_CONFIRMATION');
}
umask(0077);
$trusted='/usr/local/sbin/office-test-calc-activate-flags.php';
clearstatcache(true, $trusted);
if (!is_file($trusted) || is_link($trusted) || realpath(__FILE__) !== $trusted
    || fileowner($trusted) !== 0 || (fileperms($trusted) & 0077) !== 0) {
    calcFlagsBlock('ROOT_OWNED_REVIEWED_SCRIPT_REQUIRED');
}
$release=realpath('/srv/brebo/office-test/current');
if (!is_string($release) || $release !== '/srv/brebo/office-test/releases/'.$expectedSha
    || trim((string)@file_get_contents($release.'/.office-source-sha')) !== $expectedSha) {
    calcFlagsBlock('EXACT_ACTIVE_TEST_RELEASE_REQUIRED');
}

// The schema verifier is a separately reviewed, root-owned immutable installation.
// Refuse to run a script from the deploy-writable release as root.
$migrator='/usr/local/sbin/office-test-calc-migrate.php';
clearstatcache(true, $migrator);
if (!is_file($migrator) || is_link($migrator) || fileowner($migrator) !== 0
    || (fileperms($migrator) & 0077) !== 0) calcFlagsBlock('VERIFIED_MIGRATOR_REQUIRED');
$reviewedBlob='13a3910386474aa9ee4a0b51ddfc4570a8a8839b';
$bytes=file_get_contents($migrator);
if (!is_string($bytes) || !hash_equals($reviewedBlob,sha1('blob '.strlen($bytes)."\0".$bytes))) {
    calcFlagsBlock('MIGRATOR_REVIEWED_BLOB_MISMATCH');
}
$output=[];$exit=1;
exec('/usr/bin/php '.escapeshellarg($migrator).' --verify '.escapeshellarg($expectedSha).' 2>/dev/null',$output,$exit);
if ($exit!==0 || !in_array('CALC_SCHEMA=VERIFIED',$output,true)) {
    calcFlagsBlock('CALC_SCHEMA_NOT_VERIFIED');
}
$poolPath='/etc/php/8.3/fpm/pool.d/brebo-office-test.conf';
clearstatcache(true,$poolPath);
if (!is_file($poolPath) || is_link($poolPath) || fileowner($poolPath)!==0
    || (fileperms($poolPath)&0022)!==0) calcFlagsBlock('ISOLATED_ROOT_FPM_POOL_REQUIRED');
$original=file_get_contents($poolPath);
if (!is_string($original) || preg_match('/^\[brebo-office-test\]\s*$/m',$original)!==1
    || preg_match_all('/^\[[^\]]+\]/m',$original)!==1) {
    calcFlagsBlock('SINGLE_TEST_POOL_REQUIRED');
}
$flags=[
    'OFFICE_CALC_COMMERCIAL_SCHEMA_VERIFIED',
    'OFFICE_CALC_HEADINGS_SCHEMA_VERIFIED',
    'OFFICE_CALC_STRUCTURE_SCHEMA_VERIFIED',
    'OFFICE_CALC_AI_PROPOSALS_SCHEMA_VERIFIED',
    'OFFICE_CALC_MARGIN_METHOD_SCHEMA_VERIFIED',
    'OFFICE_CALC_PRINT_PROFILES_SCHEMA_VERIFIED',
    'OFFICE_CALC_UNIT_CATALOG_SCHEMA_VERIFIED',
];
$readFlags=static function(string $source) use($flags): array {
    $values=[];
    foreach ($flags as $flag) {
        $pattern='/^[ \t]*env\['.preg_quote($flag,'/').'\][ \t]*=[ \t]*(.*?)\s*$/m';
        $count=preg_match_all($pattern,$source,$matches);
        if ($count===false || $count>1) calcFlagsBlock('DUPLICATE_OR_INVALID_FLAG_'.$flag);
        $value=$count===0?'unset':trim($matches[1][0]);
        if ($count===1) {
            if (preg_match('/^([\"\x27])(enabled|disabled)\1$/D',$value,$quoted)) $value=$quoted[2];
            elseif (!in_array($value,['enabled','disabled'],true)) {
                calcFlagsBlock('MALFORMED_FLAG_'.$flag);
            }
        }
        $values[$flag]=$value;
    }
    return $values;
};
$values=$readFlags($original);
foreach ($values as $flag=>$value) {
    echo 'CALC_FPM_FLAG_'.$flag.'='.$value.PHP_EOL;
    if ($value==='disabled') calcFlagsBlock('EXPLICITLY_DISABLED_'.$flag);
}
echo 'CALC_FPM_RELEASE='.$expectedSha.PHP_EOL;
if ($mode==='--plan') {
    echo "CALC_FPM_PLAN=PASS NO_WRITES=YES\n";
    exit(0);
}
if ($mode==='--verify') {
    if (in_array('unset',$values,true)) calcFlagsBlock('FPM_FLAG_NOT_ACTIVATED');
    echo "CALC_FPM_FLAGS=ENABLED_IN_CONFIG\nCALC_FPM_PROCESS_FLAGS=REQUIRE_AUTHENTICATED_ACCEPTANCE\n";
    exit(0);
}
if (!in_array('unset',$values,true)) {
    echo "CALC_FPM_FLAGS=ALREADY_ENABLED_IN_CONFIG\nCALC_FPM_PROCESS_FLAGS=REQUIRE_AUTHENTICATED_ACCEPTANCE\n";
    exit(0);
}

$backupDir='/var/backups/brebo-office-test';
if (!is_dir($backupDir) || is_link($backupDir) || fileowner($backupDir)!==0
    || (fileperms($backupDir)&0077)!==0) calcFlagsBlock('ROOT_PRIVATE_BACKUP_DIRECTORY_REQUIRED');
$lockPath=$backupDir.'/.calc-fpm-activation.lock';
if (is_link($lockPath)) calcFlagsBlock('LOCK_SYMLINK_REJECTED');
$lock=fopen($lockPath,'c');
if ($lock===false || !flock($lock,LOCK_EX|LOCK_NB)
    || is_link($lockPath) || fileowner($lockPath)!==0 || (fileperms($lockPath)&0077)!==0) {
    calcFlagsBlock('ACTIVATION_LOCK_UNAVAILABLE');
}
if (realpath('/srv/brebo/office-test/current')!==$release
    || file_get_contents($poolPath)!==$original) calcFlagsBlock('SOURCE_CHANGED_SINCE_PLAN');

$backup=$backupDir.'/office-test-pre-calc-flags-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.conf';
if (file_exists($backup) || file_put_contents($backup,$original,LOCK_EX)!==strlen($original)
    || !chmod($backup,0600) || !hash_equals(hash('sha256',$original),(string)hash_file('sha256',$backup))) {
    calcFlagsBlock('PRIVATE_FPM_BACKUP_FAILED_NO_CONFIG_WRITES');
}
echo 'CALC_FPM_BACKUP=VERIFIED SHA256='.hash_file('sha256',$backup).PHP_EOL;
$updated=rtrim($original)."\n";
foreach ($values as $flag=>$value) {
    if ($value==='unset') $updated.='env['.$flag.'] = enabled'."\n";
}
$temporary=tempnam(dirname($poolPath),'.calc-fpm-');
if (!is_string($temporary)) calcFlagsBlock('PRIVATE_TEMPORARY_CONFIG_FAILED');
$oldMode=fileperms($poolPath)&0777;
$changed=false;
try {
    if (file_put_contents($temporary,$updated,LOCK_EX)!==strlen($updated)
        || !chmod($temporary,$oldMode) || fileowner($temporary)!==0
        || realpath('/srv/brebo/office-test/current')!==$release
        || file_get_contents($poolPath)!==$original) {
        throw new RuntimeException('FPM_CANDIDATE_PRECONDITION_FAILED');
    }
    if (!rename($temporary,$poolPath)) throw new RuntimeException('FPM_ATOMIC_REPLACE_FAILED');
    $changed=true;
    $output=[];$exit=1;
    exec('/usr/sbin/php-fpm8.3 -t >/dev/null 2>&1',$output,$exit);
    if ($exit!==0) throw new RuntimeException('FPM_SYNTAX_TEST_FAILED');
    $output=[];$exit=1;
    exec('/usr/bin/systemctl reload php8.3-fpm >/dev/null 2>&1',$output,$exit);
    if ($exit!==0) throw new RuntimeException('FPM_RELOAD_FAILED');
    $actual=$readFlags((string)file_get_contents($poolPath));
    if (count(array_filter($actual,static fn(string $v):bool=>$v==='enabled'))!==count($flags)) {
        throw new RuntimeException('POST_RELOAD_CONFIG_MISMATCH');
    }
    echo "CALC_FPM_FLAGS=ENABLED_IN_CONFIG\nCALC_FPM_PROCESS_FLAGS=REQUIRE_AUTHENTICATED_ACCEPTANCE\n";
} catch (Throwable $e) {
    @unlink($temporary);
    if ($changed) {
        $restored=@copy($backup,$poolPath) && @chmod($poolPath,$oldMode);
        if ($restored) {
            exec('/usr/sbin/php-fpm8.3 -t >/dev/null 2>&1');
            exec('/usr/bin/systemctl reload php8.3-fpm >/dev/null 2>&1');
        }
        calcFlagsBlock($restored?'FPM_ACTIVATION_FAILED_CONFIG_RESTORED':'FPM_ACTIVATION_FAILED_MANUAL_RESTORE_REQUIRED');
    }
    calcFlagsBlock('FPM_ACTIVATION_FAILED_BEFORE_CONFIG_UPDATE');
}
