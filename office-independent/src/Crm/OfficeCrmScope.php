<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use PDO;

final class OfficeCrmScope
{
    public function __construct(
        private readonly PDO $db
    ) {}

    public function allows(
        int $operatorId,
        string $permission
    ): bool {
        if ($operatorId < 1 ||
            !in_array($permission, [
                'read', 'read_all', 'edit', 'assign'
            ], true)) {
            return false;
        }

        $q = $this->db->prepare(
            "SELECT 1
             FROM office_operator_accounts a
             JOIN office_module_permissions p
               ON p.operator_id=a.id
             WHERE a.id=? AND a.active=1
               AND p.module='crm'
               AND p.permission=?
             LIMIT 1"
        );

        $q->execute([$operatorId,$permission]);

        return (bool)$q->fetchColumn();
    }

    public function dealFilter(int $operatorId): string
    {
        if ($this->allows($operatorId,'read_all')) {
            return '1=1';
        }

        if (!$this->allows($operatorId,'read')) {
            return '1=0';
        }

        return 'EXISTS (
            SELECT 1 FROM office_crm_deal_team t
            JOIN office_account_personnel_links l
              ON l.person_id=t.person_id
            JOIN office_inzet_people p
              ON p.id=t.person_id AND p.active=1
            WHERE t.opportunity_id=o.id
              AND l.operator_id='.(int)$operatorId.'
        )';
    }

    public function leadFilter(int $operatorId): string
    {
        if ($this->allows($operatorId,'read_all')) {
            return '1=1';
        }

        if (!$this->allows($operatorId,'read')) {
            return '1=0';
        }

        return "owner_operator_id='".(int)$operatorId."'";
    }

    public function canReadDeal(
        int $operatorId,
        int $dealId
    ): bool {
        if ($operatorId < 1 || $dealId < 1) {
            return false;
        }

        if ($this->allows($operatorId,'read_all')) {
            return true;
        }

        if (!$this->allows($operatorId,'read')) {
            return false;
        }

        $q = $this->db->prepare(
            "SELECT 1
             FROM office_crm_deal_team t
             JOIN office_account_personnel_links l
               ON l.person_id=t.person_id
             JOIN office_inzet_people p
               ON p.id=t.person_id AND p.active=1
             JOIN office_operator_accounts a
               ON a.id=l.operator_id AND a.active=1
             WHERE t.opportunity_id=?
               AND l.operator_id=?
             LIMIT 1"
        );

        $q->execute([$dealId,$operatorId]);

        return (bool)$q->fetchColumn();
    }

    public function canReadLead(
        int $operatorId,
        int $leadId
    ): bool {
        if ($operatorId < 1 || $leadId < 1) {
            return false;
        }

        if ($this->allows($operatorId,'read_all')) {
            return true;
        }

        if (!$this->allows($operatorId,'read')) {
            return false;
        }

        $q = $this->db->prepare(
            "SELECT 1
             FROM office_crm_leads l
             JOIN office_operator_accounts a
               ON a.id=? AND a.active=1
             WHERE l.id=?
               AND l.owner_operator_id=?
             LIMIT 1"
        );

        $q->execute([
            $operatorId,$leadId,(string)$operatorId
        ]);

        return (bool)$q->fetchColumn();
    }

    public function canEditLead(
        int $operatorId,
        int $leadId
    ): bool {
        return $this->allows($operatorId,'edit')
            && $this->canReadLead($operatorId,$leadId);
    }

    public function hasCrmRead(int $operatorId): bool
    {
        return $this->allows($operatorId,'read_all')
            || $this->allows($operatorId,'read');
    }

    public function canEditDeal(
        int $operatorId,
        int $dealId
    ): bool {
        return $this->allows($operatorId,'edit')
            && $this->canReadDeal($operatorId,$dealId);
    }

    public function canReadRelation(
        int $operatorId,
        int $relationId
    ): bool {
        if ($operatorId < 1 || $relationId < 1) {
            return false;
        }

        if ($this->allows($operatorId, 'read_all')) {
            return true;
        }

        if (!$this->allows($operatorId, 'read')) {
            return false;
        }

        $q = $this->db->prepare(
            "SELECT 1
             FROM office_crm_opportunities o
             JOIN office_crm_deal_team t
               ON t.opportunity_id = o.id
             JOIN office_account_personnel_links l
               ON l.person_id = t.person_id
             JOIN office_inzet_people p
               ON p.id = t.person_id
              AND p.active = 1
             WHERE o.relation_id = ?
               AND l.operator_id = ?
             LIMIT 1"
        );

        $q->execute([$relationId, $operatorId]);

        return (bool)$q->fetchColumn();
    }

    public function canEditRelation(
        int $operatorId,
        int $relationId
    ): bool {
        return $this->allows($operatorId, 'read_all')
            && $this->allows($operatorId, 'edit')
            && $this->canReadRelation(
                $operatorId,
                $relationId
            );
    }


    public function canReadRelationSharedContent(
        int $operatorId,
        int $relationId
    ): bool {
        return $this->allows($operatorId, 'read_all')
            && $this->canReadRelation(
                $operatorId,
                $relationId
            );
    }

}
