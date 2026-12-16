CREATE TABLE IF NOT EXISTS office_crm_deal_change_requests (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 external_requester VARCHAR(255) NOT NULL,
 received_at DATETIME NOT NULL,
 reason TEXT NOT NULL,
 evidence_reference VARCHAR(512) NOT NULL,
 impact_assessment TEXT NULL,
 status VARCHAR(24) NOT NULL DEFAULT 'pending',
 registered_by BIGINT UNSIGNED NOT NULL,
 approved_by BIGINT UNSIGNED NULL,
 approved_at DATETIME NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
 UNIQUE KEY uq_request_deal (opportunity_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_crm_deal_release_snapshots (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 formal_revision BIGINT UNSIGNED NOT NULL,
 release_sequence BIGINT UNSIGNED NOT NULL,
 data_version BIGINT UNSIGNED NOT NULL,
 change_request_id BIGINT UNSIGNED NULL,
 snapshot_json LONGTEXT NOT NULL,
 snapshot_sha256 CHAR(64) NOT NULL,
 released_by BIGINT UNSIGNED NOT NULL,
 released_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_deal_release (opportunity_id,release_sequence),
 FOREIGN KEY (opportunity_id) REFERENCES office_crm_opportunities(id),
 FOREIGN KEY (opportunity_id,change_request_id) REFERENCES office_crm_deal_change_requests(opportunity_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_crm_deal_revision_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 opportunity_id BIGINT UNSIGNED NOT NULL,
 change_request_id BIGINT UNSIGNED NOT NULL,
 previous_release_id BIGINT UNSIGNED NOT NULL,
 formal_revision BIGINT UNSIGNED NOT NULL,
 recalled_by BIGINT UNSIGNED NOT NULL,
 recalled_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 UNIQUE KEY uq_deal_revision (opportunity_id,formal_revision),
 UNIQUE KEY uq_request_consumed (change_request_id),
 FOREIGN KEY (opportunity_id,change_request_id) REFERENCES office_crm_deal_change_requests(opportunity_id,id),
 FOREIGN KEY (previous_release_id) REFERENCES office_crm_deal_release_snapshots(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
