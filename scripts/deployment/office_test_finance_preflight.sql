-- Read-only preflight for brebo_office_test. Never changes schema or data.
-- Run with a read-only database account against the explicit Office-test database.
SELECT DATABASE() AS selected_database;
SELECT TABLE_NAME, ENGINE, TABLE_ROWS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms',
                     'office_commercial_acceptances','office_projects',
                     'office_calc_crm_drafts')
ORDER BY TABLE_NAME;
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, COLUMN_NAME, SEQ_IN_INDEX
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('office_project_contracts','office_project_terms')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
-- Restore evidence and backup freshness must be checked separately.
-- Do not activate OFFICE_PROJECT_FINANCE_SCHEMA_VERIFIED until reviewed.
