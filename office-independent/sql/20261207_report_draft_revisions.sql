CREATE TABLE IF NOT EXISTS office_report_draft_revisions (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    actor_id VARCHAR(191) NOT NULL,
    draft_json LONGTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (context_type, context_id, report_id, revision),
    CHECK (context_type IN ('deal','project')),
    CHECK (revision > 0),
    CHECK (JSON_VALID(draft_json))
) ENGINE=InnoDB;
