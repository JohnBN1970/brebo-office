CREATE TABLE IF NOT EXISTS office_report_number_sequences (
    administration_code VARCHAR(40) NOT NULL,
    issue_year SMALLINT UNSIGNED NOT NULL,
    last_sequence BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (administration_code, issue_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_report_number_receipts (
    administration_code VARCHAR(40) NOT NULL,
    project_id VARCHAR(32) NOT NULL,
    report_id VARCHAR(100)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    report_number VARCHAR(40) NOT NULL,
    issue_year SMALLINT UNSIGNED NOT NULL,
    sequence_number BIGINT UNSIGNED NOT NULL,
    actor_id VARCHAR(191) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (
        administration_code, project_id, report_id, revision
    ),
    UNIQUE KEY uniq_report_number (
        administration_code, report_number
    ),
    UNIQUE KEY uniq_report_sequence (
        administration_code, issue_year, sequence_number
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
