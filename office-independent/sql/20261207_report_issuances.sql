CREATE TABLE IF NOT EXISTS office_report_issuances (
    project_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    administration_code VARCHAR(40) NOT NULL,
    report_number VARCHAR(40) NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    snapshot_hash CHAR(64) NOT NULL,
    manifest_hash CHAR(64) NOT NULL,
    pdf_hash CHAR(64) NOT NULL,
    issued_by VARCHAR(191) NOT NULL,
    issued_at DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (project_id,report_id,revision),
    UNIQUE KEY uq_report_number (
        administration_code,report_number
    ),
    UNIQUE KEY uq_report_document (document_id),
    CHECK (revision>0)
) ENGINE=InnoDB;
