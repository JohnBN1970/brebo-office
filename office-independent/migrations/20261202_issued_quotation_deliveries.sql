-- Review-only migration: records a transport-confirmed delivery, not a send attempt.
CREATE TABLE IF NOT EXISTS office_issued_quotation_deliveries (
  quotation_id BIGINT UNSIGNED NOT NULL,
  quotation_version INT UNSIGNED NOT NULL,
  document_sha256 CHAR(64) NOT NULL,
  recipient VARCHAR(254) NOT NULL,
  transport_reference VARCHAR(255) NOT NULL,
  confirmed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (quotation_id,quotation_version),
  UNIQUE KEY uq_issued_quotation_transport_reference (transport_reference),
  CONSTRAINT fk_issued_quotation_delivery_document FOREIGN KEY (quotation_id,quotation_version)
    REFERENCES office_issued_quotation_documents(quotation_id,quotation_version)
) ENGINE=InnoDB;
