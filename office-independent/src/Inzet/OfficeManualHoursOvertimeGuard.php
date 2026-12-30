<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__.'/OfficeInzetLiveClock.php';
require_once __DIR__.'/OfficeInzetOvertimeWindow.php';

final class OfficeManualHoursOvertimeGuard
{
    public function __construct(private PDO $db) {}

    public function verify(
        array $registration,
        array $allocation
    ): array {
        if (!$this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction required'
            );
        }

        if ($allocation['overtime_seconds'] === 0) {
            return [];
        }

        $q = $this->db->prepare(
            "SELECT scope,
                    TIME_FORMAT(end_time,'%H:%i') AS end_label,
                    revision
             FROM office_inzet_overtime_grants
             WHERE project_id=?
               AND person_id=?
               AND work_date=?
               AND revoked_at IS NULL
             FOR UPDATE"
        );

        $q->execute([
            $registration['project_id'],
            $registration['person_id'],
            $registration['work_date']
        ]);

        $grants = array_map(static fn(array $grant): array => [
            'scope'=>$grant['scope'],'end'=>$grant['end_label'],'revision'=>(int)$grant['revision']
        ],$q->fetchAll(PDO::FETCH_ASSOC));

        if (!$grants) {
            throw new DomainException(
                'Overwerk is nog niet vrijgegeven'
            );
        }

        $day = new DateTimeImmutable(
            $registration['work_date'],
            new DateTimeZone('Europe/Brussels')
        );

        $standard = OfficeInzetLiveClock::dayWindow($day);

        $window = OfficeInzetOvertimeWindow::resolve(
            $day,
            $standard['end_label'],
            $grants
        );

        $actualEnd = new DateTimeImmutable(
            $registration['ended_at_utc'],
            new DateTimeZone('UTC')
        );

        if (!$window['overtime'] ||
            $actualEnd->getTimestamp() > $window['end']) {
            throw new DomainException(
                'Uren vallen buiten de overwerkvrijgave'
            );
        }

        return [
            'authorized_end' => $window['end_label'],
            'grants' => $grants
        ];
    }
}
