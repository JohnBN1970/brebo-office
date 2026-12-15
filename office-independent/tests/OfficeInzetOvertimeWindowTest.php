<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Inzet/OfficeInzetOvertimeWindow.php';

use Brebo\Office\Inzet\OfficeInzetOvertimeWindow;

$day = new DateTimeImmutable('2026-12-15 12:00:00', new DateTimeZone('Europe/Brussels'));
$check = static function (array $grants, string $expected, bool $overtime) use ($day): void {
    $result = OfficeInzetOvertimeWindow::resolve($day, '18:00', $grants);
    if ($result['end_label'] !== $expected || $result['overtime'] !== $overtime) {
        throw new RuntimeException('Unexpected overtime policy projection');
    }
};
$check([], '18:00', false);
$check([['scope'=>'team','end'=>'20:00']], '20:00', true);
$check([['scope'=>'team','end'=>'20:00'],['scope'=>'individual','end'=>'19:00']], '19:00', true);
$check([['scope'=>'individual','end'=>'21:00'],['scope'=>'team','end'=>'20:00']], '21:00', true);
foreach ([
    [['scope'=>'team','end'=>'17:00']],
    [['scope'=>'team','end'=>'25:00']],
    [['scope'=>'other','end'=>'20:00']],
    [['scope'=>'individual','end'=>'20:00'],['scope'=>'individual','end'=>'21:00']]
] as $grants) {
    try {
        OfficeInzetOvertimeWindow::resolve($day, '18:00', $grants);
    } catch (DomainException $expected) {
        continue;
    }
    throw new RuntimeException('Invalid grant was accepted');
}
// An overtime grant cannot silently cross midnight or use a DST-skipped local time.
$dstDay = new DateTimeImmutable('2027-03-28 12:00:00', new DateTimeZone('Europe/Brussels'));
try {
    OfficeInzetOvertimeWindow::resolve($dstDay, '02:30', []);
    throw new RuntimeException('Nonexistent DST local time accepted');
} catch (DomainException $expected) {
    // Correct: clocks jump from 01:59 to 03:00.
}
$check([['scope'=>'team','end'=>'23:59']], '23:59', true);
echo "OnSite overtime window assertions PASS\n";
