CREATE TABLE IF NOT EXISTS office_ai_knowledge_revisions (
    knowledge_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    scope_type ENUM('company','deal','project') NOT NULL,
    scope_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    domain_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(255) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    source_reference VARCHAR(1000) NOT NULL,
    content_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    authored_by VARCHAR(191) NOT NULL,
    authored_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    status ENUM('draft','approved','withdrawn') NOT NULL DEFAULT 'draft',
    approved_by VARCHAR(191) NULL,
    approved_at DATETIME(6) NULL,
    PRIMARY KEY (knowledge_id, revision),
    KEY knowledge_scope (scope_type, scope_id, domain_code, status),
    CHECK (revision > 0),
    CHECK (CHAR_LENGTH(TRIM(source_reference)) > 0),
    CHECK (CHAR_LENGTH(TRIM(authored_by)) > 0),
    CHECK ((status = 'draft' AND approved_by IS NULL AND approved_at IS NULL)
        OR (status = 'approved' AND approved_by IS NOT NULL AND approved_at IS NOT NULL
            AND approved_by <> authored_by)
        OR status = 'withdrawn')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
