<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use Throwable;

require_once __DIR__.'/OfficePersonnelInvitationToken.php';
require_once __DIR__.'/OfficePersonnelAccountAudit.php';
require_once __DIR__.'/OfficePersonnelAccountReadiness.php';

final class OfficePersonnelInvitationReservation
{
    public function __construct(private PDO $db)
    {
    }

    public function reserve(
        int $personId,
        string $operatorId
    ): array {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
            || getenv('OFFICE_TEST_PERSONNEL_INVITATION_MAIL_ENABLED')
                !== 'enabled'
            || getenv('OFFICE_TEST_PERSONNEL_ACCOUNT_ACTIVATION_ENABLED')
                !== 'enabled'
        ) {
            throw new DomainException('Uitnodigingen niet beschikbaar.');
        }

        require_once dirname(__DIR__)
            .'/Approval/OfficeTestSiteAdministratorAccess.php';

        $access = new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess(
            $this->db
        );

        if (!$access->isAuthorized($operatorId,true)) {
            throw new DomainException('Geen bevoegdheid.');
        }

        $this->db->beginTransaction();

        try {
            $q = $this->db->prepare(
                'SELECT p.id AS person_id,
                        a.id AS operator_id,
                        a.username,
                        d.email
                 FROM office_inzet_people p
                 JOIN office_account_personnel_links l
                   ON l.person_id=p.id
                 JOIN office_operator_accounts a
                   ON a.id=l.operator_id
                 JOIN office_inzet_personnel_details d
                   ON d.person_id=p.id
                 WHERE p.id=?
                   AND p.active=1
                   AND a.active=0
                   AND a.password_hash IS NULL
                 FOR UPDATE'
            );

            $q->execute([$personId]);

            $account = $q->fetch(PDO::FETCH_ASSOC);

            if (!$account) {
                throw new DomainException(
                    'Geen account beschikbaar voor eerste activering.'
                );
            }

            $email = strtolower(trim((string)$account['email']));

            if (
                !filter_var($email,FILTER_VALIDATE_EMAIL)
                || $email !== strtolower(trim((string)$account['username']))
            ) {
                throw new DomainException('E-mailadres komt niet overeen.');
            }

            $accountId = (int)$account['operator_id'];

            $q = $this->db->prepare(
                'SELECT id,status,accepted_at,
                        expires_at <= UTC_TIMESTAMP() AS expired
                 FROM office_personnel_account_invitations
                 WHERE person_id=? AND operator_id=?
                 ORDER BY id DESC LIMIT 1 FOR UPDATE'
            );

            $q->execute([$personId,$accountId]);

            $previous = $q->fetch(PDO::FETCH_ASSOC);

            if (!$previous || $previous['accepted_at'] !== null) {
                throw new DomainException('Geen geldige uitnodiging.');
            }

            $status = (string)$previous['status'];

            if (
                !in_array($status,['pending','failed'],true)
                && !($status === 'sent' && (int)$previous['expired'] === 1)
            ) {
                throw new DomainException(
                    'Uitnodiging is reeds actief of wordt verwerkt.'
                );
            }

            $token = bin2hex(random_bytes(32));
            $hash = hash('sha256',$token);

            $update = $this->db->prepare(
                "UPDATE office_personnel_account_invitations
                 SET token_hash=?,
                     email=?,
                     status='sending',
                     expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 48 HOUR),
                     sent_at=NULL
                 WHERE id=?"
            );

            $update->execute([
                $hash,
                $email,
                (int)$previous['id']
            ]);

            OfficePersonnelAccountAudit::record(
                $this->db,
                $personId,
                $accountId,
                (int)$operatorId,
                'invitation_reserved'
            );

            $this->db->commit();

            return [
                'invitation_id'=>(int)$previous['id'],
                'person_id'=>$personId,
                'operator_id'=>$accountId,
                'email'=>$email,
                'token'=>$token,
                'token_hash'=>$hash
            ];

        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }
}
