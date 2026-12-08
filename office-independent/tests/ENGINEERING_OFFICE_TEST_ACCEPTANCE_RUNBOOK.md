# Office-test Engineering approval — acceptance runbook (prepared, not executed)

**Scope:** PR #2276, branch `feature/office-glass-agent-proposals-20261208`; CI commit `aab37527eb9bc38d2cd2b1a85b26ab606920dbd8`. Isolated GitHub Actions run 47992543713 succeeded (engineering-contracts and engineering-mariadb, including authenticated HTTP approval).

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

## Current evidence
- CI: `https://github.com/JohnBN1970/brebo-office/actions/runs/47992543713` — success.
- Real Office-test deployment, schema, feature flags and end-user acceptance: **not verified / not executed**.
