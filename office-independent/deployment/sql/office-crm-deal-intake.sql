CREATE TABLE IF NOT EXISTS office_crm_deal_intake (
 opportunity_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 revision INT UNSIGNED NOT NULL,
 data_json LONGTEXT NOT NULL,
 updated_by BIGINT UNSIGNED NOT NULL,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 CONSTRAINT fk_deal_intake_opportunity FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS office_crm_deal_intake_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 revision INT UNSIGNED NOT NULL,
 actor_operator_id BIGINT UNSIGNED NOT NULL,
 reason VARCHAR(500) NOT NULL,
 data_json LONGTEXT NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_deal_intake_revision (opportunity_id,revision),
 CONSTRAINT fk_deal_intake_event_opportunity FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
