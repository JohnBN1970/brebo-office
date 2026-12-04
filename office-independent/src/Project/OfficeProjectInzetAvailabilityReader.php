<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Read-only availability projection. Caller must enforce personnel read ACL.
 * Only explicitly configured availability kinds count as working capacity.
 * Unknown kinds never silently create capacity.
 */
final class OfficeProjectInzetAvailabilityReader
{
    public function __construct(private PDO $db) {}

    /** @return list<array{person_id:int,date:string,minutes:int}> */
    public function read(string $fromDate, string $throughDate, array $allowedKinds = ['available']): array
    {
        $utc = new DateTimeZone('UTC');
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $utc);
        $through = DateTimeImmutable::createFromFormat('!Y-m-d', $throughDate, $utc);
        if (!$from || !$through || $from->format('Y-m-d') !== $fromDate
            || $through->format('Y-m-d') !== $throughDate || $through < $from
            || $through->diff($from)->days > 366 || !$allowedKinds) {
            throw new InvalidArgumentException('INVALID_AVAILABILITY_RANGE');
        }
        foreach ($allowedKinds as $kind) {
            if (!is_string($kind) || !preg_match('/^[a-z_]{1,32}$/D', $kind)) {
                throw new InvalidArgumentException('INVALID_AVAILABILITY_KIND');
            }
        }
        $end = $through->modify('+1 day');
        $stmt = $this->db->prepare('SELECT id, person_id, starts_at, ends_at, availability_kind
            FROM office_inzet_availability WHERE starts_at < ? AND ends_at > ?
            ORDER BY person_id, starts_at, id');
        $stmt->execute([$end->format('Y-m-d H:i:s'), $from->format('Y-m-d H:i:s')]);
        $daily = [];
        $intervals = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $record) {
            if (!in_array($record['availability_kind'], $allowedKinds, true)) continue;
            $person = (int)$record['person_id'];
            if ($person < 1) throw new InvalidArgumentException('INVALID_AVAILABILITY_PERSON');
            $start = new DateTimeImmutable($record['starts_at'], $utc);
            $finish = new DateTimeImmutable($record['ends_at'], $utc);
            if ($finish <= $start) throw new InvalidArgumentException('INVALID_AVAILABILITY_INTERVAL');
            $start = $start > $from ? $start : $from;
            $finish = $finish < $end ? $finish : $end;
            $cursor = $start;
            while ($cursor < $finish) {
                $day = $cursor->format('Y-m-d');
                $midnight = $cursor->setTime(0, 0)->modify('+1 day');
                $stop = $finish < $midnight ? $finish : $midnight;
                $seconds = $stop->getTimestamp() - $cursor->getTimestamp();
                if ($seconds % 60 !== 0) throw new InvalidArgumentException('AVAILABILITY_NOT_MINUTE_ALIGNED');
                $key = $person.':'.$day;
                foreach ($intervals[$key] ?? [] as [$a, $b]) {
                    if ($cursor < $b && $stop > $a) throw new InvalidArgumentException('OVERLAPPING_AVAILABILITY');
                }
                $intervals[$key][] = [$cursor, $stop];
                $daily[$key] ??= ['person_id'=>$person,'date'=>$day,'minutes'=>0];
                $daily[$key]['minutes'] += intdiv($seconds, 60);
                if ($daily[$key]['minutes'] > 1440) throw new InvalidArgumentException('INVALID_DAILY_CAPACITY');
                $cursor = $stop;
            }
        }
        ksort($daily);
        return array_values($daily);
    }
}
