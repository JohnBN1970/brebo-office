CREATE TABLE IF NOT EXISTS office_finance_sales_issued_document (
      invoice_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
      invoice_number VARCHAR(128) NOT NULL,
      delivery_id BIGINT UNSIGNED NOT NULL UNIQUE,
      pdf_bytes LONGBLOB NOT NULL,
      sha256 CHAR(64) NOT NULL,
      archived_at VARCHAR(32) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
