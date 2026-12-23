<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;

require_once __DIR__.'/OfficePersonnelPermissionCatalog.php';
require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

final class OfficePersonnelPermissionAdmin
{
    public function __construct(
        private readonly PDO $db
    ) {}

    public function change(
        string $actorId,
        int $personId,
        string $module,
        string $permission,
        string $action,
        string $reason
    ): bool {
        $reason = trim($reason);

        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            throw new DomainException('Onjuiste omgeving.');
        }

        if (
            !ctype_digit($actorId)
            || (int)$actorId < 1
            || $personId < 1
            || !OfficePersonnelPermissionCatalog::contains(
                $module,$permission
            )
            || !in_array($action,['grant','revoke'],true)
            || $reason === ''
            || mb_strlen($reason) > 255
        ) {
            throw new DomainException('Ongeldige aanvraag.');
        }

        if (!(new OfficeTestSiteAdministratorAccess(
            $this->db
        ))->isAuthorized($actorId,true)) {
            throw new DomainException('Alleen sitebeheerder.');
        }

        if ($this->db->inTransaction()) {
            throw new DomainException('Ongeldige transactie.');
        }

        $this->db->beginTransaction();

        try {
            $target = $this->db->prepare(
                'SELECT a.id
                 FROM office_account_personnel_links l
                 JOIN office_operator_accounts a
                   ON a.id=l.operator_id
                 JOIN office_inzet_people p
                   ON p.id=l.person_id
                 WHERE l.person_id=?
                   AND p.active=1 AND a.active=1
                 FOR UPDATE'
            );

            $target->execute([$personId]);
            $targetId = $target->fetchColumn();

            if ($targetId === false) {
                throw new DomainException(
                    'Geen actief gebruikersaccount.'
                );
            }

            if (!(new OfficeTestSiteAdministratorAccess(
                $this->db
            ))->isAuthorized($actorId,true)) {
                throw new DomainException('Geen beheerrecht.');
            }

            $current = $this->db->prepare(
                'SELECT operator_id
                 FROM office_module_permissions
                 WHERE operator_id=?
                   AND module=? AND permission=?
                 FOR UPDATE'
            );

            $args = [(string)$targetId,$module,$permission];
            $current->execute($args);
            $has = $current->fetchColumn() !== false;

            if (
                ($action === 'grant' && $has)
                || ($action === 'revoke' && !$has)
            ) {
                $this->db->commit();
                return false;
            }

            $sql = $action === 'grant'
                ? 'INSERT INTO office_module_permissions
                   (operator_id,module,permission)
                   VALUES (?,?,?)'
                : 'DELETE FROM office_module_permissions
                   WHERE operator_id=?
                     AND module=? AND permission=?';

            $stmt = $this->db->prepare($sql);
            $stmt->execute($args);

            if ($stmt->rowCount() !== 1) {
                throw new DomainException(
                    'Wijziging niet eenduidig uitgevoerd.'
                );
            }

            $audit = $this->db->prepare(
                'INSERT INTO office_personnel_permission_events
                 (actor_operator_id,target_operator_id,
                  person_id,module,permission,action,reason)
                 VALUES (?,?,?,?,?,?,?)'
            );

            $audit->execute([
                $actorId,$targetId,$personId,
                $module,$permission,$action,$reason
            ]);

            if ($module === 'projects'
                && $permission === 'create') {
                $legacy = $this->db->prepare(
                    'INSERT INTO
                     office_test_project_create_permission_events
                     (actor_operator_id,target_operator_id,
                      action,reason)
                     VALUES (?,?,?,?)'
                );
                $legacy->execute([
                    $actorId,$targetId,$action,$reason
                ]);
            }

            $this->db->commit();
            return true;

        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
