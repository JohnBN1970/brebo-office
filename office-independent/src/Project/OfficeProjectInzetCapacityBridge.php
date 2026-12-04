<?php
declare(strict_types=1);

namespace Brebo\Office\Project;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Read-only bridge from native Office Inzet shifts to project capacity.
 * Availability must be supplied by a separately verified personnel calendar;
 * missing availability is deliberately reported as unknown, never assumed 8h.
 */
final class OfficeProjectInzetCapacityBridge
{
    public function __construct(private PDO $db) {}

    /**
     * @param list<array{person_id:int,date:string,minutes:int}> $verifiedAvailability
     * @return list<array<string,mixed>>
     */
    public function compare(string $fromDate, string $throughDate, array $verifiedAvailability = []): array
    {
        $utc = new DateTimeZone('UTC');
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $fromDate, $utc);
        $through = DateTimeImmutable::createFromFormat('!Y-m-d', $throughDate, $utc);
        if (!$from || !$through || $from->format('Y-m-d') !== $fromDate
            || $through->format('Y-m-d') !== $throughDate || $through < $from
            || $through->diff($from)->days > 366) {
            throw new InvalidArgumentException('INVALID_CAPACITY_RANGE');
        }
        $end = $through->modify('+1 day');
        $stmt = $this->db->prepare("SELECT id, project_id, person_id, starts_at, ends_at
            FROM office_inzet_shifts
            WHERE starts_at < ? AND ends_at > ?
              AND status NOT IN ('cancelled', 'canceled')
            ORDER BY person_id, starts_at, id");
        $stmt->execute([$end->format('Y-m-d H:i:s'), $from->format('Y-m-d H:i:s')]);
        $assignments = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $shift) {
            $start = new DateTimeImmutable($shift['starts_at'], $utc);
            $finish = new DateTimeImmutable($shift['ends_at'], $utc);
            if ($finish <= $start) throw new InvalidArgumentException('INVALID_SHIFT_INTERVAL');
            $cursor = $start > $from ? $start : $from;
            $limit = $finish < $end ? $finish : $end;
            while ($cursor < $limit) {
                $nextDay = $cursor->setTime(0, 0)->modify('+1 day');
                $stop = $limit < $nextDay ? $limit : $nextDay;
                $seconds = $stop->getTimestamp() - $cursor->getTimestamp();
                if ($seconds % 60 !== 0) throw new InvalidArgumentException('SHIFT_NOT_MINUTE_ALIGNED');
                $assignments[] = [
                    'assignment_id' => (int)$shift['id'] * 100000000 + (int)$cursor->format('Ymd'),
                    'project_id' => (int)$shift['project_id'],
                    'person_id' => (int)$shift['person_id'],
                    'date' => $cursor->format('Y-m-d'),
                    'minutes' => intdiv($seconds, 60),
                ];
                $cursor = $stop;
            }
        }
        require_once __DIR__ . '/OfficeProjectResourceCapacity.php';
        return OfficeProjectResourceCapacity::compare($verifiedAvailability, $assignments);
    }
}
