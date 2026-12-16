<?php
declare(strict_types=1);

namespace Brebo\Office\Inzet;

use PDO;
use Throwable;

/** Atomic Office-owned single-use device activation; no Drupal runtime. */
final class OnSiteActivationService {
  public function __construct(
    private PDO $db,
    private OnSiteDeviceTokenRepository $devices,
  ) {}

  /**
   * Read-only operator diagnostic after a rejected activation. Never expose the
   * result to an unauthenticated caller, or log the invitation or its hash.
   * This is a second observation; concurrent reissue can change the outcome.
   */
  public function rejectedInvitationReason(string $activationToken): string {
    if (!preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $activationToken)) return 'invalid_format';
    $query = $this->db->prepare("SELECT CASE
      WHEN i.consumed_at IS NOT NULL THEN 'used_or_superseded'
      WHEN i.expires_at <= UTC_TIMESTAMP() THEN 'expired'
      WHEN p.id IS NULL OR COALESCE(p.active,0) <> 1 THEN 'inactive_person'
      WHEN NOT EXISTS (SELECT 1 FROM office_inzet_project_team t
        INNER JOIN office_projects pr ON pr.id = t.project_id
        WHERE t.person_id = i.person_id AND t.project_id = i.project_id) THEN 'missing_project_assignment'
      ELSE 'eligible_on_recheck' END
      FROM office_onsite_activation_invitations i
      LEFT JOIN office_inzet_people p ON p.id = i.person_id WHERE i.token_hash = ? LIMIT 1");
    $query->execute([hash('sha256', $activationToken)]);
    $reason = $query->fetchColumn();
    return is_string($reason) ? $reason : 'unknown_invitation';
  }

  /** @return array{status:int,body:array<string,mixed>} */
  public function activate(string $activationToken): array {
    if (!preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $activationToken)) {
      return ['status'=>400,'body'=>['ok'=>false,'error'=>'invalid_activation_token']];
    }
    try {
      $this->db->beginTransaction();
      $q = $this->db->prepare('SELECT i.person_id FROM office_onsite_activation_invitations i
        INNER JOIN office_inzet_people p ON p.id = i.person_id AND p.active = 1
        WHERE i.token_hash = ? AND i.consumed_at IS NULL AND i.expires_at > UTC_TIMESTAMP()
          AND EXISTS (SELECT 1 FROM office_inzet_project_team t
            INNER JOIN office_projects pr ON pr.id = t.project_id
            WHERE t.person_id = i.person_id AND t.project_id = i.project_id) FOR UPDATE');
      $q->execute([hash('sha256', $activationToken)]);
      $personId = $q->fetchColumn();
      if ($personId === false) {
        $this->db->rollBack();
        return ['status'=>401,'body'=>['ok'=>false,'error'=>'invalid_or_expired_activation']];
      }
      $deviceToken = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
      $insert = $this->db->prepare('INSERT INTO office_onsite_device_tokens (token_hash, person_id) VALUES (?, ?)');
      $insert->execute([hash('sha256', $deviceToken), $personId]);
      $consume = $this->db->prepare('UPDATE office_onsite_activation_invitations SET consumed_at = UTC_TIMESTAMP()
        WHERE token_hash = ? AND consumed_at IS NULL');
      $consume->execute([hash('sha256', $activationToken)]);
      if ($consume->rowCount() !== 1) {
        throw new \RuntimeException('Invitation was already consumed');
      }
      $this->db->commit();
      return ['status'=>200,'body'=>['ok'=>true,'device_token'=>$deviceToken]];
    } catch (Throwable $error) {
      if ($this->db->inTransaction()) $this->db->rollBack();
      throw $error;
    }
  }
}
