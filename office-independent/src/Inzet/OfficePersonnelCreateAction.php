<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;

/** Creates an Office person without changing the OnSite activation or identity mapping. */
final class OfficePersonnelCreateAction {
  public function __construct(private PDO $db) {}

  public function create(array $post, string $operatorId, string $sessionId, string $secret): ?int {
    if (!OfficeInzetPersonnelProfileCsrf::verify($post['csrf_token'] ?? null, $sessionId, $secret)) {
      throw new \DomainException('Invalid personnel creation token');
    }
    $rawProjectId = $post['project_id'] ?? '';
    $projectId = ($rawProjectId === '' || $rawProjectId === null)
      ? null
      : filter_var($rawProjectId, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    $name = $post['display_name'] ?? null;
    $number = $post['personnel_number'] ?? '';
    if (($projectId !== null && !is_int($projectId)) || !is_string($name) || !is_string($number)
      || $operatorId === '' || strlen($operatorId) > 128) throw new \InvalidArgumentException('Invalid personnel creation');
    $name = trim($name);
    $number = trim($number);
    if ($name === '' || mb_strlen($name) > 200 || mb_strlen($number) > 64) {
      throw new \InvalidArgumentException('Invalid personnel identity');
    }
    // Independent personnel registration requires central administrator access.
    if ($projectId === null) {
      require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

      $access = new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db);

      if (!$access->isAuthorized(
        $operatorId,
        getenv('OFFICE_BASE_PATH') === '/office-test'
      )) return null;
    }
    require_once __DIR__.'/OfficePersonnelExtendedInput.php';
    $extended = OfficePersonnelExtendedInput::validate($post);
    $createAccount = ($post['create_account'] ?? '') === '1';


    if ($createAccount) {
      require_once __DIR__.'/OfficePersonnelAccountReadiness.php';

      if (!OfficePersonnelAccountReadiness::verify($this->db)) {
        throw new \DomainException('Account registration unavailable');
      }

      require_once dirname(__DIR__).'/Approval/OfficeTestSiteAdministratorAccess.php';

      $access = new \Brebo\Office\Approval\OfficeTestSiteAdministratorAccess($this->db);

      if (!$access->isAuthorized(
        $operatorId,
        getenv('OFFICE_BASE_PATH') === '/office-test'
      )) return null;

      if ($extended['email'] === null) {
        throw new \InvalidArgumentException(
          'Email required for account registration'
        );
      }
    }


    $countries = [
      'NL'=>'+31','BE'=>'+32','DE'=>'+49',
      'PL'=>'+48','RO'=>'+40','TR'=>'+90'
    ];

    $country = $post['phone_country'] ?? 'NL';
    $phone = $post['phone_number'] ?? '';

    if (!is_string($country) || !isset($countries[$country])
      || !is_string($phone)) {
      throw new \InvalidArgumentException('Invalid phone input');
    }

    $phone = trim($phone);
    $e164 = null;

    if ($phone !== '') {
      $digits = preg_replace('/[^0-9]/', '', $phone);
      $dial = substr($countries[$country], 1);

      if (str_starts_with($phone, '+') ||
          str_starts_with($digits, '00')) {
        if (str_starts_with($digits, '00')) {
          $digits = substr($digits, 2);
        }
        if (!str_starts_with($digits, $dial)) {
          throw new \InvalidArgumentException('Phone country mismatch');
        }
        $digits = substr($digits, strlen($dial));
      }

      $digits = ltrim($digits, '0');

      if (!preg_match('/^[0-9]{6,12}$/D', $digits)) {
        throw new \InvalidArgumentException('Invalid phone number');
      }

      $e164 = $countries[$country] . $digits;
    }

    $this->db->beginTransaction();
    try {
      if ($projectId !== null) {
      $q = $this->db->prepare("SELECT 1 FROM office_project_memberships m
        INNER JOIN office_operator_accounts a ON a.id=m.operator_id
        INNER JOIN office_projects p ON p.id=m.project_id
        WHERE m.operator_id=? AND m.project_id=? AND m.permission='manage' AND a.active=1 LIMIT 1");
      $q->execute([$operatorId,$projectId]);
      if ($q->fetchColumn() === false) {
        $this->db->rollBack();
        return null;
      }
      }
      $insert = $this->db->prepare('INSERT INTO office_inzet_people (display_name,personnel_number,active) VALUES (?,?,1)');
      require_once __DIR__ . '/OfficePersonnelNumberGenerator.php';
      $number = OfficePersonnelNumberGenerator::next($this->db);
      $insert->execute([$name,$number]);
      $personId = (int)$this->db->lastInsertId();
      if ($personId < 1) throw new \RuntimeException('Employee ID unavailable');
      if ($projectId !== null) {
        $team = $this->db->prepare('INSERT INTO office_inzet_project_team (project_id,person_id) VALUES (?,?)');
        $team->execute([$projectId,$personId]);
      }
      $details = [
        'person_id' => $personId,
        'phone_country' => $country,
        'phone_e164' => $e164
      ] + $extended;

      $columns = implode(',', array_keys($details));
      $placeholders = implode(',', array_fill(
        0, count($details), '?'
      ));

      $detailInsert = $this->db->prepare(
        'INSERT INTO office_inzet_personnel_details ('
        . $columns . ') VALUES (' . $placeholders . ')'
      );

      $detailInsert->execute(array_values($details));

      if ($createAccount) {
        $emailCheck = $this->db->prepare(
          'SELECT id FROM office_operator_accounts WHERE username=?'
        );
        $emailCheck->execute([$extended['email']]);

        if ($emailCheck->fetchColumn() !== false) {
          throw new \DomainException(
            'Account already exists; use existing account linking'
          );
        }

        require_once __DIR__.'/OfficePersonnelInvitationToken.php';


        $accountInsert = $this->db->prepare(
          'INSERT INTO office_operator_accounts
           (display_name,username,active,password_hash,can_edit_crm)
           VALUES (?,?,0,NULL,0)'
        );

        $accountInsert->execute([
          $name,
          $extended['email']
        ]);

        $accountId = (int)$this->db->lastInsertId();

        if ($accountId < 1) {
          throw new \RuntimeException(
            'Account registration failed'
          );
        }

        $accountLink = $this->db->prepare(
          'INSERT INTO office_account_personnel_links
           (operator_id,person_id,linked_by_operator_id)
           VALUES (?,?,?)'
        );

        $accountLink->execute([
          $accountId,
          $personId,
          $operatorId
        ]);

        $invitation = OfficePersonnelInvitationToken::issue();

        $request = $this->db->prepare(
          "INSERT INTO office_personnel_account_invitations
          (person_id,operator_id,email,token_hash,status,
           created_by_operator_id,expires_at)
          VALUES (?,?,?,?,'pending',?,?)"
        );

        $request->execute([
          $personId,
          $accountId,
          $extended['email'],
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
      }


    if (array_key_exists('personnel_roles', $post)) {
      if (!is_array($post['personnel_roles'])) {
        throw new \InvalidArgumentException('Invalid personnel roles');
      }

      require_once __DIR__.'/OfficePersonnelRoleAssignment.php';

      (new OfficePersonnelRoleAssignment($this->db))->save(
        $personId,
        $operatorId,
        $post['personnel_roles']
      );
    }

    $this->db->commit();
      return $personId;
    } catch (\Throwable $e) {
      if ($this->db->inTransaction()) $this->db->rollBack();
      throw $e;
    }
  }
}
