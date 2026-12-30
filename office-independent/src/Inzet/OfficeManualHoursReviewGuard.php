<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use DateTimeImmutable;
use DateTimeZone;

require_once __DIR__.'/OfficeOnSiteFourEyesGuard.php';
require_once __DIR__.'/OfficeManualHoursOverlapGuard.php';
require_once __DIR__.'/OfficeManualHoursPolicy.php';

final class OfficeManualHoursReviewGuard
{
    public function __construct(private PDO $db) {}

    public static function assertIndependent(PDO $db,string $reviewer,int $person,string $creator): void
    {
        if ($reviewer===$creator) throw new DomainException('Eigen registratie beoordelen niet toegestaan');
        (new OfficeOnSiteFourEyesGuard($db))->assertIndependent($reviewer,$person);
        $q=$db->prepare('SELECT 1 FROM office_account_personnel_links r
            JOIN office_account_personnel_links c ON c.person_id=r.person_id
            WHERE r.operator_id=? AND c.operator_id=? LIMIT 1');
        $q->execute([$reviewer,$creator]);
        if ($q->fetchColumn()) throw new DomainException('Dezelfde persoon kan niet via een ander account beoordelen');
    }

    public function verify(
        int $id,
        string $reviewer,
        int $revision,
        bool $approval = true
    ): array {
        if (!$this->db->inTransaction()) {
            throw new \LogicException(
                'Approval transaction required'
            );
        }

        if ($id < 1 || $revision < 1 ||
            $reviewer === '' || strlen($reviewer) > 128) {
            throw new DomainException('Ongeldige beoordeling');
        }

        $q = $this->db->prepare(
            'SELECT person_id
             FROM office_inzet_manual_hours
             WHERE id=?'
        );

        $q->execute([$id]);
        $person = (int)$q->fetchColumn();

        if ($person < 1) {
            throw new DomainException('Registratie ontbreekt');
        }

        $q = $this->db->prepare(
            'SELECT id FROM office_inzet_people WHERE id=?'.($approval?' AND active=1':'').' FOR UPDATE'
        );

        $q->execute([$person]);

        if (!$q->fetchColumn()) {
            throw new DomainException('Medewerker niet actief');
        }

        $q = $this->db->prepare(
            'SELECT * FROM office_inzet_manual_hours
             WHERE id=? FOR UPDATE'
        );

        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);

        if (!$row ||
            (int)$row['person_id'] !== $person ||
            $row['status'] !== 'pending' ||
            (int)$row['revision'] !== $revision) {
            throw new DomainException(
                'Registratie gewijzigd of reeds beoordeeld'
            );
        }

        if ($row['created_by'] === $reviewer) {
            throw new DomainException(
                'Eigen invoer goedkeuren niet toegestaan'
            );
        }

        self::assertIndependent($this->db,$reviewer,$person,(string)$row['created_by']);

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

        $q->execute([$row['project_id'],$reviewer]);

        if (!$q->fetchColumn()) {
            throw new DomainException(
                'Geen goedkeuringsrechten'
            );
        }

        // Rejection must remain possible for an invalid/overlapping registration,
        // but never bypass the reviewer, pending revision, or project ACL.
        if (!$approval) return $row;

        $q = $this->db->prepare(
            'SELECT 1 FROM office_inzet_project_team
             WHERE project_id=? AND person_id=?
             FOR UPDATE'
        );

        $q->execute([$row['project_id'],$person]);

        if (!$q->fetchColumn()) {
            throw new DomainException(
                'Medewerker niet in projectteam'
            );
        }

        $utc = new DateTimeZone('UTC');

        $start = (new DateTimeImmutable(
            $row['started_at_utc'],$utc
        ))->getTimestamp();

        $end = (new DateTimeImmutable(
            $row['ended_at_utc'],$utc
        ))->getTimestamp();

        $local=new DateTimeZone('Europe/Brussels');
        if ((new DateTimeImmutable('@'.$start))->setTimezone($local)->format('Y-m-d') !== $row['work_date']
            || (new DateTimeImmutable('@'.($end-1)))->setTimezone($local)->format('Y-m-d') !== $row['work_date']) {
            throw new DomainException('Werkdatum komt niet overeen');
        }
        if ($end > time()) {
            throw new DomainException('Toekomstige uren');
        }

        $calculation = OfficeManualHoursPolicy::calculate(
            $start,$end,(int)$row['pause_minutes']
        );

        if ($calculation['net_seconds'] !==
            (int)$row['net_seconds']) {
            throw new DomainException(
                'Urenberekening komt niet overeen'
            );
        }

        (new OfficeManualHoursOverlapGuard($this->db))
            ->assertNoOnSiteOverlap($person,$start,$end);

        $q = $this->db->prepare(
            "SELECT id FROM office_inzet_manual_hours
             WHERE person_id=?
               AND id<>?
               AND status IN ('pending','approved')
               AND started_at_utc<?
               AND ended_at_utc>?
             LIMIT 1 FOR UPDATE"
        );

        $q->execute([
            $person,
            $id,
            $row['ended_at_utc'],
            $row['started_at_utc']
        ]);

        if ($q->fetchColumn()) {
            throw new DomainException(
                'Overlappende handmatige registratie'
            );
        }

        return $row;
    }
}
