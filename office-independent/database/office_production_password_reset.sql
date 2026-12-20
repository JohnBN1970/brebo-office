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

-- Source-only request queue, installed only through the separately approved
-- production schema and runtime release. Store no raw submitted email or token.
CREATE TABLE IF NOT EXISTS brebo_office_prod.office_production_recovery_requests (
  address_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
  verified_address TINYINT(1) NOT NULL DEFAULT 0,
  requested_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  KEY ix_production_recovery_request_expiry (expires_at),
  KEY ix_production_recovery_request_capacity (verified_address,expires_at),
  KEY ix_production_recovery_request_order (requested_at,address_hash)
) ENGINE=InnoDB;
