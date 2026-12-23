<?php
declare(strict_types=1);

namespace Brebo\Office\WorkingBudget;

use PDO;
use Closure;
use Brebo\Office\Finance\OfficeFinanceAccess;

require_once dirname(__DIR__).
    '/Finance/OfficeFinanceAccess.php';

final class PurchaseInvoiceAccess
{
    private readonly OfficeFinanceAccess $finance;

    public function __construct(
        private readonly PDO $db,
        private readonly string $actor
    ) {
        $this->finance = new OfficeFinanceAccess(
            $db,$actor
        );
    }

    public function allows(
        int $projectId,
        string $permission
    ): bool {
        if ($projectId < 1 ||
            trim($this->actor) === '' ||
            !in_array(
                $permission,['read','write'],true
            )) {
            return false;
        }

        if (!$this->finance->allows('read')) {
            return false;
        }

        if ($permission === 'write' &&
            !$this->finance->allows('draft_edit')) {
            return false;
        }

        $sql = "
            SELECT 1
            FROM office_project_memberships m
            INNER JOIN office_operator_accounts a
                ON a.id=m.operator_id
            WHERE m.operator_id=?
              AND m.project_id=?
              AND a.active=1
        ";

        $sql .= $permission === 'write'
            ? " AND m.permission='manage'"
            : " AND m.permission IN ('read','manage')";

        $q = $this->db->prepare($sql.' LIMIT 1');

        $q->execute([
            $this->actor,$projectId
        ]);

        return $q->fetchColumn() !== false;
    }

    public function evidenceAuthorization(): Closure
    {
        return fn(
            string $actor,
            int $projectId,
            string $permission
        ): bool =>
            $actor === $this->actor &&
            $this->allows($projectId,$permission);
    }
}
