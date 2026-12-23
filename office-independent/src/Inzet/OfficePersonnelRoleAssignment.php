<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficePersonnelRoles.php';
require_once __DIR__.'/../Approval/OfficeTestSiteAdministratorAccess.php';

final class OfficePersonnelRoleAssignment
{
    public function __construct(private PDO $db)
    {
    }

    public function save(
        int $personId,
        string $operatorId,
        array $roles
    ): void {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            throw new DomainException('Role assignment unavailable');
        }

        $access = new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
            $this->db
        );

        if (!$access->isAuthorized($operatorId, true)) {
            throw new DomainException('Role assignment denied');
        }

        $roles = OfficePersonnelRoles::normalize($roles);
        sort($roles);


        $ownsTransaction = !$this->db->inTransaction();

        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }


        try {
            $person = $this->db->prepare(
                'SELECT id FROM office_inzet_people
                 WHERE id=? AND active=1 FOR UPDATE'
            );

            $person->execute([$personId]);

            if ($person->fetchColumn() === false) {
                throw new DomainException('Employee unavailable');
            }

            $previous = $this->db->prepare(
                'SELECT role_id
                 FROM office_personnel_role_links
                 WHERE person_id=?
                 ORDER BY role_id FOR UPDATE'
            );

            $previous->execute([$personId]);

            $before = array_map(
                'intval',
                $previous->fetchAll(PDO::FETCH_COLUMN)
            );

            $available = $this->db->prepare(
                'SELECT id FROM office_personnel_roles
                 WHERE id=? AND active=1 FOR UPDATE'
            );


            $inactive = $this->db->prepare(
                'SELECT l.role_id
                 FROM office_personnel_role_links l
                 JOIN office_personnel_roles r ON r.id=l.role_id
                 WHERE l.person_id=? AND r.active=0
                 FOR UPDATE'
            );

            $inactive->execute([$personId]);

            $historicalRoles = array_map(
                'intval',
                $inactive->fetchAll(PDO::FETCH_COLUMN)
            );

            $roles = array_values(array_unique(
                array_merge($roles,$historicalRoles)
            ));

            sort($roles);

            foreach (array_diff($roles,$historicalRoles) as $roleId) {

                $available->execute([$roleId]);

                if ($available->fetchColumn() === false) {
                    throw new DomainException('Role unavailable');
                }

                $available->closeCursor();
            }

            if ($before === $roles) {
                if ($ownsTransaction) { $this->db->commit(); }
                return;
            }

            $remove = $this->db->prepare(
                'DELETE FROM office_personnel_role_links
                 WHERE person_id=? AND role_id=?'
            );

            foreach (array_diff($before, $roles) as $roleId) {
                $remove->execute([$personId,$roleId]);
            }

            $insert = $this->db->prepare(
                'INSERT INTO office_personnel_role_links
                 (person_id,role_id,assigned_by_operator_id)
                 VALUES (?,?,?)'
            );

            foreach (array_diff($roles, $before) as $roleId) {
                $insert->execute([
                    $personId,$roleId,$operatorId
                ]);
            }

            $history = $this->db->prepare(
                'INSERT INTO office_personnel_role_history
                 (person_id,operator_id,previous_roles,
                  new_roles,created_at)
                 VALUES (?,?,?,?,UTC_TIMESTAMP())'
            );

            $history->execute([
                $personId,
                $operatorId,
                json_encode($before,JSON_THROW_ON_ERROR),
                json_encode($roles,JSON_THROW_ON_ERROR)
            ]);

            if ($ownsTransaction) { $this->db->commit(); }

        } catch (\Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
