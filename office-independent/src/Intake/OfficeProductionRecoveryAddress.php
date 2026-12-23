<?php
declare(strict_types=1);

namespace Brebo\Office\Intake;

use PDO;
use RuntimeException;

final class OfficeProductionRecoveryAddress
{
    public function __construct(private readonly PDO $db)
    {
        if ($db->query('SELECT DATABASE()')->fetchColumn()
            !== 'brebo_office_prod') {
            throw new RuntimeException(
                'Production database required'
            );
        }
    }

    public function findVerified(string $email): ?array
    {
        $email = strtolower(trim($email));

        if (strlen($email) > 254
            || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        $query = $this->db->prepare(
            'SELECT a.id AS operator_id, r.email
             FROM office_operator_recovery_addresses r
             INNER JOIN office_operator_accounts a
                 ON a.id = r.operator_id
             WHERE r.email = ?
               AND r.verified_at IS NOT NULL
               AND a.active = 1
             LIMIT 1'
        );

        $query->execute([$email]);

        $account = $query->fetch(PDO::FETCH_ASSOC);

        return is_array($account) ? $account : null;
    }

    /** Worker-side only; queue retains a digest, not a submitted address. */
    public function findVerifiedHash(string $digest): ?array
    {
        if (PHP_SAPI !== 'cli' || !preg_match('/^[a-f0-9]{64}$/D', $digest)) {
            return null;
        }
        $query = $this->db->prepare(
            'SELECT a.id AS operator_id,r.email
             FROM office_operator_recovery_addresses r
             INNER JOIN office_operator_accounts a ON a.id=r.operator_id
             WHERE SHA2(LOWER(TRIM(r.email)),256)=?
               AND r.verified_at IS NOT NULL AND a.active=1
             LIMIT 2'
        );
        $query->execute([$digest]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        // Reject normalization ambiguity instead of picking an arbitrary account.
        if (count($rows)!==1) return null;
        $email = strtolower(trim((string)$rows[0]['email']));
        return filter_var($email,FILTER_VALIDATE_EMAIL)
            && hash_equals($digest,hash('sha256',$email)) ? $rows[0] : null;
    }
}
