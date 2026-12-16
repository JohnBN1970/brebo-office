-- Review-only. Requires verified backup and schema preflight before activation.
CREATE TABLE IF NOT EXISTS office_mail_quotation_attachment_evidence (
  mail_delivery_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  transport_reference VARCHAR(255) NOT NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_mail_quotation_attachment_delivery
    FOREIGN KEY (mail_delivery_id) REFERENCES office_mail_outbound_deliveries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
