<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use RuntimeException;
use Throwable;

require_once __DIR__.'/OfficePersonnelAccountAudit.php';
require_once __DIR__.'/OfficePersonnelInvitationPolicy.php';

final class OfficePersonnelAccountActivation
{
    public function __construct(private PDO $db)
    {
    }

    public function activate(
        string $token,
        string $password,
        string $confirmation
    ): void {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
            || getenv('OFFICE_TEST_PERSONNEL_ACCOUNT_ACTIVATION_ENABLED')
                !== 'enabled'
        ) {
            throw new DomainException('Activering niet beschikbaar.');
        }

        if (!preg_match('/\A[a-f0-9]{64}\z/D',$token)) {
            throw new DomainException('Ongeldige uitnodiging.');
        }

        if (
            strlen($password) < 12
            || strlen($password) > 72
            || str_contains($password,"\0")
            || !hash_equals($password,$confirmation)
        ) {
            throw new DomainException(
                'Gebruik een overeenkomend wachtwoord van 12 tot 72 bytes.'
            );
        }

        $tokenHash = hash('sha256',$token);

        $probe = $this->db->prepare(
            "SELECT id
             FROM office_personnel_account_invitations
             WHERE token_hash=?
               AND status='sent'
               AND accepted_at IS NULL
               AND expires_at>UTC_TIMESTAMP()"
        );

        $probe->execute([$tokenHash]);

        if (!$probe->fetchColumn()) {
            throw new DomainException('Uitnodiging ongeldig of verlopen.');
        }

        $passwordHash = password_hash($password,PASSWORD_DEFAULT);

        $this->db->beginTransaction();

        try {
            $q = $this->db->prepare(
                "SELECT i.id,
                        i.person_id,
                        i.operator_id
                 FROM office_personnel_account_invitations i
                 JOIN office_account_personnel_links l
                   ON l.person_id=i.person_id
                  AND l.operator_id=i.operator_id
                 JOIN office_operator_accounts a
                   ON a.id=i.operator_id
                 JOIN office_inzet_people p
                   ON p.id=i.person_id
                 JOIN office_inzet_personnel_details d
                   ON d.person_id=p.id
                 WHERE i.token_hash=?
                   AND i.status='sent'
                   AND i.accepted_at IS NULL
                   AND i.expires_at>UTC_TIMESTAMP()
                   AND p.active=1
                   AND a.active=0
                   AND a.password_hash IS NULL
                   AND LOWER(a.username)=LOWER(i.email)
                   AND LOWER(d.email)=LOWER(i.email)
                 FOR UPDATE"
            );

            $q->execute([$tokenHash]);

            $invitation = $q->fetch(PDO::FETCH_ASSOC);

            if (!$invitation) {
                throw new DomainException(
                    'Uitnodiging ongeldig of verlopen.'
                );
            }

            $accountId = (int)$invitation['operator_id'];

            $update = $this->db->prepare(
                'UPDATE office_operator_accounts
                 SET password_hash=?,active=1
                 WHERE id=?
                   AND active=0
                   AND password_hash IS NULL'
            );

            $update->execute([$passwordHash,$accountId]);

            if ($update->rowCount() !== 1) {
                throw new RuntimeException('Activering niet uitgevoerd.');
            }

            $consume = $this->db->prepare(
                "UPDATE office_personnel_account_invitations
                 SET status='accepted',
                     accepted_at=UTC_TIMESTAMP()
                 WHERE id=?
                   AND token_hash=?
                   AND status='sent'
                   AND accepted_at IS NULL"
            );

            $consume->execute([
                (int)$invitation['id'],
                $tokenHash
            ]);

            if ($consume->rowCount() !== 1) {
                throw new RuntimeException('Uitnodiging reeds verwerkt.');
            }

            OfficePersonnelAccountAudit::record(
                $this->db,
                (int)$invitation['person_id'],
                $accountId,
                null,
                'account_activated'
            );

            $this->db->commit();

        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $error;
        }
    }
}
