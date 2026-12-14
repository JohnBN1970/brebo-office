CREATE TABLE IF NOT EXISTS office_innovation_ideas (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    idea_uuid CHAR(32) NOT NULL,
    created_by_operator_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(32) NOT NULL,
    title VARCHAR(160) NOT NULL,
    problem MEDIUMTEXT NOT NULL,
    proposal MEDIUMTEXT NOT NULL,
    expected_benefit TEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'new',
    priority VARCHAR(16) NOT NULL DEFAULT 'normal',
    assessment MEDIUMTEXT NOT NULL,
    decision_reason TEXT NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_innovation_idea_uuid (idea_uuid),
    KEY idx_innovation_actor_created (created_by_operator_id,created_at),
    KEY idx_innovation_status_created (status,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_innovation_idea_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_uuid CHAR(32) NOT NULL,
    idea_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    action VARCHAR(24) NOT NULL,
    from_status VARCHAR(24) NOT NULL DEFAULT '',
    to_status VARCHAR(24) NOT NULL,
    assessment MEDIUMTEXT NOT NULL,
    reason TEXT NOT NULL,
    priority VARCHAR(16) NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_innovation_event_uuid (event_uuid),
    UNIQUE KEY uq_innovation_idea_revision (idea_id,revision),
    KEY idx_innovation_idea_events (idea_id,created_at),
    CONSTRAINT fk_innovation_idea_event FOREIGN KEY (idea_id)
        REFERENCES office_innovation_ideas(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
