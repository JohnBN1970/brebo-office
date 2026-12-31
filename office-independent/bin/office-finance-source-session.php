<?php
declare(strict_types=1);

// Called by the dedicated systemd socket. The acceptance secret stays in this process.
if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() === 0) exit(1);
try {
    stream_set_timeout(STDIN, 10);
    $input = fgets(STDIN, 8192);
    if (!is_string($input) || !str_ends_with($input, "\n")) throw new RuntimeException();
    $request = json_decode($input, true, 4, JSON_THROW_ON_ERROR);
    $admin = $request['administration'] ?? null;
    $secret = $request['secret'] ?? null;
    $mode = $request['mode'] ?? null;
    if (!is_string($admin) || !preg_match('/^[0-9]{1,32}$/D', $admin)
        || !is_string($secret) || strlen($secret) < 24 || strlen($secret) > 1024
        || preg_match('/[[:cntrl:]]/', $secret)
        || !in_array($mode, ['--check', '--moneybird-source'], true)) throw new RuntimeException();
    putenv('OFFICE_TEST_FINANCE_MONEYBIRD_ENABLED=enabled');
    putenv('OFFICE_TEST_FINANCE_MONEYBIRD_ADMINISTRATION_ID='.$admin);
    putenv('OFFICE_TEST_FINANCE_MONEYBIRD_SHARED_SECRET='.$secret);
    putenv('OFFICE_TEST_FINANCE_MONEYBIRD_SOURCE_SHA256=ff48f4e6e8a65d55c325bd04391fe6590bebc109787d2ec634373304aa70c8ad');
    putenv('OFFICE_TEST_FINANCE_MONEYBIRD_FROM=2026-12-21T23:00:00Z');
    $argv = [__FILE__, 'OFFICE-TEST', $mode];
    require __DIR__.'/office-finance-extraction-worker.php';
} catch (Throwable) {
    fwrite(STDERR, "FINANCE_SOURCE_SESSION_FAILED\n");
    exit(1);
}
