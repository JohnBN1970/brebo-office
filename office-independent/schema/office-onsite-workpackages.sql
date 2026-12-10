-- Additive Office-native publication metadata, not a second WBS or document store.
-- Apply only through the reviewed Office-test migration and preflight.
CREATE TABLE IF NOT EXISTS office_onsite_package_releases (
 project_id BIGINT UNSIGNED NOT NULL,
 wbs_node_id BIGINT UNSIGNED NOT NULL,
 release_revision INT UNSIGNED NOT NULL,
 wbs_revision INT UNSIGNED NOT NULL,
 instructions TEXT NOT NULL,
 released_by BIGINT UNSIGNED NOT NULL,
 released_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (project_id,wbs_node_id,release_revision),
 CONSTRAINT fk_onsite_package_wbs FOREIGN KEY (project_id,wbs_node_id) REFERENCES office_project_wbs_nodes(project_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_onsite_package_recipients (
 project_id BIGINT UNSIGNED NOT NULL,
 wbs_node_id BIGINT UNSIGNED NOT NULL,
 release_revision INT UNSIGNED NOT NULL,
 person_id BIGINT UNSIGNED NOT NULL,
 acknowledged_at TIMESTAMP NULL DEFAULT NULL,
 PRIMARY KEY (project_id,wbs_node_id,release_revision,person_id),
 KEY idx_onsite_package_person (person_id,project_id),
 CONSTRAINT fk_onsite_package_recipient_release FOREIGN KEY (project_id,wbs_node_id,release_revision)
   REFERENCES office_onsite_package_releases(project_id,wbs_node_id,release_revision),
 CONSTRAINT fk_onsite_package_recipient_person FOREIGN KEY (person_id) REFERENCES office_inzet_people(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_onsite_package_documents (
 project_id BIGINT UNSIGNED NOT NULL,
 wbs_node_id BIGINT UNSIGNED NOT NULL,
 release_revision INT UNSIGNED NOT NULL,
 document_id BIGINT UNSIGNED NOT NULL,
 original_id BIGINT UNSIGNED NOT NULL,
 category VARCHAR(32) NOT NULL,
 PRIMARY KEY (project_id,wbs_node_id,release_revision,document_id),
 CONSTRAINT fk_onsite_package_document_release FOREIGN KEY (project_id,wbs_node_id,release_revision)
   REFERENCES office_onsite_package_releases(project_id,wbs_node_id,release_revision),
 CONSTRAINT fk_onsite_package_document FOREIGN KEY (document_id) REFERENCES office_documents(id),
 CONSTRAINT fk_onsite_package_original FOREIGN KEY (original_id) REFERENCES office_document_originals(id),
 CONSTRAINT chk_onsite_package_document_category CHECK (category IN ('drawing','detail','product_sheet','instruction','order_form','safety','quality','other'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
