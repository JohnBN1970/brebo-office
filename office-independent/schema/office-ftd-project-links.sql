CREATE TABLE IF NOT EXISTS office_ftd_project_links (
  source_instance VARBINARY(128) NOT NULL,
  source_id BIGINT UNSIGNED NOT NULL,
  source_generation BIGINT UNSIGNED NOT NULL,
  office_project_id BIGINT UNSIGNED NOT NULL,
  source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  linked_by_operator_id BIGINT UNSIGNED NOT NULL,
  link_kind VARCHAR(12) NOT NULL,
  reason VARCHAR(500) NOT NULL,
  linked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (source_instance,source_id,source_generation),
  UNIQUE KEY uq_ftd_office_project (office_project_id),
  CONSTRAINT fk_ftd_link_project FOREIGN KEY (office_project_id) REFERENCES office_projects(id),
  CONSTRAINT fk_ftd_link_operator FOREIGN KEY (linked_by_operator_id) REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
