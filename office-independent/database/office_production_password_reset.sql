-- Apply only through the approved production schema deployment, as migration administrator.
-- Explicit database qualification prevents accidental installation in Sandbox.
CREATE TABLE IF NOT EXISTS brebo_office_prod.office_production_password_resets (
  operator_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expires_at DATETIME NOT NULL,
  UNIQUE KEY ux_production_password_reset_hash (token_hash),
  KEY ix_production_password_reset_expiry (expires_at),
  CONSTRAINT fk_production_password_reset_operator FOREIGN KEY (operator_id)
    REFERENCES brebo_office_prod.office_operator_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB;
