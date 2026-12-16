<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficeInzetStandardTime.php';

final class OfficeManualHoursDailyAllocation
{
    public function __construct(private PDO $db) {}

    public function calculate(
        int $person,
        string $date,
        int $netSeconds
    ): array {
        if (!$this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction required'
            );
        }

        if ($person < 1 ||
            $netSeconds < 1 ||
            $netSeconds > 86400 ||
            !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date) ||
            !checkdate(
                (int)substr($date,5,2),
                (int)substr($date,8,2),
                (int)substr($date,0,4)
            )) {
            throw new DomainException('Ongeldige dagregistratie');
        }

        $lock = $this->db->prepare(
            'SELECT id FROM office_inzet_people
             WHERE id=? AND active=1 FOR UPDATE'
        );

        $lock->execute([$person]);

        if (!$lock->fetchColumn()) {
            throw new DomainException('Medewerker niet actief');
        }

        $q = $this->db->prepare(
            'SELECT approved_seconds
             FROM office_inzet_approved_hours
             WHERE person_id=? AND work_date=?
             FOR UPDATE'
        );

        $q->execute([$person,$date]);

        $alreadyApproved = array_sum(
            array_map(
                'intval',
                $q->fetchAll(PDO::FETCH_COLUMN)
            )
        );

        if ($alreadyApproved + $netSeconds > 86400) {
            throw new DomainException(
                'Dagmaximum overschreden'
            );
        }

        $remaining = max(
            0,
            OfficeInzetStandardTime::DAY_SECONDS
                - $alreadyApproved
        );

        $regular = min($remaining,$netSeconds);

        return [
            'already_approved_seconds' => $alreadyApproved,
            'net_seconds' => $netSeconds,
            'regular_seconds' => $regular,
            'overtime_seconds' => $netSeconds-$regular,
            'requires_overtime_authorization' =>
                $netSeconds > $regular
        ];
    }
}
