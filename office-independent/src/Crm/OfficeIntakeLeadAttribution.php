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

    /**
     * Read only the explicitly verified intake links for an authorized lead.
     * A matching campaign name, email or relation never establishes this link.
     * The caller must enforce CRM read access and schema readiness first.
     *
     * @return list<array{intake_id:int,source:string,source_request_id:string,campaign_id:?int,campaign_source_code:?string,first_touch_channel:?string,captured_at:?string,verified_at:string}>
     */
    public function forLead(int $leadId): array
    {
        if ($leadId < 1) {
            throw new \InvalidArgumentException('invalid_lead_id');
        }
        $query = $this->db->prepare(
            'SELECT links.intake_id, requests.source, requests.source_request_id, '
            . 'attribution.campaign_id, attribution.campaign_source_code, attribution.first_touch_channel, '
            . 'attribution.captured_at, links.verified_at '
            . 'FROM office_intake_lead_links links '
            . 'JOIN office_intake_requests requests ON requests.id = links.intake_id '
            . 'LEFT JOIN office_intake_attribution attribution ON attribution.request_id = links.intake_id '
            . "WHERE links.lead_id = ? AND TRIM(links.verified_by) <> '' AND links.verified_at IS NOT NULL "
            . 'ORDER BY links.verified_at DESC, links.intake_id DESC'
        );
        $query->execute([$leadId]);
        return array_map(static fn(array $row): array => [
            'intake_id' => (int)$row['intake_id'],
            'source' => (string)$row['source'],
            'source_request_id' => (string)$row['source_request_id'],
            'campaign_id' => $row['campaign_id'] === null ? null : (int)$row['campaign_id'],
            'campaign_source_code' => $row['campaign_source_code'],
            'first_touch_channel' => $row['first_touch_channel'],
            'captured_at' => $row['captured_at'],
            'verified_at' => (string)$row['verified_at'],
        ], $query->fetchAll(PDO::FETCH_ASSOC));
    }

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
