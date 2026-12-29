<?php
declare(strict_types=1);

/** Fixed fields only: never expose request bodies, cookies, credentials or raw logs. */
function calcHttpTransportDiagnostic(array $state, string $log, string $warning, float $elapsed, int $request): string
{
    $reason = 'UNCLASSIFIED';
    if (($state['signaled'] ?? false) === true) {
        $reason = 'SERVER_SIGNAL';
    } elseif (($state['running'] ?? true) === false) {
        $reason = 'SERVER_EXIT';
    } elseif (preg_match('/Allowed memory size of [0-9]+ bytes exhausted/', $log)) {
        $reason = 'PHP_MEMORY_LIMIT';
    } elseif (preg_match('/(?:PHP )?Fatal error:/', $log)) {
        $reason = 'PHP_FATAL';
    } elseif (stripos($warning, 'timed out') !== false) {
        $reason = 'STREAM_TIMEOUT';
    } elseif (stripos($warning, 'Connection refused') !== false) {
        $reason = 'CONNECTION_REFUSED';
    }
    return 'CALC_HTTP_TRANSPORT'
        .' request='.max(1, $request)
        .' reason='.$reason
        .' running='.(int)($state['running'] ?? false)
        .' exit='.(int)($state['exitcode'] ?? -1)
        .' signal='.(int)($state['termsig'] ?? 0)
        .' elapsed_ms='.(int)round(max(0, $elapsed) * 1000);
}
