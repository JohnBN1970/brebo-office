CREATE TABLE IF NOT EXISTS office_ai_knowledge_withdrawals (
    knowledge_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision INT UNSIGNED NOT NULL,
    withdrawn_by VARCHAR(191) NOT NULL,
    withdrawn_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    reason VARCHAR(1000) NOT NULL,
    PRIMARY KEY (knowledge_id, revision),
    CONSTRAINT fk_ai_knowledge_withdrawal_revision FOREIGN KEY (knowledge_id, revision)
        REFERENCES office_ai_knowledge_revisions (knowledge_id, revision),
    CHECK (CHAR_LENGTH(TRIM(reason)) > 0),
    CHECK (CHAR_LENGTH(TRIM(withdrawn_by)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
