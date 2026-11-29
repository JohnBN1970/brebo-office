CREATE TABLE IF NOT EXISTS office_crm_deal_team (
 opportunity_id BIGINT UNSIGNED NOT NULL,
 role_code VARCHAR(24) NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 assigned_by BIGINT UNSIGNED NOT NULL,
 assigned_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (opportunity_id,role_code),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
 FOREIGN KEY (person_id) REFERENCES office_inzet_people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
