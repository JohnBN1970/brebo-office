<?php
declare(strict_types=1);

namespace Brebo\Office\Documents;

use PDO;

final class OfficeReportDealAuthorization
{
    public function __construct(private readonly PDO $db) {}

    public function __invoke(
        string $actor,string $type,string $id,string $action
    ): bool {
        if ($type !== 'deal' || !ctype_digit($actor)
            || !ctype_digit($id) || (int)$actor < 1
            || (int)$id < 1) return false;

        foreach ([
            'OFFICE_TEST_CRM_ENABLED',
            'OFFICE_CRM_OPPORTUNITIES_SCHEMA_VERIFIED'
        ] as $flag) {
            if (getenv($flag) !== 'enabled') return false;
        }

        if (getenv('OFFICE_CRM_AUTH_MODE') !== 'session_only') return false;

        $q = $this->db->prepare(
            'SELECT a.can_edit_crm,o.stage,o.status
             FROM office_operator_accounts a
             JOIN office_crm_opportunities o ON o.id=?
             WHERE a.id=? AND a.active=1'
        );
        $q->execute([$id,$actor]);
        $row = $q->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) return false;

        return match ($action) {
            'read' => $row['status']==='open'
                || (in_array($row['status'],['closed','won'],true)
                && in_array($row['stage'],['won','lost'],true)),
            'edit' => (int)$row['can_edit_crm']===1
                && $row['status']==='open'
                && !in_array($row['stage'],['won','lost'],true),
            default => false
        };
    }
}
