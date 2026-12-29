<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require_once __DIR__.'/lib/calc_http_diagnostics.php';

$running = ['running'=>true, 'signaled'=>false, 'exitcode'=>-1, 'termsig'=>0];
$secret = 'PRIVATE_COOKIE_PASSWORD_REQUEST_BODY';
$cases = [
    ['SERVER_SIGNAL', array_replace($running, ['running'=>false,'signaled'=>true,'termsig'=>11]), '', ''],
    ['SERVER_EXIT', array_replace($running, ['running'=>false,'exitcode'=>23]), '', ''],
    ['PHP_MEMORY_LIMIT', $running, 'PHP Fatal error: Allowed memory size of 134217728 bytes exhausted '.$secret, ''],
    ['PHP_FATAL', $running, 'PHP Fatal error: Uncaught RuntimeException '.$secret, ''],
    ['STREAM_TIMEOUT', $running, '', 'HTTP request timed out '.$secret],
    ['CONNECTION_REFUSED', $running, '', 'Connection refused '.$secret],
    ['UNCLASSIFIED', $running, $secret, 'HTTP request failed! '.$secret],
];
foreach ($cases as [$expected,$state,$log,$warning]) {
    $actual = calcHttpTransportDiagnostic($state, $log, $warning, 0.905, 107);
    if (!str_contains($actual, 'reason='.$expected.' ')
        || !str_contains($actual, 'request=107 ')
        || !str_ends_with($actual, 'elapsed_ms=905')
        || str_contains($actual, $secret)
        || str_contains($actual, "\n")) {
        throw new RuntimeException('CALC_HTTP_DIAGNOSTICS_FAILED='.$expected);
    }
    if (!str_contains($actual, 'exit='.$state['exitcode'].' signal='.$state['termsig'].' ')) {
        throw new RuntimeException('CALC_HTTP_DIAGNOSTICS_PROCESS_STATE');
    }
    echo 'CALC_HTTP_DIAGNOSTICS_PASS='.$expected."\n";
}
