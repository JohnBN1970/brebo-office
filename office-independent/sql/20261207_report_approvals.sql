CREATE TABLE IF NOT EXISTS office_report_approvals (
    context_type VARCHAR(16) NOT NULL,
    context_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'submitted',
    snapshot_hash CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    submitted_by VARCHAR(191) NOT NULL,
    submitted_at DATETIME(6) NOT NULL,
    reviewed_by VARCHAR(191) NULL,
    reviewed_at DATETIME(6) NULL,
    review_comment TEXT NULL,
    PRIMARY KEY (
        context_type,context_id,report_id,revision
    ),
    CHECK (context_type IN ('deal','project')),
    CHECK (revision>0),
    CHECK (status IN ('submitted','approved','rejected')),
    CHECK (
        (
            status='submitted'
            AND reviewed_by IS NULL
            AND reviewed_at IS NULL
        )
        OR
        (
            status IN ('approved','rejected')
            AND reviewed_by IS NOT NULL
            AND reviewed_at IS NOT NULL
            AND reviewed_by<>submitted_by
        )
    ),
    CHECK (
        status<>'rejected'
        OR (
            review_comment IS NOT NULL
            AND CHAR_LENGTH(TRIM(review_comment))>0
        )
    )
) ENGINE=InnoDB;
