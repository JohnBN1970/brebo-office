-- Additive, native Office-test only; approved supplier-layout revisions.
CREATE TABLE IF NOT EXISTS office_material_supplier_profile_revisions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 supplier_id INT UNSIGNED NOT NULL,
 relation_id BIGINT UNSIGNED NOT NULL,
 layout_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT UNSIGNED NOT NULL,
 profile_json TEXT NOT NULL,
 source_reference VARCHAR(255) NOT NULL,
 source_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 archive_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 comparison_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_operator_id VARCHAR(128) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_material_profile_revision (supplier_id,layout_sha256,revision),
 CONSTRAINT fk_material_profile_supplier FOREIGN KEY (supplier_id) REFERENCES brebo_supplier(id),
 CONSTRAINT fk_material_profile_relation FOREIGN KEY (relation_id) REFERENCES office_crm_relations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
