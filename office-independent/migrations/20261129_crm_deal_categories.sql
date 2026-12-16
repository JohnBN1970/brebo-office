CREATE TABLE IF NOT EXISTS office_crm_deal_categories (
 opportunity_id BIGINT UNSIGNED NOT NULL,
 category_code VARCHAR(32) NOT NULL,
 assigned_by BIGINT UNSIGNED NOT NULL,
 assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (opportunity_id,category_code),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
