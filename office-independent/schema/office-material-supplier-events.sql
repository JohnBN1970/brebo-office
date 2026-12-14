-- Native Office-test only; keep existing CRM identities and SALES supplier rows.
CREATE TABLE IF NOT EXISTS office_material_supplier_events (
 supplier_id INT UNSIGNED NOT NULL PRIMARY KEY,
 relation_id BIGINT UNSIGNED NOT NULL,
 actor_operator_id VARCHAR(128) NOT NULL,
 action VARCHAR(16) NOT NULL,
 supplier_code VARCHAR(64) NOT NULL,
 supplier_name VARCHAR(255) NOT NULL,
 relation_name VARCHAR(255) NOT NULL,
 reason VARCHAR(500) NOT NULL,
 created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_material_supplier_relation (relation_id),
 CONSTRAINT fk_material_event_supplier FOREIGN KEY (supplier_id) REFERENCES brebo_supplier(id),
 CONSTRAINT fk_material_event_relation FOREIGN KEY (relation_id) REFERENCES office_crm_relations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
