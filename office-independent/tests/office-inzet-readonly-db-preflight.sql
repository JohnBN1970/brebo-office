-- BREBO Office Inzet: read-only test database inspection
-- Run ONLY using a verified SELECT-only account on the explicitly approved
-- isolated Office-test database. Do not run on production.
-- First run the two identity statements and manually confirm the target.
SELECT DATABASE() AS selected_database, CURRENT_USER() AS effective_account;
SELECT @@hostname AS server_hostname, @@read_only AS server_read_only;
-- Required schema fields: compare to Office code before any data checks.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
AND TABLE_NAME IN ('office_projects','office_project_memberships',
'office_operator_accounts','office_inzet_people','office_inzet_project_team',
'office_account_personnel_links','office_inzet_availability','office_inzet_shifts')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
-- Schema indexes; metadata only.
SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
AND TABLE_NAME IN ('office_project_memberships','office_inzet_project_team',
'office_account_personnel_links','office_inzet_availability','office_inzet_shifts')
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;
-- The following statements REQUIRE prior verification that the tables exist.
-- Return aggregate counts only: no names, personnel numbers or raw shifts.
SELECT 'people_active' AS check_name, COUNT(*) AS count_value FROM office_inzet_people WHERE active=1
UNION ALL SELECT 'team_links', COUNT(*) FROM office_inzet_project_team
UNION ALL SELECT 'account_links', COUNT(*) FROM office_account_personnel_links
UNION ALL SELECT 'shifts', COUNT(*) FROM office_inzet_shifts
UNION ALL SELECT 'availability', COUNT(*) FROM office_inzet_availability;
SELECT availability_kind, COUNT(*) AS count_value
FROM office_inzet_availability GROUP BY availability_kind ORDER BY availability_kind;
SELECT status, COUNT(*) AS count_value
FROM office_inzet_shifts GROUP BY status ORDER BY status;
-- Foreign-reference consistency, aggregates only.
SELECT 'team_missing_person' AS check_name, COUNT(*) AS count_value
FROM office_inzet_project_team t LEFT JOIN office_inzet_people p ON p.id=t.person_id WHERE p.id IS NULL
UNION ALL SELECT 'team_missing_project', COUNT(*)
FROM office_inzet_project_team t LEFT JOIN office_projects p ON p.id=t.project_id WHERE p.id IS NULL
UNION ALL SELECT 'account_link_missing_identity', COUNT(*)
FROM office_account_personnel_links l
LEFT JOIN office_operator_accounts a ON a.id=l.operator_id
LEFT JOIN office_inzet_people p ON p.id=l.person_id
WHERE a.id IS NULL OR p.id IS NULL
UNION ALL SELECT 'shift_missing_person', COUNT(*)
FROM office_inzet_shifts s LEFT JOIN office_inzet_people p ON p.id=s.person_id
WHERE s.person_id IS NOT NULL AND p.id IS NULL
UNION ALL SELECT 'shift_missing_project', COUNT(*)
FROM office_inzet_shifts s LEFT JOIN office_projects p ON p.id=s.project_id WHERE p.id IS NULL;
-- WARNING: schema/aggregate checks do not establish live user authorization.
-- Keep OFFICE_PROJECT_CAPACITY_GANTT_ENABLED disabled until project-spanning
-- workload and personnel-level ACL have passed integration validation.
