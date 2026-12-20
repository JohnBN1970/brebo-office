# CompanyControl document recognition and accounting providers

## Separation of responsibilities

CompanyControl owns BREBO's operational core, project dimensions, forecasts, work budgets and management controls. The accounting provider owns formal bookkeeping, VAT treatment and ledger posting. Document recognition is a separate provider contract: it can ingest and read documents but cannot post accounting entries or payments.

The provider-neutral contracts are integration-api/src/document-recognition.ts and integration-api/src/accounting-provider.ts. The first adapters are integration-api/src/moneybird-document-recognition.ts and integration-api/src/moneybird-accounting-provider.ts. Future recognition and accounting systems implement these contracts independently; provider IDs remain external references, not CompanyControl business identifiers.

## Current Moneybird API boundary

Moneybird's API supports creating a typeless document and attaching the original file. A typeless document has no final document type. Moneybird's current API documentation says the type cannot yet be set through the API; it must be assigned in the Moneybird website. Therefore the upload response is deliberately reported as uploaded_untyped and manual_classification_required. This is not evidence that Scan & Recognize has completed.

After an operator classifies/processes the document in Moneybird, the read-only purchase-invoice endpoint can retrieve the typed invoice and its details. The actual email-inbox → Scan & Recognize → typed invoice → detail-lines chain still requires separate acceptance. The authorized read-only acceptance on 19 December 2026 uses the synthetic invoice TEST-2026-001 in the existing administration. A successful read does not prove automatic email forwarding, classification or storage in CompanyControl.

Official references:
- [Typeless documents](https://developer.moneybird.com/api/documents-typeless-documents/)
- [Purchase invoices and detail lines](https://developer.moneybird.com/api/documents-purchase-invoices/)
- [Ledger accounts](https://developer.moneybird.com/api/ledger-accounts/)
- [Tax rates](https://developer.moneybird.com/api/tax-rates/)
- [Moneybird incoming invoices and receipts](https://www.moneybird.com/features/purchase-invoices/)

## API contract

### Submit a document

POST /v1/document-recognition/documents

Server-to-server HMAC authentication is required. JSON body contains filename, content_type and content_base64. PDF, JPEG and PNG only; maximum binary size 10 MiB. The source hash is calculated from exact bytes and becomes the Moneybird typeless-document reference and idempotency key. Document-source receipts use non-expiring records in the existing durable guard (expires_at = 0), while ordinary sales dispatch records retain their existing TTL. Completed receipts, in-progress attempts and uncertain outcomes survive ordinary cleanup; classification or editing a Moneybird reference cannot create another guarded upload of the same source. An uncertain provider response moves the command to reconciliation-required; it is not retried blindly. Still-present legacy records are promoted before cleanup when reused; already-deleted historical records cannot be reconstructed by this change. A repeated result is the original upload receipt, not the current classification status.

The route requires both MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED=enabled and MONEYBIRD_DOCUMENT_INTAKE_ENABLED=enabled. Both are disabled by default. The Moneybird token needs the documents scope.

### Read pending documents

GET /v1/document-recognition/pending

Returns safe metadata for new typeless documents only, including documents with no attachment so an uncertain upload can be reconciled. It returns no attachment contents or event payloads. Pending-document discovery and source-hash deduplication are not limited to the current calendar year.

### Read the provider-neutral accounting snapshot

GET /v1/accounting/provider/snapshot

Returns normalized purchase invoices, detail rows, ledger accounts and VAT rates through the AccountingProvider contract. The read route requires MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED=enabled; it is disabled by default. Existing Moneybird-specific routes remain backward-compatible.

The normalized invoice detail includes ledger-account IDs, tax-rate IDs, project IDs, quantities, line descriptions, net totals, tax references, fiscal allocations, payment references and attachment metadata. Ledger accounts expose Moneybird taxonomy code/version/name as optional mapping evidence. Provider IDs remain external identifiers.

## Safety and rollout

- No journal entry, purchase invoice, VAT return or payment is created by document recognition or the accounting snapshot.
- No automatic email forwarding or production activation is included.
- No Moneybird type assignment is attempted through the API.
- Provider errors never return bearer tokens or provider response bodies.
- A source with an uncertain upload result requires reconciliation before retry.
- The default configuration leaves all three feature flags disabled. The separately authorized read-only acceptance enables only MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED temporarily on the isolated Worker; document intake and classification are not enabled by this test.
- Human-reviewed corrections, model versions and final accounting classifications are a later training-data phase; raw OCR output is not treated as ground truth.

## Isolated accounting acceptance

The entrypoint `integration-api/src/accounting-acceptance-router.ts` accepts only `GET /v1/accounting/provider/snapshot` and delegates to the existing core authentication and provider handler. Other routes and HTTP methods return 404 without provider access. Its dedicated Wrangler config has no AI or Durable Object bindings and contains no administration ID or credentials. Read access is disabled by default.

The existing central AI/API job runs the shared and isolated route tests, the Node probe checks and both Wrangler dry-runs. These fixtures and dry-runs are build evidence, not live Moneybird or Office-test acceptance.

### Authorized runtime preparation

Use a checked source revision in the existing authorized operator runtime. Provision the dedicated Worker's MONEYBIRD_ADMINISTRATION_ID, MONEYBIRD_ACCESS_TOKEN and separate BREBO_SHARED_SECRET through the existing secret-management route. Keep their values out of Git, logs and chat. The existing production deployment workflow targets the shared Worker and is not the route for this acceptance.

From integration-api, the explicit command `npm run deploy:acceptance` targets only brebo-companycontrol-accounting-acceptance. Its initial read flag remains disabled. Enable MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED temporarily in that Worker's runtime after credential setup, as authorized. Record the deployed source revision and verify the configured administration separately; the snapshot currently does not return administration identity.

### Targeted proof

Supply BREBO_ACCOUNTING_ACCEPTANCE_URL with the dedicated Worker's expected HTTPS origin and BREBO_ACCOUNTING_ACCEPTANCE_SHARED_SECRET from the private runtime environment. Run `npm run acceptance:accounting`. The command accepts only the configured acceptance origin, signs one GET, forbids redirects, applies a 30-second timeout and emits no unrelated invoices or raw error bodies.

It requires exactly one TEST-2026-001 dated 2026-12-19 from the synthetic BREBO supplier, EUR, exclusive prices, net 130.00 and gross 157.30. It verifies the two source lines (Montagewerk — testregel: 2 × 50.00; Materiaal — testregel: 3 × 10.00), their 21% VAT references, unambiguous ledger references and PDF metadata. Ledger names are returned for human classification review; resolving an ID is not a bookkeeping approval. The saved Moneybird screenshot of this fixed synthetic invoice shows two punctuation-only OCR variants: `Montagewerk - testregel` and `Materiaal testregel`. The probe accepts only those exact observed alternatives to the two PDF descriptions, preserves the actual provider text and original source text in evidence, and explicitly lists non-verbatim descriptions as unverified. Any other difference fails; quantities, unit prices, net amounts, tax and ledger references remain exact.

A passed result proves only the normalized read of that test invoice. PDF byte identity, administration identity, CC persistence and the full inbound recognition chain remain listed as unverified. The provider reads current-year purchase invoices, so this dated 2026 probe is not a permanent archive-sync test. Restore the isolated read flag to disabled after the authorized evidence run.

No live response or successful deployment is claimed by this document.


## Office-test automatic round trip (candidate)

The existing non-root Finance extraction worker now also scans eligible automatically imported functional-mail drafts, under the same live operator and mailbox ACL, source hash and draft lock. No historical manual upload is selected. Set a new UTC activation cutoff and explicitly verified **sandbox** administration before authorizing a test. Keep disabled until the separate Worker publication and sandbox setup are verified.

- Native worker: OFFICE_TEST_FINANCE_MONEYBIRD_ENABLED=enabled, OFFICE_TEST_FINANCE_MONEYBIRD_ADMINISTRATION_ID (sandbox ID), OFFICE_TEST_FINANCE_MONEYBIRD_FROM (UTC ISO timestamp with Z), OFFICE_TEST_FINANCE_MONEYBIRD_SOURCE_SHA256 (one explicitly reviewed synthetic PDF) and existing private OFFICE_INTEGRATION_SHARED_SECRET. A broader source cohort needs a separate activation design; the test cannot forward unrelated business mail. Existing mail/extraction gates and test database ownership remain required.
- Worker: MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED and MONEYBIRD_DOCUMENT_INTAKE_ENABLED for upload; MONEYBIRD_DOCUMENT_RESULT_ENABLED for result. MONEYBIRD_DOCUMENT_DOWNLOAD_HOST must be the exact verified HTTPS download hostname used by Moneybird for this sandbox. Do not guess it or use a wildcard. Do not forward the bearer token to a redirected host. All new flags default off.
- Submit includes the expected administration ID; mismatch stops before provider access. Retained upload receipts now contain administration, source, document and attachment identities. Older receipts lacking those identities require reconciliation.
- GET /v1/document-recognition/documents/{source_sha256}/result uses the existing signed request protocol and retained receipt, not a bulk snapshot or a user-supplied provider ID. An absent classified purchase invoice means waiting, never another upload. Attachment metadata and the SHA-256 of exact downloaded bytes must match. A changed or unverifiable source cannot become a recognized proposal.
- The worker writes only its separate recognition state and provider proposal into the existing private draft. Uncertain POST outcomes are never automatically repeated; bounded GET polling is safe. Human-entered fields, reviewed lines, native invoice registration and payment remain untouched. Existing extraction is preserved.
- Moneybird requires classification in its interface; this does not assert automatic typing or OCR after API submission. Test with one newly received synthetic PDF, classify it only if required, compare the return to its original, then close the feature flags. No production release or activation is authorized here.

Official attachment download contract: https://developer.moneybird.com/api/documents-purchase-invoices/ (HTTP 302 temporary URL). The concrete sandbox download hostname and attachment byte stability through classification still require a live controlled acceptance proof.


## Isolated single-document round-trip acceptance follow-up

The operator explicitly authorized one new synthetic TEST – NIET BOEKEN document in the existing active administration (not a sandbox). The general integration Worker and the isolated read-only accounting Worker remain unchanged. The new isolated route is disabled by default, serves only exact document submission and the exact source result, requires a separately provisioned shared secret, verifies the source hash and administration, restricts the activation window to at most 24 hours, and uses its own persistent receipt guard. The native Office-test worker connects only to this separate Worker with its dedicated private configuration. No real business mail, broad provider read, sales, payment or posting routes. The operator classifies only if required and removes the synthetic test document after evidence. No live runtime settings or deployment are included in this source change. Regular CI, independent review, Office-test release and separately approved runtime provisioning are required before the one email is admitted. Disable all temporary access immediately after acceptance or on uncertainty.
