<?php
declare(strict_types=1);
/** Tests the privileged boundary of the Office-test Calc activation entrypoint. */
$path=__DIR__.'/../deployment/vps/activate-calc-workbench.php';
$source=file_get_contents($path);
if (!is_string($source)) throw new RuntimeException('Activation entrypoint missing');
$required=[
    "posix_geteuid() !== 0",
    "'/root/companycontrol-calc-activation'",
    "privateFile(__FILE__)",
    "privateFile(__DIR__.'/OfficeCalcWorkbenchSchemaPlan.php')",
    "'brebo_office_test'",
    "OfficeCalcWorkbenchSchemaPlan::plan",
    "OfficeCalcWorkbenchSchemaPlan::source",
    "OfficeCalcWorkbenchSchemaPlan::verify",
    "mysql:unix_socket=",
    "'SELECT CURRENT_USER()'",
    "hash_file('sha256',",
    "'/usr/bin/gzip -t -- '",
    "filemtime(",
    "'--approved-office-test'",
    'flock($lock, LOCK_EX | LOCK_NB)',
    'realpath($base.\'/current\') === $release',
    "'--plan'",
    "'--apply-schema'",
    "'--enable-flags'",
    "CALC_ACTIVATION=FLAGS_ENABLED_LIVE_ACCEPTANCE_REQUIRED",
];
foreach ($required as $needle) {
    if (!str_contains($source, $needle)) throw new RuntimeException('Missing activation security boundary: '.$needle);
}
if (!str_contains($source, "OfficeCalcWorkbenchSchemaPlan::FLAGS")) {
    throw new RuntimeException('Only fixed schema-verified flags may be enabled');
}
if (str_contains($source, 'shell_exec(') || str_contains($source, 'system(')) {
    throw new RuntimeException('Unexpected unrestricted command execution');
}
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg($path).' --plan 2>&1';
$output=[]; $status=0;
exec($cmd,$output,$status);
if ($status === 0) throw new RuntimeException('Repo working copy must never run privileged plan directly');
echo "OFFICE_CALC_VPS_ACTIVATION_CONTRACT=PASS\n";
