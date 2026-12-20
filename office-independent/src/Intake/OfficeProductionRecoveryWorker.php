<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use Closure;
use RuntimeException;

/**
 * Worker source contract only. No CLI runner, timer, or real sender is installed
 * by this feature. A protected release must separately verify its environment,
 * queue lifecycle, exclusive worker and delivery adapter before enabling it.
 */
final class OfficeProductionRecoveryWorker
{
    public function __construct(
        private readonly OfficeProductionRecoveryQueue $queue,
        private readonly OfficeProductionRecoveryAddress $addresses,
        private readonly OfficeProductionPasswordReset $reset,
        private readonly Closure $deliver
    ) {}

    /** Worker-side account lookup and token issue; never called by the HTTP route. */
    public function processOne(): string
    {
        if (PHP_SAPI !== 'cli') throw new RuntimeException('Isolated recovery worker required');
        $digest = $this->queue->takeOne();
        if ($digest === null) return 'EMPTY';
        $account = $this->addresses->findVerifiedHash($digest);
        if ($account === null) return 'DISCARDED';
        $token = $this->reset->issue((int)$account['operator_id']);
        // Reobserve the exact verified destination before giving the secret
        // to the separately authorized delivery adapter.
        $current = $this->addresses->findVerifiedHash($digest);
        if ($current === null || (int)$current['operator_id'] !== (int)$account['operator_id']
            || !hash_equals((string)$account['email'], (string)$current['email'])) {
            return 'DISCARDED';
        }
        try {
            ($this->deliver)((string)$current['email'], $token);
        } catch (\Throwable $e) {
            // Do not surface transport details, addresses or tokens to logs.
            throw new RuntimeException('Recovery delivery failed');
        }
        return 'DELIVERED';
    }
}
