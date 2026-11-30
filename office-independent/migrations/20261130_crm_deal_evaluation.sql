CREATE TABLE IF NOT EXISTS office_crm_deal_evaluations (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 outcome VARCHAR(16) NOT NULL,
 primary_reason VARCHAR(32) NOT NULL,
 reasons_json LONGTEXT NOT NULL,
 explanation TEXT NOT NULL,
 currency CHAR(3) NOT NULL,
 original_sale_cents BIGINT UNSIGNED NULL,
 final_sale_cents BIGINT UNSIGNED NULL,
 original_cost_cents BIGINT UNSIGNED NULL,
 final_cost_cents BIGINT UNSIGNED NULL,
 data_version BIGINT UNSIGNED NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_evaluation_version (opportunity_id,data_version),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
 KEY ix_evaluation_outcome (outcome,recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_crm_deal_evaluation_changes (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 change_request_id BIGINT UNSIGNED NULL,
 reason_code VARCHAR(32) NOT NULL,
 explanation TEXT NOT NULL,
 currency CHAR(3) NOT NULL,
 sale_delta_cents BIGINT NOT NULL,
 cost_delta_cents BIGINT NOT NULL,
 recorded_by BIGINT UNSIGNED NOT NULL,
 recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
 FOREIGN KEY (opportunity_id,change_request_id) REFERENCES office_crm_deal_change_requests(opportunity_id,id),
 KEY ix_change_reason (reason_code,recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
