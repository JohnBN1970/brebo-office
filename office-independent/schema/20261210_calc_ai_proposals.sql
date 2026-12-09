-- Proposal review evidence only. Canonical amounts remain in calculation_lines.
-- Uses the proposal/event identities from PR #2274; no second AI store.
-- An older experimental table requires an explicit compatible migration before the schema flag is enabled.
CREATE TABLE IF NOT EXISTS office_calc_ai_proposals (
    id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    batch_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    draft_id BIGINT UNSIGNED NOT NULL,
    revision_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    proposal_kind ENUM('line','recipe','advice') NOT NULL,
    payload_json MEDIUMTEXT NOT NULL,
    payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    context_json MEDIUMTEXT NOT NULL,
    context_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    advice_text TEXT NOT NULL,
    requested_by BIGINT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL,
    status ENUM('pending','applied','rejected') NOT NULL DEFAULT 'pending',
    reviewed_json MEDIUMTEXT NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME(6) NULL,
    review_reason VARCHAR(1000) NULL,
    applied_at DATETIME(6) NULL,
    applied_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    KEY idx_calc_ai_draft(draft_id,status),
    KEY idx_calc_ai_batch(batch_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS office_calc_ai_proposal_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    proposal_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_type ENUM('created','accepted','adjusted','rejected','applied') NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    event_at DATETIME(6) NOT NULL,
    details MEDIUMTEXT NOT NULL,
    KEY idx_ai_event_proposal(proposal_id,id),
    CONSTRAINT fk_calc_ai_event_proposal FOREIGN KEY(proposal_id) REFERENCES office_calc_ai_proposals(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
