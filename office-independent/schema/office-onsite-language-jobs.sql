-- Derived language projections only; originals and receipts stay canonical.
CREATE TABLE IF NOT EXISTS office_onsite_language_jobs (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 report_event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 office_message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 kind ENUM('report_text','report_voice','office_text') NOT NULL,
 target_language VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 status ENUM('pending','translated','uncertain','unsupported','failed','denied') NOT NULL DEFAULT 'pending',
 attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
 next_attempt_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 detected_languages VARCHAR(512) NULL,
 transcript TEXT NULL,
 translated_text TEXT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 UNIQUE KEY uq_onsite_language_report (report_event_id,kind,target_language),
 UNIQUE KEY uq_onsite_language_message (office_message_id,kind,target_language),
 KEY idx_onsite_language_pending (status,next_attempt_at,id),
 CONSTRAINT fk_onsite_language_report FOREIGN KEY (report_event_id) REFERENCES office_onsite_project_reports(event_id),
 CONSTRAINT fk_onsite_language_message FOREIGN KEY (office_message_id) REFERENCES office_onsite_office_messages(message_id),
 CONSTRAINT chk_onsite_language_scope CHECK ((kind='office_text' AND office_message_id IS NOT NULL AND report_event_id IS NULL) OR (kind IN ('report_text','report_voice') AND report_event_id IS NOT NULL AND office_message_id IS NULL)),
 CONSTRAINT chk_onsite_language_attempts CHECK (attempts <= 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
