import test from "node:test";
import assert from "node:assert/strict";
import { createHash, createHmac } from "node:crypto";
import { runAcceptance, verifySnapshot } from "./accounting-acceptance-probe.mjs";

const baseUrl = "https://brebo-companycontrol-accounting-acceptance.john-boon.workers.dev";

function fixture() {
  return {
    status: "ok", provider: "moneybird",
    purchase_invoices: [{
      provider_document_id: "100", reference: "TEST-2026-001", date: "2026-12-19",
      supplier_name: "BREBO Testleverancier B.V. (fictief)", currency: "EUR", prices_are_incl_tax: false,
      totals: { net: "130.00", gross: "157.30" },
      lines: [
        { description: "Montagewerk — testregel", quantity: "2.00", unit_price: "50.00",
          net_amount: "100.00", tax_rate_id: "21", ledger_account_id: "30" },
        { description: "Materiaal — testregel", quantity: "3.00", unit_price: "10.00",
          net_amount: "30.00", tax_rate_id: "21", ledger_account_id: "31" },
      ],
      attachments: [{ filename: "synthetic.pdf", content_type: "application/pdf", size: 500 }],
    }, { reference: "UNRELATED-PRIVATE-INVOICE", supplier_name: "Must never be output" }],
    tax_rates: [{ provider_tax_rate_id: "21", percentage: "21.0", tax_rate_type: "purchase_invoice" }],
    ledger_accounts: [
      { provider_account_id: "30", name: "Inkoop diensten" },
      { provider_account_id: "31", name: "Inkoop handelsgoederen" },
    ],
  };
}

test("returns only the fixed invoice and explicitly limits its proof", () => {
  const evidence = verifySnapshot(fixture());
  assert.equal(evidence.status, "passed");
  assert.equal(evidence.invoice.lines[1].ledger_name, "Inkoop handelsgoederen");
  assert.equal(evidence.invoice.vat, "27.30");
  assert.ok(evidence.not_verified.includes("source_pdf_byte_identity"));
  assert.ok(evidence.not_verified.includes("cc_invoice_persistence"));
  assert.equal(JSON.stringify(evidence).includes("PRIVATE"), false);
  assert.equal(JSON.stringify(evidence).includes("Must never"), false);
});

test("accepts only the two observed Moneybird OCR punctuation variants and retains the actual text", () => {
  const data = fixture();
  data.purchase_invoices[0].lines[0].description = "Montagewerk - testregel";
  data.purchase_invoices[0].lines[1].description = "Materiaal testregel";
  const evidence = verifySnapshot(data);
  assert.equal(evidence.invoice.lines[0].description, "Montagewerk - testregel");
  assert.equal(evidence.invoice.lines[0].source_description, "Montagewerk — testregel");
  assert.equal(evidence.invoice.lines[1].description, "Materiaal testregel");
  assert.equal(evidence.invoice.lines[1].source_description, "Materiaal — testregel");
  assert.equal(evidence.invoice.lines[0].description_match, "observed_ocr_punctuation_variant");
  assert.ok(evidence.not_verified.includes("verbatim_source_line_descriptions"));
  data.purchase_invoices[0].lines[0].unit_price = "51";
  assert.throws(() => verifySnapshot(data), error => error.code === "line_amount_mismatch");
});

for (const [name, mutate, code] of [
  ["missing", x => { x.purchase_invoices = []; }, "test_invoice_not_unique"],
  ["duplicate", x => x.purchase_invoices.push(x.purchase_invoices[0]), "test_invoice_not_unique"],
  ["date", x => { x.purchase_invoices[0].date = "2026-12-18"; }, "test_invoice_identity_mismatch"],
  ["inclusive prices", x => { x.purchase_invoices[0].prices_are_incl_tax = true; }, "invoice_price_mode_mismatch"],
  ["total", x => { x.purchase_invoices[0].totals.net = "131.00"; }, "invoice_totals_mismatch"],
  ["decimal", x => { x.purchase_invoices[0].totals.net = "130.00001"; }, "invalid_decimal"],
  ["unobserved description", x => { x.purchase_invoices[0].lines[0].description = "Montagewerk extra testregel"; }, "line_description_mismatch"],
  ["duplicate OCR variant", x => { x.purchase_invoices[0].lines[0].description = "Montagewerk - testregel"; x.purchase_invoices[0].lines[1].description = "Montagewerk — testregel"; }, "line_description_mismatch"],
  ["quantity", x => { x.purchase_invoices[0].lines[0].quantity = "3"; }, "line_amount_mismatch"],
  ["tax", x => { x.tax_rates[0].percentage = "9"; }, "tax_rate_mismatch"],
  ["ledger", x => { x.ledger_accounts = []; }, "ledger_reference_unresolved"],
  ["duplicate ledger", x => x.ledger_accounts.push(x.ledger_accounts[0]), "ledger_reference_unresolved"],
  ["pdf", x => { x.purchase_invoices[0].attachments = []; }, "pdf_metadata_missing"],
]) {
  test("rejects " + name, () => {
    const data = fixture(); mutate(data);
    assert.throws(() => verifySnapshot(data), error => error.code === code);
  });
}

test("sends one signed GET to the isolated origin and never follows redirects", async () => {
  const secret = "synthetic-secret-with-at-least-24-characters";
  let calls = 0;
  const evidence = await runAcceptance({ secret, baseUrl, fetchImpl: async (url, init) => {
    calls++;
    assert.equal(url, baseUrl + "/v1/accounting/provider/snapshot");
    assert.equal(init.method, "GET");
    assert.equal(init.redirect, "error");
    assert.equal(init.cache, "no-store");
    assert.ok(init.signal instanceof AbortSignal);
    const headers = init.headers;
    const canonical = ["GET", new URL(url).pathname,
      createHash("sha256").update("").digest("hex"),
      headers["X-BREBO-Timestamp"], headers["X-BREBO-Request-Id"]].join("\n");
    assert.equal(headers["X-BREBO-Signature"], "v1=" + createHmac("sha256", secret).update(canonical).digest("hex"));
    const data = fixture();
    data.request_id = headers["X-BREBO-Request-Id"];
    return Response.json(data, { headers: { "Cache-Control": "no-store, private" } });
  } });
  assert.equal(calls, 1);
  assert.equal(evidence.status, "passed");
  assert.equal(JSON.stringify(evidence).includes(secret), false);
});

test("redacts network errors and rejects unusable responses", async () => {
  const secret = "synthetic-secret-with-at-least-24-characters";
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => { throw new Error(secret); } }),
    error => error.code === "network_or_timeout" && !error.message.includes(secret));
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => new Response("private response", { status: 401 }) }),
    error => error.code === "snapshot_http_401_unavailable" && !error.message.includes("private response"));
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => Response.json({
    status: "error", error: { code: "accounting_provider_not_configured", message: "private details" },
  }, { status: 503 }) }), error => error.code === "snapshot_http_503_accounting_provider_not_configured"
    && !error.message.includes("private details"));
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => Response.json({
    status: "error", error: { code: "SECRET_VALUE_SHOULD_NOT_ESCAPE", message: "private details" },
  }, { status: 503 }) }), error => error.code === "snapshot_http_503_unavailable"
    && !error.message.includes("SECRET_VALUE_SHOULD_NOT_ESCAPE"));
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => Response.json(fixture()) }),
    error => error.code === "no_store_missing");
  await assert.rejects(runAcceptance({ secret, baseUrl, fetchImpl: async () => Response.json(fixture(),
    { headers: { "Cache-Control": "no-store, private" } }) }),
    error => error.code === "request_id_mismatch");
});

test("requires the explicit isolated origin before any network call", async () => {
  await assert.rejects(runAcceptance({ secret: "synthetic-secret-with-at-least-24-characters",
    baseUrl: "https://brebo-integration-api.john-boon.workers.dev", fetchImpl: async () => { throw new Error("must not fetch"); } }),
    error => error.code === "acceptance_url_mismatch");
});
