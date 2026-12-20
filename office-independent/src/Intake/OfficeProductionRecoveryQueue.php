<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use PDO;
use RuntimeException;

/**
 * Source-only recovery request queue. The request boundary stores only a
 * normalized address digest, independent of whether an account exists.
 * No token is issued and no transport is called by enqueue().
 */
final class OfficeProductionRecoveryQueue
{
    private const LOCK = 'office_prod_recovery_queue_v1';
    private const MAX_PENDING = 512;

    public function __construct(private readonly PDO $db)
    {
        if ($db->query('SELECT DATABASE()')->fetchColumn() !== 'brebo_office_prod') {
            throw new RuntimeException('Production database required');
        }
    }

    /** The caller must enforce existing request throttles. */
    public function enqueue(string $email): bool
    {
        if ($this->db->inTransaction()) throw new RuntimeException('Unexpected recovery queue transaction');
        $email = strtolower(trim($email));
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $digest = hash('sha256', $email);
        // Serialize the small bounded queue's capacity check and insert.
        // Admission never queries the account/recovery-address tables.
        if ((int)$this->db->query("SELECT GET_LOCK('".self::LOCK."',1)")->fetchColumn() !== 1) {
            return false;
        }
        try {
            // Remove expired jobs under the same admission lock, before
            // capacity and deduplication. A fresh request must not be silently
            // absorbed into an expired duplicate while the worker is delayed.
            $this->db->exec('DELETE FROM office_production_recovery_requests WHERE expires_at<=UTC_TIMESTAMP()');
            if ((int)$this->db->query('SELECT COUNT(*) FROM office_production_recovery_requests')->fetchColumn() >= self::MAX_PENDING) {
                return false;
            }
            $q = $this->db->prepare(
                'INSERT INTO office_production_recovery_requests
                    (address_hash,requested_at,expires_at)
                 VALUES (?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))
                 ON DUPLICATE KEY UPDATE address_hash=address_hash'
            );
            $q->execute([$digest]);
            return true;
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('".self::LOCK."')")->closeCursor();
        }
    }

    /**
     * CLI worker only. Claim by deleting before processing, so concurrent
     * workers cannot produce duplicate mail. A crash or transport failure is
     * at-most-once; the requester may submit a new request after throttling.
     * Expired requests are discarded and never issue tokens.
     */
    public function takeOne(): ?string
    {
        if (PHP_SAPI !== 'cli' || $this->db->inTransaction()) {
            throw new RuntimeException('Isolated recovery worker required');
        }
        $this->db->exec('DELETE FROM office_production_recovery_requests WHERE expires_at<=UTC_TIMESTAMP() LIMIT 128');
        $this->db->beginTransaction();
        try {
            $q = $this->db->query(
                'SELECT address_hash FROM office_production_recovery_requests
                 WHERE expires_at>UTC_TIMESTAMP()
                 ORDER BY requested_at,address_hash LIMIT 1 FOR UPDATE'
            );
            $digest = $q->fetchColumn();
            $q->closeCursor();
            if ($digest === false) {
                $this->db->commit();
                return null;
            }
            $q = $this->db->prepare(
                'DELETE FROM office_production_recovery_requests WHERE address_hash=? AND expires_at>UTC_TIMESTAMP()'
            );
            $q->execute([$digest]);
            $claimed = $q->rowCount() === 1;
            $this->db->commit();
            return $claimed ? (string)$digest : null;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }
}
