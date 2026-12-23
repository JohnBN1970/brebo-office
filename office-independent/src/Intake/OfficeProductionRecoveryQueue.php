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
    private const MAX_UNVERIFIED_PENDING = 384; // reserve 128 slots for verified operators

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
        // Resolve every valid address through the same indexed lookup. Both
        // classes remain queued and receive the same generic HTTP response;
        // the flag exists only to reserve capacity for verified operators.
        $verifiedQuery = $this->db->prepare(
            'SELECT 1 FROM office_operator_recovery_addresses
             WHERE email=? AND verified_at IS NOT NULL LIMIT 1'
        );
        $verifiedQuery->execute([$email]);
        $verified = $verifiedQuery->fetchColumn() !== false;
        $verifiedQuery->closeCursor();

        // Serialize cleanup, both capacity counts and insert.
        if ((int)$this->db->query("SELECT GET_LOCK('".self::LOCK."',1)")->fetchColumn() !== 1) {
            return false;
        }
        try {
            $this->db->exec('DELETE FROM office_production_recovery_requests WHERE expires_at<=UTC_TIMESTAMP()');
            $counts = $this->db->query(
                'SELECT COUNT(*) AS total,
                        COALESCE(SUM(verified_address=0),0) AS unverified
                 FROM office_production_recovery_requests'
            )->fetch(PDO::FETCH_ASSOC);
            $total = (int)($counts['total'] ?? self::MAX_PENDING);
            $unverified = (int)($counts['unverified'] ?? self::MAX_UNVERIFIED_PENDING);
            if ($total >= self::MAX_PENDING || (!$verified && $unverified >= self::MAX_UNVERIFIED_PENDING)) {
                return false;
            }
            $q = $this->db->prepare(
                'INSERT INTO office_production_recovery_requests
                    (address_hash,verified_address,requested_at,expires_at)
                 VALUES (?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))
                 ON DUPLICATE KEY UPDATE
                    verified_address=GREATEST(verified_address,VALUES(verified_address)),
                    address_hash=address_hash'
            );
            $q->execute([$digest, $verified ? 1 : 0]);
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
                 ORDER BY verified_address DESC,requested_at,address_hash LIMIT 1 FOR UPDATE'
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
