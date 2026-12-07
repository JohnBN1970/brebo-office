<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use Brebo\Office\Intake\WebsiteCrmOperatorContext;
use PDO;

/**
 * Entry point for verified intake-to-lead linking.
 * Operator identity comes exclusively from the authenticated session context.
 * Caller must separately establish the real-world identity match.
 */
final class OfficeAuthorizedIntakeLeadLink
{
    public function __construct(private readonly PDO $db) {}

    public function link(
        WebsiteCrmOperatorContext $operator,
        int $intakeId,
        int $leadId,
        bool $identityVerified
    ): int {
        $operator->requireCrmEdit();
        if (!$identityVerified || !ctype_digit($operator->operatorId) || (int) $operator->operatorId < 1) {
            throw new \DomainException('intake_lead_link_authorization_required');
        }
        // Match the existing Office CRM edit policy: a trusted session capability
        // AND the current active account's can_edit_crm grant. The module
        // permissions table does not define a separate crm/edit grant.
        $permission = $this->db->prepare(
            "SELECT 1 FROM office_operator_accounts a
             WHERE a.id = ? AND a.active = 1 AND a.can_edit_crm = 1
             LIMIT 1"
        );
        $permission->execute([$operator->operatorId]);
        if ($permission->fetchColumn() === false) {
            throw new \DomainException('intake_lead_link_permission_denied');
        }
        return (new OfficeVerifiedIntakeLeadLink($this->db))->link(
            $intakeId, $leadId, $operator->operatorId, true
        );
    }
}
