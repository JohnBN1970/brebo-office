# Office-test Engineering — read-only preflight checklist

**Prepared only. Not executed against Office-test.** Branch: `feature/office-glass-agent-proposals-20261208`, PR #2276. CI acceptance baseline: `aab37527eb9bc38d2cd2b1a85b26ab606920dbd8` (successful isolated CI). No deployment or database mutation is authorized by this checklist.

## 1. Verify deployed code and configuration (read-only)
On the Office-test host, from the existing deployed checkout, inspect the current commit with `git rev-parse HEAD` and compare with the PR commit. Do **not** checkout, pull, restart services or change files.

Check only the **presence and enabled/disabled state** of `OFFICE_BASE_PATH`, `OFFICE_PUBLIC_HOST`, `OFFICE_NATIVE_PROJECTS_ENABLED`, `OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED` and `OFFICE_TEST_ENGINEERING_ENABLED`. Never print database credentials, environment dumps or cookie/session values. Confirm HTTPS and host routing without making authenticated state-changing requests.

## 2. Verify schema using a read-only database account
Connect only to the configured Office-test database, with a SELECT-only account; do not use CI credentials. Before inspecting anything, confirm `SELECT DATABASE()` equals the intended Office-test database and abort otherwise.

Run this read-only SQL (metadata only):

```sql
SELECT TABLE_NAME
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'office_projects',
    'office_project_memberships',
    'office_project_buildings',
    'office_operator_accounts',
    'office_operator_sessions',
    'office_engineering_memos',
    'office_engineering_questions',
    'office_engineering_events'
  )
ORDER BY TABLE_NAME;
```

Expected: all eight table names. If any are missing, **BLOCKED**; do not apply migrations.

Confirm columns, without reading customer rows:

```sql
SELECT TABLE_NAME, COLUMN_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
    'office_operator_accounts',
    'office_operator_sessions',
    'office_project_memberships',
    'office_engineering_memos',
    'office_engineering_questions',
    'office_engineering_events'
  )
ORDER BY TABLE_NAME, ORDINAL_POSITION;
```

Check the deployed PHP code expects the same column names and semantics (notably operator session expiry/revocation and project membership `read`/`manage`). Never expose `token_hash` values.

## 3. Test identity and project readiness (metadata only)
Request approval of a disposable Office-test project/building and three separate test users: author with manage permission, independent reviewer with manage permission, and read-only observer. A fourth inactive account is optional for negative checks. Before any write test, confirm all three are active, belong to the **same disposable project** with the required permissions, and that the building belongs to it. Report only counts and pseudonymous test labels, never session tokens or personal identifiers.

## 4. Report and decision
Record: date/time, deployed SHA, feature-flag booleans, schema presence (8/8), role readiness (3/3), disposable fixture readiness and any mismatches. Mark one of:
- **READY FOR AUTHORIZATION** — deployed PR code, flags, schema and test identities verified, but no state-changing test yet.
- **BLOCKED** — any prerequisite missing; stop without modifying anything.
- **NOT VERIFIED** — no authorized read-only access to Office-test.

This preflight is not a release or functional acceptance. A separate explicit go-ahead is required before deployment, migrations, flag changes or any real approval POST.
