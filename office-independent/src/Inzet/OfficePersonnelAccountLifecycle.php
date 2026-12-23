<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use RuntimeException;

require_once dirname(__DIR__)
    .'/Approval/OfficeTestSiteAdministratorAccess.php';

require_once __DIR__.'/OfficePersonnelAccountAudit.php';

final class OfficePersonnelAccountLifecycle
{
    public function __construct(private PDO $db)
    {
    }

    public function change(
        int $personId,
        string $actorId,
        string $action,
        string $reason
    ): bool {
        $reason = trim($reason);

        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
            || $personId < 1
            || !ctype_digit($actorId)
            || (int)$actorId < 1
            || !in_array($action,['block','reactivate'],true)
            || $reason === ''
            || mb_strlen($reason) > 255
        ) {
            throw new DomainException('Ongeldige aanvraag.');
        }

        if (!(new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
            $this->db
        ))->isAuthorized($actorId,true)) {
            throw new DomainException('Alleen sitebeheerder.');
        }

        if ($this->db->inTransaction()) {
            throw new DomainException('Ongeldige transactie.');
        }

        $this->db->beginTransaction();

        try {
            $q = $this->db->prepare(
                'SELECT a.id,a.active,a.password_hash,
                        p.active AS person_active
                 FROM office_account_personnel_links l
                 JOIN office_operator_accounts a
                   ON a.id=l.operator_id
                 JOIN office_inzet_people p
                   ON p.id=l.person_id
                 WHERE l.person_id=?
                 FOR UPDATE'
            );

            $q->execute([$personId]);

            $account = $q->fetch(PDO::FETCH_ASSOC);

            if (!$account) {
                throw new DomainException('Geen gekoppeld account.');
            }

            $accountId = (int)$account['id'];

            if ($accountId === (int)$actorId) {
                throw new DomainException(
                    'Eigen account wijzigen is niet toegestaan.'
                );
            }

            $admin = $this->db->prepare(
                'SELECT operator_id
                 FROM office_test_site_administrators
                 WHERE operator_id=?
                 FOR UPDATE'
            );

            $admin->execute([$accountId]);

            if ($admin->fetchColumn() !== false) {
                throw new DomainException(
                    'Beheerdersaccounts vereisen afzonderlijk beheer.'
                );
            }

            $before = (int)$account['active'];
            $after = $action === 'block' ? 0 : 1;

            if ($before === $after) {
                $this->db->commit();
                return false;
            }

            if ($after === 1 && (
                (int)$account['person_active'] !== 1
                || empty($account['password_hash'])
            )) {
                throw new DomainException(
                    'Dit account kan niet worden heractiveerd.'
                );
            }

            $update = $this->db->prepare(
                'UPDATE office_operator_accounts
                 SET active=?
                 WHERE id=? AND active=?'
            );

            $update->execute([$after,$accountId,$before]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException(
                    'Accountstatus gewijzigd door een ander proces.'
                );
            }

            $sessions = $this->db->prepare(
                'UPDATE office_operator_sessions
                 SET revoked_at=UTC_TIMESTAMP()
                 WHERE operator_id=?
                   AND revoked_at IS NULL'
            );

            $sessions->execute([$accountId]);

            $revoked = $sessions->rowCount();

            $history = $this->db->prepare(
                'INSERT INTO
                 office_personnel_account_lifecycle_history
                 (person_id,operator_id,actor_operator_id,
                  previous_active,new_active,reason,
                  revoked_sessions,created_at)
                 VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP())'
            );

            $history->execute([
                $personId,
                $accountId,
                (int)$actorId,
                $before,
                $after,
                $reason,
                $revoked
            ]);

            OfficePersonnelAccountAudit::record(
                $this->db,
                $personId,
                $accountId,
                (int)$actorId,
                $after === 1
                    ? 'account_reactivated'
                    : 'account_deactivated'
            );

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
