<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Inzet/OfficeInzetOvertimePolicy.php';

use Brebo\\Office\\Inzet\\OfficeInzetOvertimePolicy as Policy;

$zone = new DateTimeZone('Europe/Brussels');
$now = new DateTimeImmutable('2026-12-14 07:00:00', $zone);
[$day, $end] = Policy::validateGrant('2026-12-14', '20:00', $now);
if ($end->format('Y-m-d H:i') !== '2026-12-14 20:00') throw new RuntimeException('Valid future cutoff rejected');

foreach ([
    ['2026-12-13', '20:00', $now],
    ['2026-12-14', '20:00', new DateTimeImmutable('2026-12-14 18:00:00', $zone)],
    ['2026-12-14', '18:00', $now],
    ['2026-12-14', '24:00', $now],
] as [$date, $until, $clock]) {
    try { Policy::validateGrant($date, $until, $clock); throw new RuntimeException('Invalid grant accepted'); }
    catch (RuntimeException $e) {
        if ($e->getMessage() === 'Invalid grant accepted') throw $e;
    }
}

$standard = new DateTimeImmutable('2026-12-14 18:00:00', $zone);
$grant = new DateTimeImmutable('2026-12-14 20:00:00', $zone);
$next = new DateTimeImmutable('2026-12-15 00:00:00', $zone);
if (Policy::effectiveEnd($standard, $grant, $next) != $grant) throw new RuntimeException('Valid grant not applied');
if (Policy::effectiveEnd($standard, null, $next) != $standard) throw new RuntimeException('Revocation did not fall back to 18:00');
if (Policy::effectiveEnd($standard, new DateTimeImmutable('2026-12-15 00:00:00', $zone), $next) != $standard) throw new RuntimeException('Cross-midnight grant accepted');

$start = new DateTimeImmutable('2026-12-14 17:00:00', $zone);
$afterCutoff = new DateTimeImmutable('2026-12-14 20:30:00', $zone);
if (Policy::elapsed($start, $afterCutoff, $standard) !== 3600) throw new RuntimeException('Elapsed time exceeded revoked cutoff');
if (Policy::elapsed($start, new DateTimeImmutable('2026-12-14 17:30:00', $zone), $standard) !== 1800) throw new RuntimeException('Live elapsed time incorrect');
echo "OnSite overtime policy boundaries OK\\n";
