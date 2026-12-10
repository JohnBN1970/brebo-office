CREATE TABLE IF NOT EXISTS office_crm_relation_types (
 code VARCHAR(32) NOT NULL PRIMARY KEY,
 label VARCHAR(100) NOT NULL,
 active TINYINT(1) NOT NULL DEFAULT 1,
 sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT IGNORE INTO office_crm_relation_types(code,label,sort_order) VALUES
 ('contractor','Aannemer',10),('manager','Beheerder',20),('private','Particulier',30),('school','School',40),('care','Zorg',50),('business','Bedrijf',60);
CREATE TABLE IF NOT EXISTS office_crm_relation_type_links (
 relation_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
 type_code VARCHAR(32) NOT NULL,
 CONSTRAINT fk_crm_type_relation FOREIGN KEY (relation_id) REFERENCES office_crm_relations(id),
 CONSTRAINT fk_crm_type_catalog FOREIGN KEY (type_code) REFERENCES office_crm_relation_types(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
