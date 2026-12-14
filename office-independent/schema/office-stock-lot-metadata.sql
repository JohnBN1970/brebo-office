CREATE TABLE IF NOT EXISTS office_stock_lot_policy_events (
  catalogue_article_id BIGINT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  article_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  position_id BIGINT UNSIGNED NOT NULL,
  method ENUM('FIFO','FEFO') NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (catalogue_article_id,revision),
  CONSTRAINT fk_stock_lot_policy_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CHECK (revision>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS office_stock_lot_evidence_events (
  receipt_id BIGINT UNSIGNED NOT NULL,
  revision BIGINT UNSIGNED NOT NULL,
  position_id BIGINT UNSIGNED NOT NULL,
  article_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  receipt_quantity_milli BIGINT UNSIGNED NOT NULL,
  receipt_received_at DATETIME NOT NULL,
  single_lot TINYINT UNSIGNED NOT NULL,
  lot_code VARCHAR(120) NOT NULL,
  expiry_kind ENUM('dated','not_applicable','unknown') NOT NULL,
  expires_on DATE NULL,
  quality_state ENUM('verified_usable','quarantine','unknown') NOT NULL,
  evidence_ref VARCHAR(500) NOT NULL,
  actor_id BIGINT UNSIGNED NOT NULL,
  reason VARCHAR(500) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (receipt_id,revision),
  CONSTRAINT fk_stock_lot_evidence_receipt FOREIGN KEY (receipt_id) REFERENCES office_stock_receipt_allocations(receipt_id),
  CONSTRAINT fk_stock_lot_evidence_position FOREIGN KEY (position_id) REFERENCES office_stock_positions(id),
  CHECK (revision>0 AND receipt_quantity_milli>0 AND single_lot IN (0,1)),
  CHECK ((expiry_kind='dated' AND expires_on IS NOT NULL) OR (expiry_kind<>'dated' AND expires_on IS NULL)),
  CHECK (quality_state<>'verified_usable' OR (single_lot=1 AND lot_code<>'' AND expiry_kind<>'unknown')),
  CHECK (single_lot=1 OR (lot_code='' AND expiry_kind='unknown'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
