CREATE TABLE IF NOT EXISTS office_calc_ai_proposals (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    draft_id BIGINT UNSIGNED NOT NULL,
    line_id VARCHAR(60) NOT NULL,
    revision_token VARCHAR(128) NOT NULL,
    field_name ENUM(
        'quantity',
        'labor_norm',
        'unit_price'
    ) NOT NULL,
    original_value DECIMAL(16,4) NOT NULL,
    proposed_value DECIMAL(16,4) NOT NULL,
    reviewed_value DECIMAL(16,4) NULL,
    reason TEXT NOT NULL,
    source_reference VARCHAR(1000) NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    status ENUM(
        'pending',
        'accepted',
        'adjusted',
        'rejected',
        'applied',
        'expired'
    ) NOT NULL DEFAULT 'pending',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    review_reason VARCHAR(1000) NULL,
    applied_at DATETIME(6) NULL,
    PRIMARY KEY (id),
    KEY idx_calc_ai_draft (draft_id, status),
    KEY idx_calc_ai_line (draft_id, line_id),
    CHECK (original_value >= 0),
    CHECK (proposed_value >= 0),
    CHECK (reviewed_value IS NULL OR reviewed_value >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_calc_ai_proposal_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    proposal_id CHAR(32) CHARACTER SET ascii
        COLLATE ascii_bin NOT NULL,
    event_type ENUM(
        'created',
        'accepted',
        'adjusted',
        'rejected',
        'applied',
        'expired'
    ) NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    event_at DATETIME(6) NOT NULL
        DEFAULT CURRENT_TIMESTAMP(6),
    details TEXT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_ai_event_proposal (proposal_id, id),
    FOREIGN KEY (proposal_id)
        REFERENCES office_calc_ai_proposals(id)
        ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
