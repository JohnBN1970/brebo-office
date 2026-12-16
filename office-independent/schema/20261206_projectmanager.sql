CREATE TABLE IF NOT EXISTS office_projectmanager_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id BIGINT UNSIGNED NOT NULL,
    record_type VARCHAR(64) NOT NULL,
    record_key VARCHAR(64) NOT NULL,
    title VARCHAR(255) NOT NULL DEFAULT '',
    payload JSON NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    archived_at DATETIME NULL,
    created_by_operator_id BIGINT UNSIGNED NOT NULL,
    updated_by_operator_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pm_record
        (project_id, record_type, record_key),
    KEY idx_pm_project
        (project_id, record_type, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_projectmanager_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_id BIGINT UNSIGNED NOT NULL,
    project_id BIGINT UNSIGNED NOT NULL,
    revision INT UNSIGNED NOT NULL,
    action VARCHAR(32) NOT NULL,
    payload JSON NOT NULL,
    operator_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pm_history (record_id, revision),
    KEY idx_pm_history_project (project_id),
    CONSTRAINT fk_pm_history_record
        FOREIGN KEY (record_id)
        REFERENCES office_projectmanager_records(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_projectmanager_document_links (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id BIGINT UNSIGNED NOT NULL,
    record_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    created_by_operator_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_pm_document (record_id, document_id),
    KEY idx_pm_document_project (project_id),
    CONSTRAINT fk_pm_document_record
        FOREIGN KEY (record_id)
        REFERENCES office_projectmanager_records(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
