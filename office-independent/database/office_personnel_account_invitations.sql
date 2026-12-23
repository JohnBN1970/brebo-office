CREATE TABLE IF NOT EXISTS office_personnel_account_invitations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    person_id BIGINT UNSIGNED NOT NULL,
    operator_id BIGINT UNSIGNED NULL,
    email VARCHAR(190) NOT NULL,
    token_hash CHAR(64) NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'pending',
    created_by_operator_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    sent_at DATETIME NULL,
    accepted_at DATETIME NULL,
    UNIQUE KEY uq_personnel_invitation_token (token_hash),
    KEY ix_personnel_invitation_person (person_id),
    KEY ix_personnel_invitation_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
