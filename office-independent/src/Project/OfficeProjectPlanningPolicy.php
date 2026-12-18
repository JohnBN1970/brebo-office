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

    /** Validate the entire proposed baseline, including all four dependency types. */
    public static function assertBaseline(array $activities, array $dependencies): void
    {
        if ($activities === []) throw new \DomainException('Geen conceptplanning aanwezig');
        $byId = [];
        $projectId = (int)($activities[0]['project_id'] ?? 0);
        foreach ($activities as $activity) {
            self::assertActivity($activity);
            $id = (int)($activity['id'] ?? 0);
            if ($id <= 0 || isset($byId[$id]) || (int)$activity['project_id'] !== $projectId
                || ($activity['status'] ?? '') !== 'draft'
                || $activity['starts_at'] === null || $activity['ends_at'] === null
                || (int)$activity['planned_minutes'] <= 0) {
                throw new \DomainException('Basisplanning moet volledig, projectgebonden en in concept zijn');
            }
            $byId[$id] = $activity;
        }
        $edges = [];
        $zone = new \DateTimeZone('Europe/Amsterdam');
        foreach ($dependencies as $dependency) {
            $from = (int)($dependency['predecessor_id'] ?? 0);
            $to = (int)($dependency['successor_id'] ?? 0);
            $type = $dependency['dependency_type'] ?? '';
            if (!isset($byId[$from],$byId[$to]) || (int)($dependency['project_id'] ?? 0) !== $projectId
                || !in_array($type,['FS','SS','FF','SF'],true)) {
                throw new \DomainException('Ongeldige of projectvreemde afhankelijkheid');
            }
            $lag = filter_var($dependency['lag_minutes'] ?? null,FILTER_VALIDATE_INT);
            if ($lag === false) throw new \DomainException('Ongeldige afhankelijkheidsvertraging');
            $edges[] = [$from,$to];
            $pred = in_array($type,['SS','SF'],true) ? 'starts_at' : 'ends_at';
            $succ = in_array($type,['FF','SF'],true) ? 'ends_at' : 'starts_at';
            $p = new \DateTimeImmutable($byId[$from][$pred],$zone);
            $s = new \DateTimeImmutable($byId[$to][$succ],$zone);
            if ($s->getTimestamp() < $p->getTimestamp() + 60*$lag) {
                throw new \DomainException('Afhankelijkheid '.$type.' past niet binnen de basisplanning');
            }
        }
        self::assertAcyclic($edges);
    }

    public static function assertCanPublish(bool $hasProjectAccess, bool $takeoffReleased, bool $hasDates, bool $dependenciesValid): void
    {
        if (!$hasProjectAccess || !$takeoffReleased || !$hasDates || !$dependenciesValid) {
            throw new \DomainException('Projectplanning niet vrij te geven');
        }
    }
}
