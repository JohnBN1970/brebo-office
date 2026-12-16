CREATE TABLE IF NOT EXISTS office_report_approval_manifests (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    manifest_json LONGTEXT NOT NULL,
    manifest_hash CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (
        context_type,context_id,report_id,revision
    ),
    CHECK (JSON_VALID(manifest_json)),
    CHECK (revision>0)
) ENGINE=InnoDB;
