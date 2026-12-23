ALTER TABLE office_stock_positions
  ADD COLUMN quarantined_milli BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER reserved_milli,
  ADD CONSTRAINT chk_stock_quarantine_balance CHECK (
    (physical_milli IS NULL AND reserved_milli=0 AND quarantined_milli=0)
    OR (physical_milli IS NOT NULL AND reserved_milli+quarantined_milli<=physical_milli)
  );

ALTER TABLE office_stock_events
  MODIFY event_type ENUM(
    'count','reserve','release','receive','issue','return',
    'release_receipt','issue_receipt','return_receipt',
    'quarantine_return','quarantine_receipt_return','quarantine_release','quarantine_dispose'
  ) NOT NULL;
