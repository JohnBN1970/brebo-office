<?php
declare(strict_types=1);

namespace Brebo\Office\Crm;

/**
 * Additive, operator-gated schema only. No automatic migration or linking.
 * An authorized service must verify the intake and lead before creating a link.
 */
final class OfficeIntakeLeadLinkSchema
{
    public static function statements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS office_intake_lead_links (
                intake_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
                lead_id BIGINT UNSIGNED NOT NULL,
                verified_by VARCHAR(128) NOT NULL,
                verified_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_intake_lead_link_intake FOREIGN KEY (intake_id)
                    REFERENCES office_intake_requests(id),
                CONSTRAINT fk_intake_lead_link_lead FOREIGN KEY (lead_id)
                    REFERENCES office_crm_leads(id),
                KEY idx_intake_lead_link_lead (lead_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
    }
}
