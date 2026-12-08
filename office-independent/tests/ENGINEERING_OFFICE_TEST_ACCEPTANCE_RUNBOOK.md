# Office-test Engineering approval — acceptance runbook (prepared, not executed)

**Scope:** PR #2276, branch `feature/office-glass-agent-proposals-20261208`; validated commit `cef2b1386a01bb8437af6b4f9d4295432235b8a1`. All 25 GitHub Actions workflows succeeded for this commit. VPS isolated `engineering_ci` MariaDB integration and authenticated HTTP approval tests also returned PASS.

**Hard boundaries:** No merge, no production, no VPS deployment, no modification to active Office-test or production databases during preparation. This runbook is not an authorization to run migrations, enable feature flags, create accounts, or mutate live records.

## Gate A — read-only preflight (before any environment changes)
1. Confirm deployed Office-test commit and compare it to PR #2276; **do not claim the PR code is present on Office-test without verifying it**.
2. Verify `OFFICE_BASE_PATH=/office-test`, `OFFICE_TEST_ENGINEERING_ENABLED`, `OFFICE_NATIVE_PROJECTS_ENABLED`, `OFFICE_NATIVE_PROJECTS_SCHEMA_VERIFIED` and host/HTTPS settings by **redacted configuration inspection**. Do not print secrets.
3. Inspect schema presence (read-only) for `office_engineering_memos`, `office_engineering_questions`, `office_engineering_events`, `office_project_buildings`, `office_operator_sessions`, and operator/project permissions. Do not apply SQL.
4. Identify a **dedicated disposable test project and building** and three real authorized test identities (author, independent reviewer, read-only user). Do not use customer data.
5. Record deployed SHA, test case identifiers, operator roles (not tokens), timestamp and rollback contact. If any prerequisite is absent, mark **BLOCKED** and stop.

## Gate B — controlled acceptance (requires separate authorization)
Use HTTPS at `https://office-test.brebobv.nl/office-test/projecten/detail?id=<TEST_PROJECT_ID>` with real browser sessions and a designated disposable test fixture. Do not copy CI cookie tokens or database credentials into Office-test.

| Case | Expected |
| --- | --- |
| Unauthenticated / expired session | Redirect to Office-test login; no change |
| Author tries to approve own answer | Rejected; answer remains pending |
| Read-only user tries approval | Rejected; no audit approval |
| Independent reviewer, missing/invalid CSRF | Rejected; no state change |
| Wrong project, building, memo or question | Rejected; no cross-project data leak |
| Independent reviewer, valid form and session | One approval, recorded against reviewer, 303 redirect |
| Same approval submitted again | Rejected; no duplicate approval event |
| Browser review after approval | Approved status visible to permitted user; audit event exactly once |

Capture response status, UI result, persisted state and audit count for each case. Never record session cookies, CSRF tokens or credentials in evidence. Use a separate browser profile per identity.

## Gate C — release decision
**PASS:** all acceptance cases pass, independent reviewer confirmed, no unauthorized writes, and evidence references recorded.
**FAIL:** any security, isolation, audit, or state assertion fails; stop and create a fix on the branch.
**BLOCKED:** PR code not deployed, required schema/flags unavailable, or test identities/fixture not authorized. Do not silently activate anything.

## Current evidence (2026-12-08)
- CI: all 25 workflows passed at `cef2b1386a01bb8437af6b4f9d4295432235b8a1`.
- Isolated VPS preview: PHP lint PASS, SQLite building isolation PASS, MariaDB persistence PASS, authenticated HTTP approval PASS.
- Isolated `engineering_ci` tests are destructive and may leave fixtures; they are **not** Office-test acceptance.
- Active Office-test release remained `023961716dfe0a946f20c6abb91ec08fbabba3f7` at last user-verified check. PR #2276 is not deployed there.
- Office-test schema migration, feature flags, real Office-test sessions and end-user acceptance: **not executed**.
- Official Office-test deployment pipeline accepts `origin/develop`; do not force-deploy the PR branch or run the guarded migration until the release path is reviewed and separately authorized.
