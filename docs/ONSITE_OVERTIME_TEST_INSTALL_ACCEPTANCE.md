# OnSite overtime — controlled test installation and acceptance

Branch: `feat/onsite-clock-window-overtime-2539`. Scope: **office-test only**. Never enable production flags as part of this work.

## Release gates (all required)

1. Review PHP syntax, static analysis, tests and security of the new grant command, form, read path and POST endpoint. A committed test file is **not** evidence of a passing test.
2. Verify the actual test database schema and existing project/person IDs, privileges, timezone and migration conventions. Review the SQL from `OfficeInzetOvertimeGrantSchema::statements()` and apply **only** to the test database using the approved migration mechanism. Do not execute DDL on a page request.
3. Confirm both new tables exist with required indexes, FK and audit columns; test insert/rollback in a transaction. Confirm database backups and rollback method.
4. Confirm routing of `/office-test/inzet/overwerk` to `office-independent/public/office-inzet-overtime.php` in the test webserver; the PHP file alone does not establish the route.
5. Only after schema verification and successful tests, enable test flags: `OFFICE_TEST_INZET_OVERTIME_ENABLED`, `OFFICE_TEST_INZET_OVERTIME_SCHEMA_VERIFIED`, `OFFICE_TEST_INZET_OVERTIME_WRITE_ENABLED`. All default disabled.
6. Test logged-in manager form, POST, database record and audit row, OnSite live read and revoke; verify production unchanged.

## Required regression matrix

- Without grant, actual IN at 06:00–18:00; clock stops at 18:00 and missing OUT is marked for review. Never synthesize an OUT.
- Individual grant to 20:00 for project A/person X extends only A/X on the chosen local day; no extension to project B/person Y.
- Team grant expands to current active team only; joining later does not retroactively grant overtime.
- Revoke one grant, audit records revision and identity; active read excludes revoked grants. **Multiple overlapping grants require a defined precedence/revocation policy**; revoking one must not misleadingly imply all overtime was revoked.
- Unauthenticated, inactive operator, non-manager, non-team person, bad CSRF, wrong Origin, GET and disabled flags all reject writes.
- Cross-midnight, DST transitions, clock before 06:00, missing OUT, duplicate IN, overlapping projects, stale/offline polling and interrupted requests are explicitly tested.
- Grant is not hours approval; existing four-eyes controls and immutable raw OnSite evidence remain intact.
- Verify date/time interpretation: database `DATETIME` is local Brussels time, while audit timestamps are UTC. The live reader must use the same convention as the writer.
- Validate duplicate grants, repeat submissions and concurrent grant/revoke behavior before enabling write access.

## Known blockers to resolve before activation

- Current `OfficeInzetOvertimeGrantCommand::grant` does not yet enforce **advance** authorization relative to the intended overtime period. Add and test that policy; backdated authorizations must be rejected.
- The command currently permits multiple active grants for the same person/project/day; define unique effective grant semantics, revision/replacement and precedence. Ensure revocation changes the effective end time predictably.
- The new POST endpoint checks CSRF and calls manager ACL, but confirm its web route, test-only host and deployment mapping. Confirm the form's `person_id` and posted date/time match command inputs.
- The current live clock's status at/after end is `review`; ensure the screen shows frozen elapsed values rather than blanking or losing evidence, and that closed sessions retain raw clock evidence.
- Review migrations for database engine compatibility, MySQL CHECK enforcement and audit immutability. Test the actual migration in office-test before setting schema verified.
- No passing CI, installed test DB migration, browser acceptance, merge or deployment has been established by this document.

## Rollback

Disable `OFFICE_TEST_INZET_OVERTIME_WRITE_ENABLED` immediately; then disable the other overtime flags. Revert the test web deployment if needed. Preserve grant/audit records for investigation; never drop tables or erase raw OnSite events as a routine rollback. Production remains unchanged.

## Acceptance sign-off

Record branch SHA, test DB migration ID, green CI run URL, negative ACL/CSRF results, OnSite scenario evidence, four-eyes review result, reviewer, timestamp and explicit test-only release decision. No production release without separate authorization.
