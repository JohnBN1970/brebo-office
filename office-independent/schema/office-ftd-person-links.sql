CREATE TABLE IF NOT EXISTS office_ftd_person_links (
  source_instance VARBINARY(128) NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  source_generation BIGINT UNSIGNED NOT NULL,
  office_person_id BIGINT UNSIGNED NOT NULL,
  review_project_id BIGINT UNSIGNED NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  linked_by_operator_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  linked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY(source_instance,source_id,source_generation),
  UNIQUE KEY uq_ftd_person_target(office_person_id),
  CONSTRAINT fk_ftd_person_target FOREIGN KEY(office_person_id) REFERENCES office_inzet_people(id),
  CONSTRAINT fk_ftd_person_operator FOREIGN KEY(linked_by_operator_id) REFERENCES office_operator_accounts(id),
  CONSTRAINT fk_ftd_person_review_project FOREIGN KEY(review_project_id) REFERENCES office_projects(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
