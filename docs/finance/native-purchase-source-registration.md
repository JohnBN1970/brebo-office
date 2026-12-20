# Native purchase concept registration

Purpose: transfer a deliberately reviewed private invoice original into the existing Office purchase register. An intake or a saved review is not an approval, cost posting or payment. Accounting-provider synchronization and reconciliation are separate. Do not activate automatic mail processing with this change.

## Test-only schema

A new registered migration adds the exact source SHA-256, private storage reference and MIME type to the existing native document table; unique keys enforce one original per invoice and prevent a document from creating two native invoices. The native supplier-name/invoice-number pair is also unique (the existing case-insensitive SQL collation is required). This is a conservative *native Office* duplicate guard, not a match against external records or supplier aliases.

The migration refuses a nonempty native register, partial or unregistered schema, or wrong database. It never fabricates missing hashes. The central VPS release does not apply schema automatically. Authorized operations must use the existing reviewed root-only VPS migration route: install the exact two reviewed Git blobs (schema class and migrate CLI) as the dedicated root-owned files specified by the CLI, verify their Git blob hashes and the exact active test release, run `--plan <release-sha>` and independently review results. After explicit approval, `--apply <release-sha> CONFIRM-OFFICE-TEST-FINANCE-NATIVE-SOURCE` makes/verifies a private database backup before DDL; `--verify <release-sha>` must pass. No production, permission or environment flag changes.

## Functional acceptance

- Test on a synthetic, explicitly checked positive EUR invoice, saved with complete lines, exact cent amounts and a selected authorized project.
- Confirm registration separately from saving the review; verify the native dossier, original document viewer, project and totals.
- Repeat the same confirmation: one native invoice, one original and one registration event. Retry with other operator or renamed/changed source: no duplicate, no unauthorized read.
- Missing original, unverified schema, stale review, inaccessible mail/project or inconsistent totals stop registration with no partially saved native records.
- Reconcile provider-side candidates before wider automation. The current native register supports one original and a single initial project selection, not arbitrary overhead or supplier identity inference.
- Automatic mail preflight requires verified source registration and unique keys. Keep the existing worker gates off until the separate limited forward-mail practice test is accepted. No historical import in this change.
