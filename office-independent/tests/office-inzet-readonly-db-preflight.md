# Office-test Inzet/Gantt: read-only database preflight

Target: **isolated Office-test database only**. Never production. Do not run migrations, writes, locks, grants or deployments. This is a manual preflight, not proof of authorization.

## Preconditions
1. Confirm VPS host, selected database name and read-only credentials independently. Stop if the database is not the explicitly approved isolated test database.
2. Connect with a dedicated SELECT-only account. Do not use root/deploy credentials or embed passwords in shell history.
3. Execute only the SQL below. Capture output without personal names, phone numbers, personnel numbers or raw shift rows.

```sql
-- Confirm selected database first; abort if it is not the approved isolated test DB.
SELECT DATABASE() AS selected_database, CURRENT_USER() AS effective_database_account;

-- Required schema objects, column types and nullability.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'office_projects', 'office_project_memberships',
    'office_operator_accounts', 'office_inzet_people',
    'office_inzet_project_team', 'office_account_personnel_links',
    'office_inzet_availability', 'office_inzet_shifts'
  )
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- Inspect constraints and indexes; no application data returned.
SELECT TABLE_NAME, INDEX_NAME, COLUMN_NAME, NON_UNIQUE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'office_project_memberships', 'office_inzet_project_team',
    'office_account_personnel_links', 'office_inzet_shifts',
    'office_inzet_availability'
  )
ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX;

-- Counts only; run these separately ONLY after confirming the tables exist.
SELECT COUNT(*) AS active_people FROM office_inzet_people WHERE active = 1;
SELECT COUNT(*) AS team_links FROM office_inzet_project_team;
SELECT COUNT(*) AS account_person_links FROM office_account_personnel_links;
SELECT COUNT(*) AS shifts FROM office_inzet_shifts;
SELECT COUNT(*) AS availability_intervals FROM office_inzet_availability;

-- Distinct enum-like values: inspect for compatibility with 'available'
-- and cancelled/canceled handling, without disclosing employee identities.
SELECT availability_kind, COUNT(*) AS rows_count
FROM office_inzet_availability GROUP BY availability_kind;
SELECT status, COUNT(*) AS rows_count
FROM office_inzet_shifts GROUP BY status;

-- Aggregate integrity checks: avoid returning personal identifiers.
SELECT COUNT(*) AS orphan_team_people
FROM office_inzet_project_team t LEFT JOIN office_inzet_people p ON p.id=t.person_id
WHERE p.id IS NULL;
SELECT COUNT(*) AS orphan_team_projects
FROM office_inzet_project_team t LEFT JOIN office_projects p ON p.id=t.project_id
WHERE p.id IS NULL;
SELECT COUNT(*) AS orphan_account_links
FROM office_account_personnel_links l
LEFT JOIN office_operator_accounts a ON a.id=l.operator_id
LEFT JOIN office_inzet_people p ON p.id=l.person_id
WHERE a.id IS NULL OR p.id IS NULL;
SELECT COUNT(*) AS orphan_shift_people
FROM office_inzet_shifts s LEFT JOIN office_inzet_people p ON p.id=s.person_id
WHERE s.person_id IS NOT NULL AND p.id IS NULL;
SELECT COUNT(*) AS orphan_shift_projects
FROM office_inzet_shifts s LEFT JOIN office_projects p ON p.id=s.project_id
WHERE p.id IS NULL;
```

## Acceptance gates
- Selected database is confirmed isolated test; effective account is read-only.
- Required columns match the GitHub model (including `office_inzet_people.active`, `office_account_personnel_links.operator_id/person_id`, `office_project_memberships.permission`).
- No orphaned relations; availability and shift statuses are understood.
- Real-identity permission scenarios must be tested separately with test accounts, without exposing personnel records.
- Cross-project workload is currently filtered by project scope in the capacity service: **do not enable** `OFFICE_PROJECT_CAPACITY_GANTT_ENABLED` until this is fixed and tested.

Record PASS/FAIL/NOT_VERIFIED per gate. Never treat schema inspection alone as a passing live authorization test.
