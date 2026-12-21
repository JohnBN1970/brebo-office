CREATE TABLE IF NOT EXISTS office_calendar_versions (
 event_key CHAR(32) NOT NULL,
 revision INT UNSIGNED NOT NULL,
 organizer BIGINT UNSIGNED NOT NULL,
 subject VARCHAR(160) CHARACTER SET utf8mb4 NOT NULL,
 starts_at DATETIME NOT NULL,
 ends_at DATETIME NOT NULL,
 context_type VARCHAR(12) NOT NULL,
 context_id BIGINT UNSIGNED NOT NULL,
 visibility VARCHAR(12) NOT NULL,
 people JSON NOT NULL,
 responses JSON NOT NULL,
 changed_by BIGINT UNSIGNED NOT NULL,
 cancelled TINYINT NOT NULL DEFAULT 0,
 recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 PRIMARY KEY (event_key,revision),
 INDEX calendar_period (starts_at,ends_at),
 INDEX calendar_owner (organizer,starts_at)
) ENGINE=InnoDB;
