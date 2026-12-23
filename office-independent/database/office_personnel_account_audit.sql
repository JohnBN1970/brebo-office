CREATE TABLE IF NOT EXISTS office_personnel_account_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    person_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    actor_operator_id BIGINT UNSIGNED NULL,
    event_type VARCHAR(40) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_personnel_account_audit_person (person_id,id),
    KEY idx_personnel_account_audit_operator (operator_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
