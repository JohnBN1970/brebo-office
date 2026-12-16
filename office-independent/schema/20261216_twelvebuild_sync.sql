-- Office-test only through a registered, privileged additive migration.
CREATE TABLE office_twelvebuild_sync_state (
    id TINYINT UNSIGNED NOT NULL,
    generation BIGINT UNSIGNED NOT NULL,
    last_success_at DATETIME NULL,
    recent_count INT UNSIGNED NOT NULL,
    archive_count INT UNSIGNED NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE office_twelvebuild_invitations (
    external_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    collection ENUM('recent','archive') NOT NULL,
    source_status VARCHAR(100) NOT NULL,
    source_last_updated VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    project_name VARCHAR(255) NOT NULL,
    contractor_name VARCHAR(255) NULL,
    contractor_coc VARCHAR(64) NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    seen_generation BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (external_id),
    KEY ix_twelvebuild_collection_generation (collection, seen_generation)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO office_twelvebuild_sync_state (id, generation, last_success_at, recent_count, archive_count) VALUES (1, 0, NULL, 0, 0);
