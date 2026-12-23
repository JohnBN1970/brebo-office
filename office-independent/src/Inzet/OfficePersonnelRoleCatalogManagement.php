<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;

require_once __DIR__.'/OfficePersonnelRoles.php';
require_once __DIR__.'/../Approval/OfficeTestSiteAdministratorAccess.php';

final class OfficePersonnelRoleCatalogManagement
{
    public function __construct(private PDO $db)
    {
    }

    public function save(
        ?int $roleId,
        string $operatorId,
        string $code,
        string $label,
        int $sortOrder,
        bool $active
    ): int {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            throw new DomainException('Role management unavailable');
        }

        $access = new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
            $this->db
        );

        if (!$access->isAuthorized($operatorId,true)) {
            throw new DomainException('Role management denied');
        }

        $definition = OfficePersonnelRoles::validateDefinition(
            $code,$label,$sortOrder
        );

        $definition['active'] = (int)$active;

        $this->db->beginTransaction();

        try {
            $before = null;

            if ($roleId === null) {
                $q = $this->db->prepare(
                    'INSERT INTO office_personnel_roles
                     (code,label,sort_order,active)
                     VALUES (?,?,?,?)'
                );

                $q->execute(array_values($definition));

                $roleId = (int)$this->db->lastInsertId();

            } else {
                $q = $this->db->prepare(
                    'SELECT code,label,sort_order,active
                     FROM office_personnel_roles
                     WHERE id=? FOR UPDATE'
                );

                $q->execute([$roleId]);
                $before = $q->fetch(PDO::FETCH_ASSOC);

                if (!$before) {
                    throw new DomainException('Role unavailable');
                }

                if ($before['code'] !== $definition['code']) {
                    throw new DomainException('Role code is permanent');
                }

                $before['sort_order'] = (int)$before['sort_order'];
                $before['active'] = (int)$before['active'];

                if ($before === $definition) {
                    $this->db->commit();
                    return $roleId;
                }

                $q = $this->db->prepare(
                    'UPDATE office_personnel_roles
                     SET label=?,sort_order=?,active=?
                     WHERE id=?'
                );

                $q->execute([
                    $definition['label'],
                    $definition['sort_order'],
                    $definition['active'],
                    $roleId
                ]);
            }

            $history = $this->db->prepare(
                'INSERT INTO office_personnel_role_catalog_history
                 (role_id,operator_id,previous_definition,
                  new_definition,created_at)
                 VALUES (?,?,?,?,UTC_TIMESTAMP())'
            );

            $history->execute([
                $roleId,
                $operatorId,
                $before === null
                    ? null
                    : json_encode($before,JSON_THROW_ON_ERROR),
                json_encode($definition,JSON_THROW_ON_ERROR)
            ]);

            $this->db->commit();

            return $roleId;

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
