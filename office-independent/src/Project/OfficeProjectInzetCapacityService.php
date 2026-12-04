<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

require_once __DIR__ . '/OfficeProjectResourceCapacity.php';

/** Read-only, scoped Inzet capacity projection. Caller verifies Office identity/ACL. */
final class OfficeProjectInzetCapacityService
{
    public function __construct(private PDO $db) {}

    /** @param list<int> $authorizedPersonIds @param list<int> $authorizedProjectIds */
    public function readForAuthorizedScope(string $fromDate, string $throughDate, array $authorizedPersonIds, array $authorizedProjectIds): array
    {
        $utc = new DateTimeZone('UTC');
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $utc);
        $through = DateTimeImmutable::createFromFormat('!Y-m-d', $throughDate, $utc);
        if (!$from || !$through || $from->format('Y-m-d') !== $fromDate
            || $through->format('Y-m-d') !== $throughDate || $through < $from
            || $through->diff($from)->days > 366) throw new InvalidArgumentException('INVALID_CAPACITY_RANGE');
        foreach ([$authorizedPersonIds, $authorizedProjectIds] as $ids) {
            if (!$ids) throw new InvalidArgumentException('EMPTY_AUTHORIZED_SCOPE');
            foreach ($ids as $id) if (!is_int($id) || $id < 1) throw new InvalidArgumentException('INVALID_AUTHORIZED_SCOPE');
        }
        $people = array_values(array_unique($authorizedPersonIds));
        $projects = array_values(array_unique($authorizedProjectIds));
        $pm = implode(',', array_fill(0, count($people), '?'));
        $authorizedProjects = array_fill_keys($projects, true);
        $end = $through->modify('+1 day');
        $bounds = [$end->format('Y-m-d H:i:s'), $from->format('Y-m-d H:i:s')];

        $stmt = $this->db->prepare("SELECT person_id, starts_at, ends_at, availability_kind
            FROM office_inzet_availability
            WHERE starts_at < ? AND ends_at > ? AND person_id IN ($pm)
            ORDER BY person_id, starts_at");
        $stmt->execute([...$bounds, ...$people]);
        $availability = [];
        $intervals = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['availability_kind'] !== 'available') continue;
            foreach (self::split($row, $from, $end) as [$date,$minutes,$start,$stop]) {
                $key = (int)$row['person_id'].':'.$date;
                foreach ($intervals[$key] ?? [] as [$a,$b]) {
                    if ($start < $b && $stop > $a) throw new InvalidArgumentException('OVERLAPPING_AVAILABILITY');
                }
                $intervals[$key][] = [$start,$stop];
                $availability[$key] ??= ['person_id'=>(int)$row['person_id'],'date'=>$date,'minutes'=>0];
                $availability[$key]['minutes'] += $minutes;
                if ($availability[$key]['minutes'] > 1440) throw new InvalidArgumentException('INVALID_DAILY_CAPACITY');
            }
        }

        $stmt = $this->db->prepare("SELECT id, project_id, person_id, starts_at, ends_at
            FROM office_inzet_shifts
            WHERE starts_at < ? AND ends_at > ? AND person_id IN ($pm)
              AND status NOT IN ('cancelled','canceled')
            ORDER BY person_id, starts_at, id");
        $stmt->execute([...$bounds, ...$people]);
        $assignments = [];
        $serial = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (self::split($row, $from, $end) as [$date,$minutes]) {
                $assignments[] = ['assignment_id'=>++$serial,'project_id'=>(int)$row['project_id'],
                    'person_id'=>(int)$row['person_id'],'date'=>$date,'minutes'=>$minutes];
            }
        }
        $days = OfficeProjectResourceCapacity::compare(array_values($availability), $assignments);
        // Count every shift for the selected employee to detect cross-project
        // overload, but never return IDs or minutes per unauthorized project.
        foreach ($days as &$day) {
            $visible = [];
            $externalMinutes = 0;
            foreach ($day['projects'] as $projectId => $minutes) {
                if (isset($authorizedProjects[(int)$projectId])) $visible[$projectId] = $minutes;
                else $externalMinutes += $minutes;
            }
            $day['projects'] = $visible;
            $day['external_load_minutes'] = $externalMinutes;
        }
        unset($day);
        return $days;
    }

    /** @return list<array{string,int,DateTimeImmutable,DateTimeImmutable}> */
    private static function split(array $row, DateTimeImmutable $from, DateTimeImmutable $end): array
    {
        $utc = new DateTimeZone('UTC');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$row['starts_at'], $utc);
        $finish = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$row['ends_at'], $utc);
        if (!$start || !$finish || $finish <= $start) throw new InvalidArgumentException('INVALID_INZET_INTERVAL');
        $cursor = $start > $from ? $start : $from;
        $limit = $finish < $end ? $finish : $end;
        $result = [];
        while ($cursor < $limit) {
            $midnight = $cursor->setTime(0,0)->modify('+1 day');
            $stop = $limit < $midnight ? $limit : $midnight;
            $seconds = $stop->getTimestamp() - $cursor->getTimestamp();
            if ($seconds % 60 !== 0) throw new InvalidArgumentException('INZET_NOT_MINUTE_ALIGNED');
            $result[] = [$cursor->format('Y-m-d'),intdiv($seconds,60),$cursor,$stop];
            $cursor = $stop;
        }
        return $result;
    }
}
