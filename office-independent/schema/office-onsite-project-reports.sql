-- An OnSite submission is an employee-originated report, not a second project,
-- quality, procurement or document administration. Attachments use Office originals.
CREATE TABLE IF NOT EXISTS office_onsite_project_reports (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
 project_id BIGINT UNSIGNED NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 wbs_node_id BIGINT UNSIGNED NULL,
 release_revision INT UNSIGNED NULL,
 kind VARCHAR(32) NOT NULL,
 source_language VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
 original_text TEXT NOT NULL,
 material_request_json TEXT NULL,
 payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 reviewed_by BIGINT UNSIGNED NULL,
 reviewed_at TIMESTAMP NULL DEFAULT NULL,
 review_note TEXT NULL,
 KEY idx_onsite_report_project (project_id,received_at,event_id),
 KEY idx_onsite_report_person (person_id,received_at),
 CONSTRAINT fk_onsite_report_project FOREIGN KEY (project_id) REFERENCES office_projects(id),
 CONSTRAINT fk_onsite_report_person FOREIGN KEY (person_id) REFERENCES office_inzet_people(id),
 CONSTRAINT fk_onsite_report_package FOREIGN KEY (project_id,wbs_node_id,release_revision)
   REFERENCES office_onsite_package_releases(project_id,wbs_node_id,release_revision),
 CONSTRAINT fk_onsite_report_reviewer FOREIGN KEY (reviewed_by) REFERENCES office_operator_accounts(id),
 CONSTRAINT chk_onsite_report_package CHECK ((wbs_node_id IS NULL AND release_revision IS NULL)
   OR (wbs_node_id IS NOT NULL AND release_revision IS NOT NULL)),
 CONSTRAINT chk_onsite_report_kind CHECK (kind IN ('progress','question','defect','safety','material_request','ready'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_onsite_report_documents (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 position TINYINT UNSIGNED NOT NULL,
 document_id BIGINT UNSIGNED NOT NULL,
 original_id BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY (event_id,position),
 UNIQUE KEY uq_onsite_report_document (document_id),
 CONSTRAINT fk_onsite_report_attachment FOREIGN KEY (event_id) REFERENCES office_onsite_project_reports(event_id),
 CONSTRAINT fk_onsite_report_document FOREIGN KEY (document_id) REFERENCES office_documents(id),
 CONSTRAINT fk_onsite_report_original FOREIGN KEY (original_id) REFERENCES office_document_originals(id),
 CONSTRAINT chk_onsite_report_position CHECK (position BETWEEN 1 AND 2)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
