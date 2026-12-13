# VPS Office-test via GitHub Actions

The existing central workflow `.github/workflows/office-test-all-modules-auto.yml` owns the VPS deployment job. There is no second deployment pipeline. Its source gate runs on PRs, and VPS deployment is opt-in on develop only. When VPS_OFFICE_TEST_DEPLOY_ENABLED=true, the legacy shared-hosting deployment job is skipped; only the VPS receives new test releases.

## One-time setup

1. Configure an SSH key restricted to the VPS `brebo-deploy` account. The account must be able to update `/srv/brebo/office-test/releases`, `current`, and the cached repository. Do not reuse the old shared-hosting SSH identity.
2. In GitHub, create environment `office-test-vps`. Configure secrets `VPS_OFFICE_TEST_HOST`, `VPS_OFFICE_TEST_PORT`, `VPS_OFFICE_TEST_USER` (exactly `brebo-deploy`), `VPS_OFFICE_TEST_SSH_KEY`, and `VPS_OFFICE_TEST_HOST_KEY` (verified full known_hosts entry; never acquire by blindly trusting a first connection).
3. Configure repository variable `VPS_OFFICE_TEST_DEPLOY_ENABLED=true` only when the account and secrets are ready. Before that, the job is intentionally skipped.
4. Keep DB credentials and PHP-FPM pool settings on the VPS, outside Git. A separate privileged one-time provisioning operation is required for PHP-FPM configuration; this deployment job does not edit system configuration or activate the router.
5. Check that the isolated test hostname and local TLS are working. The deployment health check accepts HTTP 503 while the router is deliberately fail-closed; this is a deployment health check, **not login acceptance**.

## Behavior

On a develop commit, after the central source gate passes, the VPS job fetches that exact commit, builds an immutable Office-test release, atomically switches `current`, and checks HTTPS locally. An unexpected HTTP result triggers a symlink rollback. It never touches the production domain, website, Zoho, or production DB.

Do not interpret a green VPS deployment as proof of session/login functionality. Add separate end-to-end login acceptance before enabling the router for users. Never paste passwords into logs.

## Dashboard activation on the existing VPS

The dashboard suite is already included in develop. Deploying its source does not activate the PHP-FPM feature flags or install the presentation preferences table. As root, the bounded helper in the active release can inspect and activate only this component:

```sh
php /srv/brebo/office-test/current/deployment/vps/activate-dashboard-suite.php --plan
php /srv/brebo/office-test/current/deployment/vps/activate-dashboard-suite.php --apply
```

It requires the already-active VPS test router, the exact `brebo_office_test` database/user, the existing root-private database environment and dedicated PHP 8.3 test pool. It creates only the existing preference table if absent, preserves business data, makes a private pool backup, validates PHP-FPM before reload and restores the old pool if validation/reload fails. Credentials are never printed. The unprivileged GitHub deploy account cannot run this activation.

After activation, verify `/office-test/mijn-dashboard?view=projects`, `finance`, `quality`, `builder`, and `wallboard` at `https://office-test.brebobv.nl`, including authenticated saving and monitor privacy. A release health check or anonymous login redirect is not functional acceptance.


## CompanyControl hostname migration — sandbox first (#2485)

Approved display names and requested addresses:

| Environment | Current | Requested | Existing application boundary |
|---|---|---|---|
| CompanyControl Sandbox | office-test.brebobv.nl | ccsb.brebobv.nl | /office-test, brebo_office_test, dedicated test FPM and storage |
| CompanyControl | office.brebobv.nl | cc.brebobv.nl | Existing production mount, production runtime and data |

The branding/Development Center PR #2486 is separate from changing host routing. Neither a DNS record, an SSL certificate, nor a browser redirect is sufficient to activate the new sandbox hostname. The active VPS index currently requires the exact old host. This must not be bypassed by rewriting the request Host header.

### Read-only preflight

The reviewed helper in the active release can be run by an authorized VPS administrator:

```bash
sudo python3 /srv/brebo/office-test/current/deployment/vps/companycontrol-hostname-preflight.py
```

Only after this helper is actually present in the verified active release. It observes resolver results (including possible local resolver overrides), simple exact nginx server_name declarations, local TLS for the two sandbox names with real hostname/certificate verification, the dedicated socket and source references in the active release. No DNS, config, DB, HTTP, certificate or deployment writes. It never outputs raw nginx configuration or source lines. Missing results are NOT_CONFIRMED, not evidence that a domain is absent. A declared name and a valid certificate do not prove the FPM pool or database isolation; CUTOVER_AUTHORIZED always remains NO.

### Dependencies found in the repository

- `office-independent/public/index.php`: exact VPS sandbox host and release path; sets OFFICE_PUBLIC_HOST and retains the /office-test mount.
- `office-independent/src/Intake/OfficeIntakeReceiverEnvironment.php`: exact host, router, DSN and DB-user identity. Preserve all isolation checks.
- `office-independent/public/office-test-module-acceptance.php`, `office-system-diagnostics.php`, `office-governance.php`, `office-report-studio.php`, OnSite handlers and Marketing availability: audit host-specific gates and their respective authorization/feature gates.
- `OfficeMount`, login controller, cookie session provider: keep host-only Secure/HttpOnly cookies, distinct test and live namespaces and same-origin POST/CSRF. New host requires separate authentication; no shared parent-domain cookie or copied session.
- VPS nginx vhost, TLS, deployment and readiness checks under scripts/deployment/: preserve old-host health checks until both hosts are independently tested. Current VPS deploy health checks do not prove certificate validity or user acceptance.
- OnSite iOS/Android base URLs, activation links and invitations; Measure, Calc/MJOP/reporting, Office API integrations, Platform customer-intake client (#251), website and mail links: inventory current consumers and test exact new URL contracts. Retain the old API endpoints until their consumers are migrated. Do not blanket redirect signed requests, API POSTs or token-bearing URLs.
- Production URL references and older shared-hosting maintenance workflows: do not globally replace these or repoint the old host while the production runtime is unverified. Confirm the production version, current release process, certificates, runtime and integration clients separately.

### Activation order

1. Obtain the actual DNS/hosting account and VPS preflight evidence; establish the test host target and certificate validation. DNS is not yet verified by this PR.
2. Stage a reviewed narrow hostname policy with a fixed test-host allowlist and explicit server-side activation flag. Keep the existing mount and all database/storage gates. Verify unknown host, production host and disabled alias are denied. Never trust a forwarded host from a client.
3. Provision the new sandbox vhost using the same proven isolated test pool and test release. Back up the current configuration; validate nginx/FPM, exact DNS and real TLS before activation. Test old and new hosts, login/logout, cookie scope, CSRF, read/write test fixtures and relevant app/API routes. Verify that neither host reaches production. Do not enable alias merely because DNS resolves.
4. Only after signed-off sandbox acceptance choose the canonical browser link. Old host stays available for integrations; any browser redirect is separately verified, avoids credentials and preserves only safe paths. Rollback restores the prior vhost and canonical links without moving any data.
5. The live cc hostname follows only after explicit release approval, verified production backup and rollback, analogous checks with production credentials kept outside the sandbox. Never import test records into production.

No production change or automatic alias provisioning is part of this source-only preflight. Existing deployment workflows, database identities, cookies, DNS and TLS remain unchanged.

### Read-only preflight for the development sidebar (#2486)

Before provisioning the local request broker, run the reviewed helper from a verified checkout on the Office-test VPS:

```sh
sudo python3 office-independent/deployment/vps/companycontrol-development-preflight.py
```

This is a separate observation-only check, not an installer and not a requirement to activate the new hostnames. It inventories the exact active test release, sidebar source, simple root-owned PHP 8.3 pool configuration, configured peer name, duplicate UID use within scanned pool files, observed pool worker effective UID, broker account/group membership, socket and private state directory, declared feature flag and active service/timer states. No service is started and no credential file, database, external tracker or production endpoint is accessed. Pool configuration is inspected in memory without printing values or secrets. A shared `brebo-deploy` peer is explicitly ineligible. A separate account name and matching UID observations are not proof of complete runtime isolation: storage, actual group rights, configuration includes and other pools still require privileged review. The output always ends with `ACTIVATION_AUTHORIZED=NO`. Do not change the FPM account, permissions or flags on the basis of this inventory alone. Once the reviewed sidebar is deployed, follow its separately reviewed broker provisioning and authenticated browser acceptance procedure.
