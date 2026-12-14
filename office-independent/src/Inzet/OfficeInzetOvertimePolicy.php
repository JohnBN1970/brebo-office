<?php
declare(strict_types=1);

namespace Brebo\\Office\\Inzet;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

/** Shared, deterministic overtime-window rules for CompanyControl and OnSite. */
final class OfficeInzetOvertimePolicy
{
    public const TIMEZONE = 'Europe/Brussels';
    public const STANDARD_END = '18:00';

    public static function validateGrant(string $date, string $until, DateTimeImmutable $now): array
    {
        $zone = new DateTimeZone(self::TIMEZONE);
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $zone);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date . ' ' . $until, $zone);
        if (!$day || $day->format('Y-m-d') !== $date || !$end
            || $end->format('Y-m-d H:i') !== $date . ' ' . $until
            || $end <= $day->setTime(18, 0) || $end >= $day->modify('+1 day')) {
            throw new RuntimeException('Overtime end must be after 18:00 on the selected workday');
        }
        $localNow = $now->setTimezone($zone);
        if ($day->format('Y-m-d') < $localNow->format('Y-m-d')
            || ($day->format('Y-m-d') === $localNow->format('Y-m-d') && $localNow >= $day->setTime(18, 0))) {
            throw new RuntimeException('Overtime must be authorized before the overtime window; backdated grants are prohibited');
        }
        return [$day, $end];
    }

    public static function effectiveEnd(DateTimeImmutable $standardEnd, ?DateTimeImmutable $grantEnd, DateTimeImmutable $nextDay): DateTimeImmutable
    {
        if ($grantEnd === null || $grantEnd <= $standardEnd || $grantEnd >= $nextDay) {
            return $standardEnd;
        }
        return $grantEnd;
    }

    public static function elapsed(DateTimeImmutable $start, DateTimeImmutable $asOf, DateTimeImmutable $cutoff): int
    {
        $end = $asOf < $cutoff ? $asOf : $cutoff;
        return max(0, $end->getTimestamp() - $start->getTimestamp());
    }
}
