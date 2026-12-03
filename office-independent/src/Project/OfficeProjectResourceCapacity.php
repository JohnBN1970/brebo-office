<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use InvalidArgumentException;
use DateTimeImmutable;

final class OfficeProjectResourceCapacity
{
    /** Input: authoritative available minutes and planned assignment minutes per person/day. */
    public static function compare(array $availability, array $assignments): array
    {
        $days = [];
        $seen = [];
        foreach ($availability as $row) {
            $key = self::key($row);
            if (isset($days[$key])) throw new InvalidArgumentException('DUPLICATE_AVAILABILITY');
            $days[$key] = ['person_id'=>$row['person_id'],'date'=>$row['date'],'available_minutes'=>self::minutes($row),'planned_minutes'=>0,'projects'=>[]];
        }
        foreach ($assignments as $row) {
            $key = self::key($row);
            $id = $row['assignment_id'] ?? null;
            $project = $row['project_id'] ?? null;
            if (!is_int($id) || $id < 1 || isset($seen[$id]) || !is_int($project) || $project < 1) throw new InvalidArgumentException('INVALID_ASSIGNMENT');
            $seen[$id] = true;
            $minutes = self::minutes($row);
            $days[$key] ??= ['person_id'=>$row['person_id'],'date'=>$row['date'],'available_minutes'=>null,'planned_minutes'=>0,'projects'=>[]];
            $days[$key]['planned_minutes'] += $minutes;
            $days[$key]['projects'][$project] = ($days[$key]['projects'][$project] ?? 0) + $minutes;
        }
        foreach ($days as &$day) {
            $available = $day['available_minutes'];
            $day['overload_minutes'] = $available === null ? null : max(0,$day['planned_minutes']-$available);
            $day['status'] = $available === null ? 'availability_unknown' : ($day['overload_minutes'] > 0 ? 'overbooked' : 'within_capacity');
        }
        unset($day);
        ksort($days);
        return array_values($days);
    }

    private static function key(array $row): string
    {
        $person = $row['person_id'] ?? null;
        $date = $row['date'] ?? null;
        if (!is_int($person) || $person < 1 || !is_string($date)) throw new InvalidArgumentException('INVALID_PERSON_DAY');
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new InvalidArgumentException('INVALID_PERSON_DAY');
        return $person.':'.$date;
    }

    private static function minutes(array $row): int
    {
        $minutes = $row['minutes'] ?? null;
        if (!is_int($minutes) || $minutes < 0 || $minutes > 1440) throw new InvalidArgumentException('INVALID_MINUTES');
        return $minutes;
    }
}
