<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

require_once __DIR__.'/PausePolicy.php';

final class OfficeManualHoursPolicy
{
    public static function calculate(
        int $start,
        int $end,
        int $pauseMinutes,
        int $alreadyWorkedSeconds = 0
    ): array {
        if ($end <= $start || $alreadyWorkedSeconds < 0) {
            throw new \DomainException('Ongeldige werktijden');
        }

        $gross = $end - $start;
        $net = PausePolicy::netSecondsAfterBreak(
            $gross,
            $pauseMinutes
        );

        $regular = min(
            $net,
            max(0, 28800 - $alreadyWorkedSeconds)
        );

        return [
            'gross_seconds' => $gross,
            'pause_seconds' => $pauseMinutes * 60,
            'net_seconds' => $net,
            'regular_seconds' => $regular,
            'overtime_seconds' => $net - $regular
        ];
    }
}
