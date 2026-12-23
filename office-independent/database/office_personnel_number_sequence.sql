CREATE TABLE IF NOT EXISTS office_personnel_number_sequence (
    sequence_key VARCHAR(40) NOT NULL PRIMARY KEY,
    last_number BIGINT UNSIGNED NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL
        DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO office_personnel_number_sequence
    (sequence_key, last_number)
VALUES ('BREBO-P', 0);
