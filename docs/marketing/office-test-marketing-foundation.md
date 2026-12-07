# BREBO Marketing — Office-test foundation

## Context
External marketing is managed internally in BREBO Office on the Hostinger VPS. The public website remains a separate publication and intake surface. Existing Office source: `office-independent/public/index.php` (isolated Office-test router), `office-independent/public/office-home.php` (session-protected home/navigation), and existing CRM lead handlers.

## Non-negotiable boundaries
- `develop` remains integration source; changes are prepared on a feature branch and reviewed before merge.
- Only `/office-test` and the `office-test.brebobv.nl` host are eligible for first rollout. No production or public website changes.
- Reuse existing operator session validation and server-side authorization. Navigation visibility is not authorization.
- CRM owns relations, leads, opportunities and assignments; Intake owns incoming requests. Marketing stores campaign metadata and attribution only.
- No second CRM, no duplicate customer records, no separate marketing database unless an explicit architecture review requires it.

## First implementation slice
1. Add a GET-only, session-protected `/office-test/marketing` overview handler, using the existing Office session conventions and an explicit feature gate. No writes initially.
2. Add Marketing to the Office navigation only for authorized operators, preserving all existing navigation.
3. Define campaign fields: ID, title, channel, owner, start/end dates, budget, status, source code, timestamps.
4. Define attribution contract: intake ID, campaign ID/source code, first-touch channel and captured timestamp. Preserve original source data; do not overwrite CRM relations.
5. Prepare safe idempotent schema migration with backup and rollback procedure; implement campaign CRUD only after verification.
6. Build reporting on traceable intake/CRM links: requests, qualified leads, opportunities, quote value and realized revenue, with documented attribution rules.

## Acceptance gates
- Unauthenticated access denied; feature off returns unavailable; unauthorized users cannot access via direct URL.
- Existing CRM and Intake workflows unchanged; campaign source survives request-to-lead handoff.
- No duplicate leads on repeated intake; all reported totals have traceable source records.
- Tests and CI green, VPS deployment/readiness verified, functional Office-test acceptance documented.
- Explicit separate approval required for production activation.

## Status
Specification committed on a feature branch only. No executable module, schema migration, deployment or production change is claimed.

## Audit 2026-12-07 — implementation gates (M1, M3, M5)
The authenticated Marketing route regression is covered by `OfficeMarketingAuthenticatedHttpTest.php`; this does **not** establish campaign functionality or live acceptance. The page still contains placeholders for campaigns, marketing materials and results.

### Source ownership and integrity
- Marketing owns campaign identifiers, channel, source code and attribution metadata only; CRM owns leads, deals and quotations, Documenten owns files, FinanceCenter owns realized revenue.
- An intake must retain its original source metadata and optional campaign identifier through intake-to-lead and lead-to-deal conversion. Unknown or deleted campaigns must never be silently reattributed.
- Campaign reports must count distinct canonical intake/lead/deal/quotation records; no revenue should be inferred from quote value or duplicated across multiple campaigns.
- All campaign and document links must use existing Office operator sessions, explicit server-side permissions and project/record scoping. A visible navigation link alone is not authorization.

### Required tests before implementation can be marked complete
1. Campaign create/update/archive, duplicate source-code rejection, validation and CSRF protection, using isolated database fixtures.
2. Intake attribution survives lead conversion, repeat intake remains idempotent, and unmatched campaign source stays visible without inventing a match.
3. Document links enforce the existing Documenten access policy; unauthorized operators cannot read or attach material.
4. Funnel totals (intake, qualified leads, deals, issued quotations, accepted assignments and realized revenue) reconcile to traceable source IDs, including zero and missing-source cases.
5. No new standalone CRM, invoice ledger or document store; no production schema activation. Live Office-test verification remains a separate release gate.

**Status:** Contract and test criteria documented; M1/M3/M5 are **not implemented** by this documentation update. No active database or VPS changes.
