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
}
