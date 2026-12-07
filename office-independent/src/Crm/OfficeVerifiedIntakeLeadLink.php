<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use PDO;

/**
 * Called only after the Office authorization gate and human/verified identity check.
 * Never creates a lead or infers identity from contact names.
 */
final class OfficeVerifiedIntakeLeadLink
{
    public function __construct(private readonly PDO $db) {}

    public function link(int $intakeId, int $leadId, string $verifiedBy, bool $identityVerified): int
    {
        if ($intakeId < 1 || $leadId < 1 || trim($verifiedBy) === '' || !$identityVerified) {
            throw new \InvalidArgumentException('verified_intake_lead_link_required');
        }
        $this->db->beginTransaction();
        try {
            $intake = $this->db->prepare('SELECT id, relation_id FROM office_intake_requests WHERE id = ? FOR UPDATE');
            $intake->execute([$intakeId]);
            $request = $intake->fetch(PDO::FETCH_ASSOC);
            if (!is_array($request)) {
                throw new \DomainException('intake_not_found');
            }
            $lead = $this->db->prepare('SELECT id, relation_id, status FROM office_crm_leads WHERE id = ? FOR UPDATE');
            $lead->execute([$leadId]);
            $record = $lead->fetch(PDO::FETCH_ASSOC);
            if (!is_array($record) || $record['status'] !== 'active') {
                throw new \DomainException('active_lead_not_found');
            }
            if ($request['relation_id'] !== null && $record['relation_id'] !== null
                && (int) $request['relation_id'] !== (int) $record['relation_id']) {
                throw new \DomainException('intake_lead_relation_conflict');
            }
            $insert = $this->db->prepare(
                'INSERT INTO office_intake_lead_links (intake_id, lead_id, verified_by) VALUES (?, ?, ?) '
                . 'ON DUPLICATE KEY UPDATE intake_id = intake_id'
            );
            $insert->execute([$intakeId, $leadId, trim($verifiedBy)]);
            $check = $this->db->prepare('SELECT lead_id FROM office_intake_lead_links WHERE intake_id = ? FOR UPDATE');
            $check->execute([$intakeId]);
            if ((int) $check->fetchColumn() !== $leadId) {
                throw new \DomainException('intake_already_linked_to_different_lead');
            }
            $this->db->commit();
            return $leadId;
        } catch (\Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
