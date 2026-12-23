<?php

declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use DomainException;
use RuntimeException;
use Brebo\Office\Approval\OfficeTestSiteAdministratorAccess;

require_once __DIR__.'/OfficePersonnelInvitationToken.php';
require_once __DIR__.'/OfficeInzetPersonnelProfileCsrf.php';
require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

final class OfficePersonnelAccountRegistration
{
    public function __construct(private readonly PDO $db) {}

    public function register(
        array $post,
        string $operatorId,
        string $sessionId,
        string $secret
    ): int {
        if (
            getenv('OFFICE_BASE_PATH') !== '/office-test'
            || $this->db->query('SELECT DATABASE()')->fetchColumn()
                !== 'brebo_office_test'
        ) {
            throw new DomainException('Office-test required');
        }

        if (!OfficeInzetPersonnelProfileCsrf::verify(
            $post['csrf_token'] ?? null,
            $sessionId,
            $secret
        )) {
            throw new DomainException('Invalid request token');
        }

        $access = new OfficeTestSiteAdministratorAccess($this->db);

        if (!$access->isAuthorized($operatorId, true)) {
            throw new DomainException('Access denied');
        }

        $personId = filter_var(
            $post['person_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($personId === false) {
            throw new DomainException('Invalid employee');
        }


        require_once __DIR__.'/OfficePersonnelAccountReadiness.php';

        if (!OfficePersonnelAccountReadiness::verify($this->db)) {
            throw new DomainException('Account registration unavailable');
        }

        $this->db->beginTransaction();

        try {
            $q = $this->db->prepare(
                'SELECT p.display_name, d.email
                 FROM office_inzet_people p
                 INNER JOIN office_inzet_personnel_details d
                    ON d.person_id=p.id
                 WHERE p.id=? AND p.active=1
                 FOR UPDATE'
            );

            $q->execute([$personId]);
            $person = $q->fetch(PDO::FETCH_ASSOC);
            $q->closeCursor();

            if (!$person) {
                throw new DomainException('Employee unavailable');
            }

            $email = strtolower(trim((string)$person['email']));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)
                || strlen($email) > 190) {
                throw new DomainException('Valid employee email required');
            }

            $q = $this->db->prepare(
                'SELECT operator_id
                 FROM office_account_personnel_links
                 WHERE person_id=?'
            );

            $q->execute([$personId]);

            if ($q->fetchColumn() !== false) {
                throw new DomainException('Employee already has an account');
            }

            $q->closeCursor();

            $q = $this->db->prepare(
                'SELECT id FROM office_operator_accounts
                 WHERE username=?'
            );

            $q->execute([$email]);

            if ($q->fetchColumn() !== false) {
                throw new DomainException('Account already exists');
            }

            $q->closeCursor();

            $q = $this->db->prepare(
                'INSERT INTO office_operator_accounts
                 (display_name,username,active,password_hash,can_edit_crm)
                 VALUES (?,?,0,NULL,0)'
            );

            $q->execute([$person['display_name'], $email]);

            $accountId = (int)$this->db->lastInsertId();

            if ($accountId < 1) {
                throw new RuntimeException('Account registration failed');
            }

            $q = $this->db->prepare(
                'INSERT INTO office_account_personnel_links
                 (operator_id,person_id,linked_by_operator_id)
                 VALUES (?,?,?)'
            );

            $q->execute([$accountId,$personId,$operatorId]);

            $invitation = OfficePersonnelInvitationToken::issue();

            $q = $this->db->prepare(
                "INSERT INTO office_personnel_account_invitations
                 (person_id,operator_id,email,token_hash,status,
                  created_by_operator_id,expires_at)
                 VALUES (?,?,?,?,'pending',?,?)"
            );

            $q->execute([
                $personId,
                $accountId,
                $email,
                $invitation['token_hash'],
                $operatorId,
                $invitation['expires_at']
            ]);


            require_once __DIR__.'/OfficePersonnelAccountAudit.php';

            OfficePersonnelAccountAudit::record(
                $this->db,
                $personId,
                $accountId,
                (int)$operatorId,
                'account_registered'
            );

            unset($invitation);

            $this->db->commit();

            return $accountId;

        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }
    }
}
