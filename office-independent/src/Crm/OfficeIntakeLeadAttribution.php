<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

use PDO;

/**
 * Read-only attribution projection for an existing CRM lead.
 * No lead creation, no inferred identity and no changes to source/campaign.
 * A trusted caller supplies the verified intake-to-lead association.
 */
final class OfficeIntakeLeadAttribution
{
    public function __construct(private readonly PDO $db) {}

    /** @return array{campaign_id:?int,campaign_source_code:?string,first_touch_channel:?string}|null */
    public function forVerifiedIntake(int $intakeId): ?array
    {
        if ($intakeId < 1) {
            throw new \InvalidArgumentException('invalid_intake_id');
        }
        $query = $this->db->prepare(
            'SELECT campaign_id, campaign_source_code, first_touch_channel '
            . 'FROM office_intake_attribution WHERE request_id = ?'
        );
        $query->execute([$intakeId]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return [
            'campaign_id' => $row['campaign_id'] === null ? null : (int) $row['campaign_id'],
            'campaign_source_code' => $row['campaign_source_code'],
            'first_touch_channel' => $row['first_touch_channel'],
        ];
    }
}
