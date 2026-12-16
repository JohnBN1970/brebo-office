-- Read-only preflight for brebo_office_test. Never changes schema or data.
-- Run with a read-only database account against the explicit Office-test database.
SELECT DATABASE() AS selected_database,
       CASE WHEN DATABASE() = 'brebo_office_test' THEN 'OFFICE_TEST'
            ELSE 'WRONG_DATABASE' END AS target_status;
SELECT TABLE_NAME, ENGINE, TABLE_ROWS
FROM information_schema.TABLES
WHERE DATABASE() = 'brebo_office_test' AND TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms',
                     'office_commercial_acceptances','office_projects',
                     'office_calc_crm_drafts', 'office_finance_sales_invoice',
                     'office_finance_sales_context', 'office_finance_sales_delivery',
                     'office_finance_sales_audit', 'office_finance_sales_receipt',
                     'office_finance_sales_issued_document')
ORDER BY TABLE_NAME;
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE DATABASE() = 'brebo_office_test' AND TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms',
                     'office_finance_sales_issued_document')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
FROM information_schema.STATISTICS
WHERE DATABASE() = 'brebo_office_test' AND TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms',
                     'office_finance_sales_issued_document')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
-- Restore evidence and backup freshness must be checked separately.
-- Do not activate OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED until reviewed.

-- Validate the schema used by OfficeSalesIssuedDocument before enabling the archive.
-- This checks structure only. It never reads invoice records or tests Moneybird.
WITH archive_columns AS (
  SELECT COUNT(*) AS column_count,
         COUNT(CASE
           WHEN IS_NULLABLE = 'NO' AND (
                (COLUMN_NAME IN ('invoice_id','delivery_id') AND COLUMN_TYPE LIKE 'bigint%unsigned')
             OR (COLUMN_NAME = 'invoice_number' AND COLUMN_TYPE = 'varchar(128)')
             OR (COLUMN_NAME = 'pdf_bytes' AND DATA_TYPE = 'longblob')
             OR (COLUMN_NAME = 'sha256' AND COLUMN_TYPE = 'char(64)')
             OR (COLUMN_NAME = 'archived_at' AND COLUMN_TYPE = 'varchar(32)')
           ) THEN 1 END) AS expected_columns
  FROM information_schema.COLUMNS
  WHERE DATABASE() = 'brebo_office_test' AND TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'office_finance_sales_issued_document'
), invoice_archive_unique_keys AS (
  SELECT MIN(COLUMN_NAME) AS column_name
  FROM information_schema.STATISTICS
  WHERE DATABASE() = 'brebo_office_test' AND TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'office_finance_sales_issued_document'
    AND NON_UNIQUE = 0
  GROUP BY INDEX_NAME
  HAVING COUNT(*) = 1 AND SUM(SUB_PART IS NOT NULL) = 0
)
SELECT CASE
  WHEN NOT (DATABASE() <=> 'brebo_office_test') THEN 'WRONG_DATABASE'
  WHEN NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'office_finance_sales_issued_document'
  ) THEN 'MISSING'
  WHEN NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'office_finance_sales_issued_document'
      AND TABLE_TYPE = 'BASE TABLE' AND ENGINE = 'InnoDB'
  ) OR column_count <> 6 OR expected_columns <> 6
     OR NOT EXISTS (SELECT 1 FROM invoice_archive_unique_keys WHERE column_name = 'invoice_id')
     OR NOT EXISTS (SELECT 1 FROM invoice_archive_unique_keys WHERE column_name = 'delivery_id')
    THEN 'MISMATCH'
  ELSE 'PASS'
END AS sales_pdf_archive_schema
FROM archive_columns;
