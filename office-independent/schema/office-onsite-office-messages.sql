-- Explicit outbound project communication. Office remains the document owner.
-- No historical internal review notes are published by this migration.
CREATE TABLE IF NOT EXISTS office_onsite_office_messages (
 message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 project_id BIGINT UNSIGNED NOT NULL,
 sent_by BIGINT UNSIGNED NOT NULL,
 reply_event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 body TEXT NOT NULL,
 payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 sent_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 KEY idx_onsite_office_message_project (project_id,sent_at,message_id),
 CONSTRAINT fk_onsite_office_msg_project FOREIGN KEY (project_id) REFERENCES office_projects(id),
 CONSTRAINT fk_onsite_office_msg_sender FOREIGN KEY (sent_by) REFERENCES office_operator_accounts(id),
 CONSTRAINT fk_onsite_office_msg_reply FOREIGN KEY (reply_event_id) REFERENCES office_onsite_project_reports(event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_onsite_office_message_recipients (
 message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 received_at TIMESTAMP NULL DEFAULT NULL,
 read_at TIMESTAMP NULL DEFAULT NULL,
 PRIMARY KEY (message_id,person_id),
 KEY idx_onsite_office_msg_recipient (person_id,message_id),
 CONSTRAINT fk_onsite_office_msg_rec_message FOREIGN KEY (message_id) REFERENCES office_onsite_office_messages(message_id),
 CONSTRAINT fk_onsite_office_msg_rec_person FOREIGN KEY (person_id) REFERENCES office_inzet_people(id),
 CONSTRAINT chk_onsite_office_msg_receipt CHECK (read_at IS NULL OR (received_at IS NOT NULL AND read_at >= received_at))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_onsite_office_message_documents (
 message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 position TINYINT UNSIGNED NOT NULL,
 document_id BIGINT UNSIGNED NOT NULL,
 original_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (message_id,position),
 UNIQUE KEY uq_onsite_office_msg_doc (message_id,document_id),
 CONSTRAINT fk_onsite_office_msg_doc_message FOREIGN KEY (message_id) REFERENCES office_onsite_office_messages(message_id),
 CONSTRAINT fk_onsite_office_msg_doc_document FOREIGN KEY (document_id) REFERENCES office_documents(id),
 CONSTRAINT fk_onsite_office_msg_doc_original FOREIGN KEY (original_id) REFERENCES office_document_originals(id),
 CONSTRAINT chk_onsite_office_msg_doc_pos CHECK (position BETWEEN 1 AND 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
