CREATE TABLE IF NOT EXISTS office_personnel_role_catalog_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    role_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    previous_definition TEXT NULL,
    new_definition TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_role_catalog_history (role_id,id),
    FOREIGN KEY (role_id)
        REFERENCES office_personnel_roles(id),
    FOREIGN KEY (operator_id)
        REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
