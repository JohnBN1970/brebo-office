-- Engineering module schema proposal. NOT installed until registered in central Office-test installer.
CREATE TABLE IF NOT EXISTS office_engineering_memos (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 deal_id BIGINT UNSIGNED DEFAULT NULL,
 project_id BIGINT UNSIGNED DEFAULT NULL,
 building_id BIGINT UNSIGNED DEFAULT NULL,
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 status VARCHAR(32) NOT NULL DEFAULT 'draft',
 recipient VARCHAR(320) DEFAULT NULL,
 reviewer_operator_id VARCHAR(128) DEFAULT NULL,
 document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
 delivery_reference VARCHAR(255) DEFAULT NULL,
 created_by VARCHAR(128) NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY ix_engineering_project_status (project_id,status),
 KEY ix_engineering_deal_status (deal_id,status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_engineering_questions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 memo_id BIGINT UNSIGNED NOT NULL,
 discipline VARCHAR(64) NOT NULL,
 building_part_ref VARCHAR(190) DEFAULT NULL,
 question TEXT NOT NULL,
 source_ref VARCHAR(512) NOT NULL,
 status VARCHAR(40) NOT NULL DEFAULT 'open',
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY ix_engineering_question_memo (memo_id,status),
 CONSTRAINT fk_engineering_question_memo FOREIGN KEY (memo_id) REFERENCES office_engineering_memos(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS office_engineering_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 memo_id BIGINT UNSIGNED NOT NULL,
 question_id BIGINT UNSIGNED DEFAULT NULL,
 event_type VARCHAR(64) NOT NULL,
 actor_operator_id VARCHAR(128) NOT NULL,
 source_ref VARCHAR(512) DEFAULT NULL,
 payload_json JSON NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY ix_engineering_events_memo (memo_id,id),
 CONSTRAINT fk_engineering_event_memo FOREIGN KEY (memo_id) REFERENCES office_engineering_memos(id),
 CONSTRAINT fk_engineering_event_question FOREIGN KEY (question_id) REFERENCES office_engineering_questions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
