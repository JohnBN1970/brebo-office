CREATE TABLE IF NOT EXISTS office_personnel_account_lifecycle_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    person_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    actor_operator_id BIGINT UNSIGNED NOT NULL,
    previous_active TINYINT NOT NULL,
    new_active TINYINT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    revoked_sessions INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_person_history (person_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
