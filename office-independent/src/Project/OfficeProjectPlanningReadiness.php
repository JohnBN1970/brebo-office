<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/**
 * Read-only preparation gate for native planning integration.
 * The caller supplies authoritative project-scoped data; this class does not
 * query personnel, publish Take-off, create shifts or book actual hours.
 */
final class OfficeProjectPlanningReadiness
{
    /**
     * @param list<array<string,mixed>> $activities
     * @return array{ready:bool,blockers:list<string>}
     */

    public static function assessBaseline(
        array $rows,
        bool $released,
        bool $lockedBudget
    ): array {
        return self::assess(
            $rows, $released, true, $lockedBudget
        );
    }

    public static function assess(
        array $activities,
        bool $takeoffReleased,
        bool $personnelAssigned,
        bool $workBudgetLocked
    ): array {
        $blockers = [];
        if (!$takeoffReleased) $blockers[] = 'Take-off is niet vrijgegeven';
        if (!$personnelAssigned) $blockers[] = 'Personeelsinzet is niet toegewezen';
        if (!$workBudgetLocked) $blockers[] = 'Werkbegroting is niet vergrendeld';
        if ($activities === []) $blockers[] = 'Geen planningsactiviteiten aanwezig';
        foreach ($activities as $activity) {
            $code = trim((string)($activity['code'] ?? ''));
            $label = $code !== '' ? $code : 'Onbekende activiteit';
            $start = $activity['starts_at'] ?? null;
            $end = $activity['ends_at'] ?? null;
            if ($start === null || $end === null || $start === '' || $end === '') {
                $blockers[] = $label . ': start- of einddatum ontbreekt';
            } else {
                $s = strtotime((string)$start);
                $e = strtotime((string)$end);
                if ($s === false || $e === false || $e <= $s) {
                    $blockers[] = $label . ': ongeldige planningperiode';
                }
            }
            if ((int)($activity['planned_minutes'] ?? 0) <= 0) {
                $blockers[] = $label . ': geplande inzet ontbreekt';
            }
        }
        return ['ready'=>$blockers === [], 'blockers'=>$blockers];
    }
}
