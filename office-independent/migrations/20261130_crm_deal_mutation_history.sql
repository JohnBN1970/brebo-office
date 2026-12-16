CREATE TABLE IF NOT EXISTS office_crm_deal_mutation_history (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 actor_id BIGINT UNSIGNED NOT NULL,
 data_version BIGINT UNSIGNED NOT NULL,
 field_code VARCHAR(64) NOT NULL,
 old_value LONGTEXT NOT NULL,
 new_value LONGTEXT NOT NULL,
 source VARCHAR(24) NOT NULL,
 changed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_deal_mutation (opportunity_id,data_version,field_code),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
