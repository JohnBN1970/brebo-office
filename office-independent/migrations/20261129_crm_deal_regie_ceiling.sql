ALTER TABLE office_crm_opportunities ADD COLUMN IF NOT EXISTS regie_ceiling DECIMAL(14,2) NULL;

CREATE TABLE IF NOT EXISTS office_crm_deal_ceiling_history (
 id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 old_amount DECIMAL(14,2) NULL,
 new_amount DECIMAL(14,2) NULL,
 changed_by BIGINT UNSIGNED NOT NULL,
 deal_revision BIGINT UNSIGNED NOT NULL,
 changed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
