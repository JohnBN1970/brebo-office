# CompanyControl document recognition and accounting providers

## Separation of responsibilities

CompanyControl owns BREBO's operational core, project dimensions, forecasts, work budgets and management controls. The accounting provider owns formal bookkeeping, VAT treatment and ledger posting. Document recognition is a separate provider contract: it can ingest and read documents but cannot post accounting entries or payments.

The provider-neutral contracts are:
- integration-api/src/document-recognition.ts
- integration-api/src/accounting-provider.ts

The first adapters are:
- integration-api/src/moneybird-document-recognition.ts
- integration-api/src/moneybird-accounting-provider.ts

A future recognition model and a future accounting system implement these contracts independently. The CompanyControl domain must not store provider-specific IDs as its own business identifiers; it stores them as external references.

## Current Moneybird API boundary

Moneybird's API supports creating a typeless document and attaching the original file. A typeless document has no final document type. Moneybird's current API documentation explicitly says the type cannot yet be set through the API; it must be assigned in the Moneybird website. Therefore the API upload response is deliberately reported as:

- status: uploaded_untyped
- recognition_status: manual_classification_required

This is not evidence that Scan & Recognize has completed. After an operator classifies/processes the document in Moneybird, the read-only purchase-invoice endpoint can retrieve the typed invoice and its details. The actual email-inbox → Scan & Recognize → typed invoice → detail-lines chain must still be proven with a synthetic Moneybird sandbox document before automatic email forwarding is enabled.

Official references:
- [Typeless documents](https://developer.moneybird.com/api/documents-typeless-documents/)
- [Purchase invoices and detail lines](https://developer.moneybird.com/api/documents-purchase-invoices/)
- [Ledger accounts](https://developer.moneybird.com/api/ledger-accounts/)
- [Moneybird incoming invoices and receipts](https://www.moneybird.com/features/purchase-invoices/)

## API contract

### Submit a document

POST /v1/document-recognition/documents

Server-to-server HMAC authentication is required. JSON body:

    {
      "filename": "invoice.pdf",
      "content_type": "application/pdf",
      "content_base64": "JVBERi0xLjQ..."
    }

PDF, JPEG and PNG only; maximum binary size 10 MiB. The source hash is calculated from the exact uploaded bytes. It becomes the Moneybird typeless-document reference and the idempotency key. A durable guard prevents repeated external writes for the same source hash. An uncertain provider response moves the command to reconciliation-required; it is not retried blindly.

The route requires both MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED=enabled and MONEYBIRD_DOCUMENT_INTAKE_ENABLED=enabled. Both are absent/disabled by default. The Moneybird token needs the documents scope.

### Read pending documents

GET /v1/document-recognition/pending

Returns safe metadata for new typeless documents only. No attachment contents or event payloads are exposed.

### Read the provider-neutral accounting snapshot

GET /v1/accounting/provider/snapshot

Returns normalized purchase invoices, detail rows, ledger accounts and provider references through the AccountingProvider contract. The read route requires MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED=enabled; it is disabled by default. Existing Moneybird-specific routes remain backward-compatible.

The normalized invoice detail includes ledger-account IDs, tax-rate IDs, project IDs, quantities, line descriptions, net totals, tax references, fiscal allocations, payment references and attachment metadata. Provider IDs remain external identifiers.

## Safety and rollout

- No journal entry, purchase invoice, VAT return or payment is created by document recognition or the accounting snapshot.
- No automatic email forwarding or production activation is included.
- No Moneybird type assignment is attempted through the API.
- Provider errors never return bearer tokens or provider response bodies.
- A source with an uncertain upload result requires reconciliation before retry.
- All three feature flags must remain disabled until a synthetic sandbox test proves the end-to-end recognition behaviour and the Moneybird administration has the required documents scope.
- Human-reviewed corrections, model versions and final accounting classifications are a later training-data phase; this adapter does not treat raw OCR output as ground truth.
