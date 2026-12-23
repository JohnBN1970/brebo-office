CREATE TABLE IF NOT EXISTS office_personnel_role_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    person_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    previous_roles TEXT NOT NULL,
    new_roles TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_personnel_role_history (person_id,id),
    FOREIGN KEY (person_id)
        REFERENCES office_inzet_people(id),
    FOREIGN KEY (operator_id)
        REFERENCES office_operator_accounts(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
