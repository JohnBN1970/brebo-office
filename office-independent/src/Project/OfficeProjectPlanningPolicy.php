<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

/** Pure native planning rules; database ACL and transaction enforcement belong to writer. */
final class OfficeProjectPlanningPolicy
{
    public static function assertActivity(array $activity): void
    {
        if ((int)($activity['project_id'] ?? 0) <= 0 ||
            (int)($activity['wbs_node_id'] ?? 0) <= 0 ||
            trim((string)($activity['code'] ?? '')) === '' ||
            trim((string)($activity['title'] ?? '')) === '') {
            throw new \DomainException('Project, WBS, code en omschrijving verplicht');
        }
        $start = $activity['starts_at'] ?? null;
        $end = $activity['ends_at'] ?? null;
        if (($start === null) !== ($end === null)) {
            throw new \DomainException('Start en einde moeten beide aanwezig zijn');
        }
        if ($start !== null) {
            $s = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$start);
            $e = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$end);
            if (!$s || !$e || $s->format('Y-m-d H:i:s') !== $start ||
                $e->format('Y-m-d H:i:s') !== $end || $e <= $s) {
                throw new \DomainException('Ongeldige activiteitdatums');
            }
        }
        if ((int)($activity['planned_minutes'] ?? -1) < 0) {
            throw new \DomainException('Geplande minuten mogen niet negatief zijn');
        }
    }

    /** @param list<array{0:int,1:int}> $edges */
    public static function assertAcyclic(array $edges): void
    {
        $graph = [];
        foreach ($edges as [$from,$to]) {
            if ($from <= 0 || $to <= 0 || $from === $to) {
                throw new \DomainException('Ongeldige planningsafhankelijkheid');
            }
            $graph[$from][] = $to;
            $graph[$to] ??= [];
        }
        $state = [];
        $visit = static function(int $node) use (&$visit,&$state,$graph): void {
            if (($state[$node] ?? 0) === 1) throw new \DomainException('Cirkel in planning');
            if (($state[$node] ?? 0) === 2) return;
            $state[$node] = 1;
            foreach ($graph[$node] ?? [] as $next) $visit($next);
            $state[$node] = 2;
        };
        foreach (array_keys($graph) as $node) $visit((int)$node);
    }

    public static function assertCanPublish(bool $hasProjectAccess, bool $takeoffReleased, bool $hasDates, bool $dependenciesValid): void
    {
        if (!$hasProjectAccess || !$takeoffReleased || !$hasDates || !$dependenciesValid) {
            throw new \DomainException('Projectplanning niet vrij te geven');
        }
    }
}
