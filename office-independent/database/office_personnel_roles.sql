CREATE TABLE IF NOT EXISTS office_personnel_roles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(40) NOT NULL,
    label VARCHAR(100) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY uq_personnel_role_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_personnel_role_links (
    person_id BIGINT UNSIGNED NOT NULL,
    role_id BIGINT UNSIGNED NOT NULL,
    assigned_by_operator_id BIGINT UNSIGNED NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (person_id,role_id),
    KEY idx_personnel_role (role_id),
    FOREIGN KEY (person_id)
        REFERENCES office_inzet_people(id),
    FOREIGN KEY (role_id)
        REFERENCES office_personnel_roles(id),
    FOREIGN KEY (assigned_by_operator_id)
        REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO office_personnel_roles
(code,label,sort_order) VALUES
('director','Directie',10),
('manager','Manager',20),
('project_manager','Projectleider',30),
('work_preparation','Werkvoorbereider',40),
('estimator','Calculator',50),
('site_supervisor','Uitvoerder',60),
('installer','Monteur',70),
('warehouse','Magazijnmedewerker',80),
('sales','Sales',90),
('finance','Financieel medewerker',100),
('administration','Administratief medewerker',110),
('inspector_advisor','Inspecteur / adviseur',120);
