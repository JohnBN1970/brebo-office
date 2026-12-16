-- Review-only migration. Install after verifying existing quotation identity and output storage.
-- Generation is not delivery: transport evidence must be stored separately.
CREATE TABLE IF NOT EXISTS office_issued_quotation_documents (
  quotation_id BIGINT UNSIGNED NOT NULL,
  quotation_version INT UNSIGNED NOT NULL,
  quotation_number VARCHAR(48) NOT NULL,
  snapshot_sha256 CHAR(64) NOT NULL,
  document_reference VARCHAR(255) NOT NULL,
  document_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (quotation_id,quotation_version),
  UNIQUE KEY uq_issued_quotation_document_reference (document_reference),
  CONSTRAINT fk_issued_quotation_document_version FOREIGN KEY (quotation_id,quotation_version)
    REFERENCES office_order_quotation_numbers(quotation_id,quotation_version)
) ENGINE=InnoDB;
