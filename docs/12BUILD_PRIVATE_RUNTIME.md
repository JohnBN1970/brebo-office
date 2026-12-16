# 12Build private runtime configuration

## Verified read-only API contract (16 December 2026)

Evidence: [PR #1939 VPS acceptance](https://github.com/JohnBN1970/brebo-office/pull/1939#issuecomment-7763077246). Authentication and listing were proven with the VPS smoke test: one recent and ten archived invitations. This is separate from application acceptance.

- Base URL: https://app.12build.com/nl_NL/rest/bs_1.0 (no /api suffix).
- POST /tokens with RFC 3986 query parameters login and apiKey; response token.
- POST /invitation/list with query type=recent|archive, offset, limit and sort=desc, using X-Auth-Token. Response: count.total, count.result, rows.
- Read pages until the reported total is reached. The connector rejects malformed, incomplete or changing totals, retains original rows and bounds page size and page count. A subsequent persistence layer must deduplicate by invitation ID and preserve source state/lastUpdated.

## VPS boundary

The existing root-owned /etc/brebo/office-test-12build.env (mode 0600) is the private credential source. It contains TWELVEBUILD_LOGIN and TWELVEBUILD_API_KEY. Do not copy it into the repository, release directory, webroot, PHP-FPM environment, CI or log output.

A future dedicated non-root CLI synchronization service should inherit the two values through its service manager's EnvironmentFile setting. The service manager reads the root-owned file; PHP calls TwelveBuildFactory::invitationsFromProcessEnvironment() and does not open the root-only file itself. No web request can use this configuration loader. A legacy private CLI PHP configuration loader remains for compatibility and rejects other base URLs and unsafe permissions. No service, timer, grants or environment values are changed by this patch.

Authentication uses query parameters because the API requires them. Never log effective URLs, curl diagnostics, credentials, tokens or response bodies. HTTPS certificate verification is required; redirects, verbose curl and inherited proxy use are disabled. Upstream/provider logging is outside the connector's control. Use zend.exception_ignore_args=1 for the dedicated CLI service and keep runtime output restricted to sanitized counts/status. No real invitation fixtures or credentials in Git. Previously configured GitHub secrets are not needed for this runtime model; credential removal/rotation is a separate authorized operation.

## Integration status

The PHP query transport, CLI configuration and bounded read-only paging are implemented in the existing connector. The existing CI fixtures exercise these without live credentials. No polling, Marketing import, CRM creation, communication/document retrieval acceptance, outbound writes or production activation is performed in this phase. A real Office-test run of the revised PHP client and the durable Marketing sync remain necessary; do not treat the earlier direct VPS smoke test as PHP or UI acceptance.


## Durable staging candidate (phase 5)

The VPS list evidence also established numeric invitation id, status, lastUpdated (Unix timestamp string), project.name, contractor.name and contractor.cocNumber. Only these mapped business fields are persisted; contact details and raw payload are not stored. A successful two-collection synchronization publishes one generation atomically, keyed by invitation id. Overlap uses latest source revision and recent on equal cross-collection revisions. Unseen records retain their historical generation; they are not counted as current. Failed fetch, invalid data or failed DB write never advances the last-success generation. CRM is not written.

The new SQL schema, explicit Office-test non-root CLI entry point and 15-minute systemd unit/timer are source candidates only. Before activation the schema must be registered with a checksum in the existing privileged VPS migration route and installed/verified with backup. The proposed dedicated brebo-12build service identity and brebo_12build_sync database account do not yet exist as verified runtime resources. Give that account only SELECT/INSERT/UPDATE on the two staging tables, not CRM or general Office rights. The existing root-only API environment stays unchanged. Use a separate root-only /etc/brebo/office-test-12build-sync.env for the restricted local DB settings (TWELVEBUILD_SYNC_DB_DSN, TWELVEBUILD_SYNC_DB_USER, TWELVEBUILD_SYNC_DB_PASSWORD) and explicit OFFICE_TEST_TWELVEBUILD_SYNC_ENABLED=enabled. Do not copy DB or API credentials into PHP-FPM. Do not install/enable the timer until schema/grants, updated PHP live fetch and two unchanged full syncs are accepted. Marketing projection and manual CRM handoff must be wired into the existing current-develop workspaces; they are not implemented by this candidate.

## Marketing projection candidate (phase 6)

The existing /office-test/marketing/12build workspace now has an optional read-only provider projection, gated by explicit Marketing read permission and OFFICE_TWELVEBUILD_SYNC_SCHEMA_VERIFIED=enabled. It shows the last successful UTC timestamp, complete current counts, and separate recent, archive and previously seen history sections (100 displayed per group; full totals retained). A missing or inconsistent schema/generation fails closed. Stored data is not proof of a currently connected API. Legacy canonical intake/CRM links remain unchanged. No relation matching or CRM write is enabled. The workspace/controller/view are adapted from develop 513a33476cb11fc89078bc6e91c93563d7fc104c; those paths and central workflow must be reconciled with current develop under the existing integration slot before merge. No runtime flags or grants were changed.

## Privileged Office-test installation candidate

The existing native VPS privileged installation pattern is now represented by deployment/vps/twelvebuild-install.sh and OfficeTwelveBuildSyncSchema.php. This is not a new workflow. It accepts only the exact active test release, copies reviewed Git blobs into a private root stage, verifies the migration ledger and exact table/key/collation contract, requires an explicit --apply confirmation and a verified private backup, and fails closed on partial/unregistered schemas. The two tables and one initial sync-state row are the only SQL statements. The installer uses the existing local root socket and never executes deploy-writable PHP as root. The optional --install-units step checks private root-owned env files and a dedicated non-root service identity; units are installed but never automatically started/enabled. No user/account creation, grants or FPM changes are performed by the installer. Those restricted resources and the Marketing read flag require separately verified provisioning. Run two controlled read-only upstream syncs before enabling the timer; check 1 recent + 10 archive = 11 unique and an authenticated Marketing screen. Current branch fixtures exercise source tampering, SQL scope and non-MySQL rejection; a real native MySQL migration/worker/HTTP acceptance remains required.

## KvK review candidate (phase 7)

The existing CRM relations table is used for read-only exact eight-digit KvK matching on the displayed 12Build cohorts. The existing active-account/explicit Marketing read checks and CRM relations schema gate are required. Leading zeroes are preserved, malformed values are not normalized, and duplicate matches across all statuses never become a single suggestion. Only a sole active company/organization is displayed as an unverified candidate. Missing, invalid, ambiguous, inactive/noncompany and unavailable cases remain distinct. No CRM relation, role, identity link or lead is created/changed. Explicit CRM handoff is a separate phase.

## Reviewed canonical intake handoff candidate (phase 8, part A)

The existing Marketing workspace accepts a POST only for an explicitly reviewed current 12Build invitation, with session CSRF, explicit Marketing review and CRM edit, the existing intake-link readiness and the separate default-off OFFICE_TWELVEBUILD_CRM_HANDOFF_ENABLED flag. The worker's named lock protects a fresh source-row/fingerprint check. Manual discipline selection uses the existing OfficeTwelveBuildIntakeDraft and canonical intake adapter/repository (unchanged identity hash); archive/history cannot be registered. No automatic relation or lead creation, no inferred building, and no outbound API write. After idempotent canonical registration redirect to the existing verified intake-to-lead link form, which independently confirms identity and records the verifier. For a new acquisition the operator still needs to create a lead using the standard CRM workflow and then link it; no one-click lead creation is claimed. Native MariaDB and authenticated HTTP acceptance of this candidate are still required. No runtime handoff flag has been enabled.

## Live JSON revision compatibility (16 December 2026)

Operator PHP diagnostic after release 9a925b47: SOURCE, DATABASE, API_CONFIG, RECENT (1) and ARCHIVE (10) passed; all 11 lastUpdated fields decoded as integers, while the initial mapper expected decimal strings. The corrective mapper normalizes nonnegative PHP integers losslessly to decimal strings before the existing 1–20 digit guard. Negative values, floats, booleans and nondecimal strings remain rejected. No schema or runtime privilege change. Tests exercise integer revisions in the existing SQLite and native MariaDB/HTTP paths, including two syncs, replay, stale revision rejection and canonical string storage. Live acceptance must be repeated after the corrective release.

## Read-only invitation detail and internal lead follow-up (16 December 2026)

Operator accepted the live staging replay (generations 1/2, 11 unique) and authenticated Marketing projection after #2601. The source detail view opens current, archived and historical stored records with explicit Marketing read access, a strict external ID and the existing schema gate. It is not a full provider payload: no document contents or communication are claimed until the actual API response and download contract are verified. No remote request occurs in the PHP-FPM web controller. The requested automatic new internal CRM leads are distinct from outbound 12Build writes, which remain prohibited. The existing worker retains its staging-only database rights until separate audited lead automation is implemented and approved.
