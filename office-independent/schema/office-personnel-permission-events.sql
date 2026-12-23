CREATE TABLE IF NOT EXISTS office_personnel_permission_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_operator_id BIGINT UNSIGNED NOT NULL,
    target_operator_id BIGINT UNSIGNED NOT NULL,
    person_id BIGINT UNSIGNED NOT NULL,
    module VARCHAR(32) NOT NULL,
    permission VARCHAR(32) NOT NULL,
    action ENUM('grant','revoke') NOT NULL,
    reason VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_person_history (person_id,created_at),
    KEY idx_target_history (target_operator_id,created_at),
    KEY idx_actor_history (actor_operator_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
