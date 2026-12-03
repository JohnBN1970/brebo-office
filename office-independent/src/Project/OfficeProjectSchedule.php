<?php
declare(strict_types=1);
namespace Brebo\Office\Project;

use DateTimeImmutable;
use InvalidArgumentException;

/** Pure finish-to-start scheduler, inclusive working-day durations. */
final class OfficeProjectSchedule
{
    public static function calculate(string $start, array $activities, array $holidays = []): array
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $start);
        if (!$date || $date->format('Y-m-d') !== $start) {
            throw new InvalidArgumentException('INVALID_START');
        }
        $closed = array_fill_keys($holidays, true);
        $dates = [];
        $cursor = $date;
        $day = static function (int $index) use (&$dates, &$cursor, $closed): string {
            while (count($dates) <= $index) {
                $key = $cursor->format('Y-m-d');
                if ((int)$cursor->format('N') <= 5 && !isset($closed[$key])) {
                    $dates[] = $key;
                }
                $cursor = $cursor->modify('+1 day');
            }
            return $dates[$index];
        };
        $nodes = [];
        foreach ($activities as $a) {
            $id = $a['id'] ?? null;
            $duration = $a['duration'] ?? null;
            if (!is_int($id) || $id <= 0 || isset($nodes[$id]) || !is_int($duration) || $duration < 1 || $duration > 3650 || !is_array($a['predecessors'] ?? [])) {
                throw new InvalidArgumentException('INVALID_ACTIVITY');
            }
            $nodes[$id] = ['duration'=>$duration, 'predecessors'=>$a['predecessors'] ?? []];
        }
        $order = [];
        $visiting = [];
        $early = [];
        $visit = static function (int $id) use (&$visit, &$order, &$visiting, &$early, $nodes): void {
            if (isset($early[$id])) return;
            if (isset($visiting[$id])) throw new InvalidArgumentException('CYCLIC_DEPENDENCY');
            $visiting[$id] = true;
            $offset = 0;
            foreach ($nodes[$id]['predecessors'] as $p) {
                if (!is_int($p) || !isset($nodes[$p])) throw new InvalidArgumentException('UNKNOWN_PREDECESSOR');
                $visit($p);
                $offset = max($offset, $early[$p]['finish']);
            }
            $early[$id] = ['start'=>$offset, 'finish'=>$offset+$nodes[$id]['duration']];
            $order[] = $id;
            unset($visiting[$id]);
        };
        foreach (array_keys($nodes) as $id) $visit($id);
        $end = 0;
        foreach ($early as $e) $end = max($end, $e['finish']);
        $late = array_fill_keys(array_keys($nodes), $end);
        $result = [];
        foreach (array_reverse($order) as $id) {
            $ls = $late[$id]-$nodes[$id]['duration'];
            $float = $ls-$early[$id]['start'];
            $result[$id] = [
                'planned_start'=>$day($early[$id]['start']),
                'planned_end'=>$day($early[$id]['finish']-1),
                'total_float_days'=>$float,
                'critical'=>$float === 0,
            ];
            foreach ($nodes[$id]['predecessors'] as $p) $late[$p] = min($late[$p], $ls);
        }
        return ['activities'=>$result, 'project_end'=>$end ? $day($end-1) : null];
    }
}
