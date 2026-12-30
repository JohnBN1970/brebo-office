<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

require_once __DIR__.'/OfficeManualHoursPolicy.php';
require_once __DIR__.'/OfficeManualHoursOverlapGuard.php';

final class OfficeManualHoursService
{
    public function __construct(private PDO $db) {}

    private function assertAccess(
        string $operator,
        int $project
    ): void {
        $q = $this->db->prepare(
            "SELECT 1
             FROM office_project_memberships m
             JOIN office_operator_accounts a
               ON a.id=m.operator_id
             WHERE m.project_id=?
               AND m.operator_id=?
               AND m.permission='manage'
               AND a.active=1 FOR UPDATE"
        );

        $q->execute([$project,$operator]);

        if (!$q->fetchColumn()) {
            throw new DomainException('Geen projectrechten');
        }
    }

    private function parseTime(
        string $date,
        string $time
    ): DateTimeImmutable {
        $value = $date.' '.$time;
        $result = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i',
            $value,
            new DateTimeZone('Europe/Brussels')
        );

        if (!$result ||
            $result->format('Y-m-d H:i') !== $value) {
            throw new DomainException('Ongeldige datum of tijd');
        }

        return $result;
    }

    public function create(
        string $operator,
        int $project,
        int $person,
        string $date,
        string $startTime,
        string $endTime,
        int $pauseMinutes,
        string $reason
    ): int {
        $reason = trim($reason);

        if ($project < 1 || $person < 1 ||
            $operator === '' || strlen($operator) > 128 ||
            $reason === '' ||
            mb_strlen($reason) > 1000) {
            throw new DomainException('Onvolledige registratie');
        }

        $start = $this->parseTime($date,$startTime);
        $end = $this->parseTime($date,$endTime);

        if ($end->getTimestamp() > time()) {
            throw new DomainException(
                'Toekomstige uren niet toegestaan'
            );
        }

        $calculation = OfficeManualHoursPolicy::calculate(
            $start->getTimestamp(),
            $end->getTimestamp(),
            $pauseMinutes
        );

        $utc = new DateTimeZone('UTC');

        $from = $start->setTimezone($utc)
            ->format('Y-m-d H:i:s');

        $until = $end->setTimezone($utc)
            ->format('Y-m-d H:i:s');

        if ($this->db->inTransaction()) {
            throw new \LogicException('Registration transaction already active');
        }
        $this->db->beginTransaction();

        try {
            $this->assertAccess($operator,$project);

            $q = $this->db->prepare(
                'SELECT id FROM office_inzet_people
                 WHERE id=? AND active=1 FOR UPDATE'
            );

            $q->execute([$person]);

            if (!$q->fetchColumn()) {
                throw new DomainException(
                    'Medewerker niet beschikbaar'
                );
            }

            $team = $this->db->prepare(
                'SELECT 1 FROM office_inzet_project_team
                 WHERE project_id=? AND person_id=?
                 FOR UPDATE'
            );

            $team->execute([$project,$person]);

            if (!$team->fetchColumn()) {
                throw new DomainException(
                    'Medewerker behoort niet tot het projectteam'
                );
            }

            (new OfficeManualHoursOverlapGuard($this->db))
                ->assertNoOnSiteOverlap(
                    $person,
                    $start->getTimestamp(),
                    $end->getTimestamp()
                );

            $q = $this->db->prepare(
                "SELECT id
                 FROM office_inzet_manual_hours
                 WHERE person_id=?
                   AND status IN ('pending','approved')
                   AND started_at_utc < ?
                   AND ended_at_utc > ?
                 LIMIT 1 FOR UPDATE"
            );

            $q->execute([$person,$until,$from]);

            if ($q->fetchColumn()) {
                throw new DomainException(
                    'Overlappende urenregistratie'
                );
            }

            $q = $this->db->prepare(
                "INSERT INTO office_inzet_manual_hours
                 (project_id,person_id,work_date,
                  started_at_utc,ended_at_utc,
                  pause_minutes,net_seconds,
                  reason,status,created_by)
                 VALUES (?,?,?,?,?,?,?,?,'pending',?)"
            );

            $q->execute([
                $project,
                $person,
                $date,
                $from,
                $until,
                $pauseMinutes,
                $calculation['net_seconds'],
                $reason,
                $operator
            ]);

            $id = (int)$this->db->lastInsertId();

            $this->db->commit();

            return $id;

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
