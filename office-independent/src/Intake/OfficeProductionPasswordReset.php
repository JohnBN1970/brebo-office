<?php
declare(strict_types=1);
namespace Brebo\Office\Intake;

use PDO;
use RuntimeException;

/** Token persistence only. Caller must verify email ownership and enforce request throttling. */
final class OfficeProductionPasswordReset {
    public function __construct(private readonly PDO $db) {
        if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_prod') {
            throw new RuntimeException('Production database required');
        }
    }

    /** Caller delivers the returned secret only to the verified account email. */
    public function issue(int $operatorId): string {
        $token = bin2hex(random_bytes(32));
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 FOR UPDATE');
            $q->execute([$operatorId]);
            if (!$q->fetchColumn()) throw new RuntimeException('Account unavailable');
            $this->db->prepare('DELETE FROM office_production_password_resets WHERE operator_id=?')->execute([$operatorId]);
            $this->db->prepare('INSERT INTO office_production_password_resets (operator_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))')->execute([$operatorId, hash('sha256', $token)]);
            $this->db->commit();
            return $token;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function redeem(string $token, string $password): bool {
        if (!preg_match('/^[a-f0-9]{64}$/D', $token) || strlen($password)<12 || strlen($password)>72 || str_contains($password, "\0")) return false;
        $hash = hash('sha256', $token);

        // A cheap indexed lookup rejects missing, expired and inactive tokens
        // before any expensive password hashing. This is only a precheck:
        // the transaction below must independently validate and consume the token.
        $q = $this->db->prepare('SELECT r.operator_id FROM office_production_password_resets r JOIN office_operator_accounts a ON a.id=r.operator_id AND a.active=1 WHERE r.token_hash=? AND r.expires_at>UTC_TIMESTAMP()');
        $q->execute([$hash]);
        $candidateId = $q->fetchColumn();
        $q->closeCursor();
        if (!$candidateId) return false;

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $this->db->beginTransaction();
        try {
            $q = $this->db->prepare('SELECT operator_id FROM office_production_password_resets WHERE token_hash=? AND expires_at>UTC_TIMESTAMP()');
            $q->execute([$hash]);
            $id = $q->fetchColumn();
            if (!$id) { $this->db->rollBack(); return false; }
            $q = $this->db->prepare('SELECT id FROM office_operator_accounts WHERE id=? AND active=1 FOR UPDATE');
            $q->execute([$id]);
            if (!$q->fetchColumn()) { $this->db->rollBack(); return false; }
            $q = $this->db->prepare('DELETE FROM office_production_password_resets WHERE operator_id=? AND token_hash=? AND expires_at>UTC_TIMESTAMP()');
            $q->execute([$id,$hash]);
            if ($q->rowCount()!==1) { $this->db->rollBack(); return false; }
            $this->db->prepare('UPDATE office_operator_accounts SET password_hash=? WHERE id=?')->execute([$passwordHash,$id]);
            $this->db->prepare('DELETE FROM office_operator_sessions WHERE operator_id=?')->execute([$id]);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
