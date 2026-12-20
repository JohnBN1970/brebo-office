import { createHash, createHmac, randomUUID } from "node:crypto";
import { pathToFileURL } from "node:url";

const ORIGIN = "https://brebo-companycontrol-accounting-acceptance.john-boon.workers.dev";
const PATH = "/v1/accounting/provider/snapshot";
const REFERENCE = "TEST-2026-001";

export class AcceptanceError extends Error {
  constructor(code) { super(code); this.code = code; }
}
const requireCheck = (condition, code) => { if (!condition) throw new AcceptanceError(code); };

function decimal(value) {
  requireCheck(typeof value === "string" && /^\d{1,12}(?:\.\d{1,4})?$/.test(value), "invalid_decimal");
  const [whole, fraction = ""] = value.split(".");
  return BigInt(whole) * 10000n + BigInt(fraction.padEnd(4, "0"));
}

function uniqueById(rows, field, id, code) {
  requireCheck(typeof id === "string" && /^\d{1,30}$/.test(id), code);
  const matches = rows.filter(row => row?.[field] === id);
  requireCheck(matches.length === 1, code);
  return matches[0];
}

/** Verifies only the fixed synthetic invoice; never serializes the whole snapshot. */
export function verifySnapshot(snapshot) {
  requireCheck(snapshot?.status === "ok" && snapshot.provider === "moneybird"
    && Array.isArray(snapshot.purchase_invoices) && Array.isArray(snapshot.ledger_accounts)
    && Array.isArray(snapshot.tax_rates), "invalid_snapshot");
  const matches = snapshot.purchase_invoices.filter(invoice => invoice?.reference === REFERENCE);
  requireCheck(matches.length === 1, "test_invoice_not_unique");
  const invoice = matches[0];
  requireCheck(invoice.date === "2026-12-19" && invoice.currency === "EUR"
    && ["BREBO Testleverancier B.V.", "BREBO Testleverancier B.V. (fictief)"].includes(invoice.supplier_name),
    "test_invoice_identity_mismatch");
  requireCheck(invoice.prices_are_incl_tax === false, "invoice_price_mode_mismatch");
  requireCheck(typeof invoice.provider_document_id === "string"
    && /^\d{1,30}$/.test(invoice.provider_document_id), "invalid_document_id");
  requireCheck(decimal(invoice.totals?.net) === 1300000n
    && decimal(invoice.totals?.gross) === 1573000n, "invoice_totals_mismatch");
  requireCheck(Array.isArray(invoice.lines) && invoice.lines.length === 2, "invoice_lines_mismatch");
  const expected = [
    { description: "Montagewerk — testregel", observedDescription: "Montagewerk - testregel", quantity: 20000n, unit: 500000n, net: 1000000n },
    { description: "Materiaal — testregel", observedDescription: "Materiaal testregel", quantity: 30000n, unit: 100000n, net: 300000n },
  ];
  const lines = expected.map((want, index) => {
    const found = invoice.lines.filter(line => line?.description === want.description || line?.description === want.observedDescription);
    requireCheck(found.length === 1, "line_description_mismatch");
    const line = found[0];
    requireCheck(decimal(line.quantity) === want.quantity && decimal(line.unit_price) === want.unit
      && decimal(line.net_amount) === want.net, "line_amount_mismatch");
    const tax = uniqueById(snapshot.tax_rates, "provider_tax_rate_id", line.tax_rate_id, "tax_reference_unresolved");
    requireCheck(decimal(tax.percentage) === 210000n && tax.tax_rate_type === "purchase_invoice", "tax_rate_mismatch");
    const ledger = uniqueById(snapshot.ledger_accounts, "provider_account_id", line.ledger_account_id, "ledger_reference_unresolved");
    requireCheck(typeof ledger.name === "string" && ledger.name.trim().length > 0, "ledger_name_missing");
    return { row: index + 1, description: line.description, source_description: want.description,
      description_match: line.description === want.description ? "verbatim" : "observed_ocr_punctuation_variant", quantity: line.quantity,
      unit_price: line.unit_price, net_amount: line.net_amount, tax_rate_id: line.tax_rate_id,
      tax_percentage: tax.percentage, ledger_account_id: line.ledger_account_id, ledger_name: ledger.name };
  });
  const pdfs = (Array.isArray(invoice.attachments) ? invoice.attachments : []).filter(item =>
    item?.content_type === "application/pdf" && typeof item.filename === "string"
    && Number.isSafeInteger(item.size) && item.size > 0);
  requireCheck(pdfs.length > 0, "pdf_metadata_missing");
  return {
    status: "passed", evidence_scope: "moneybird_normalized_read_only_test_invoice",
    invoice: { provider_document_id: invoice.provider_document_id, reference: REFERENCE,
      date: invoice.date, supplier_name: invoice.supplier_name, currency: invoice.currency,
      net: "130.00", vat: "27.30", gross: "157.30", lines,
      pdf_metadata_count: pdfs.length },
    not_verified: ["source_pdf_byte_identity", "administration_identity", "cc_invoice_persistence", "cc_inbound_recognition_chain",
      ...(lines.some(line => line.description_match !== "verbatim") ? ["verbatim_source_line_descriptions"] : [])],
  };
}

async function boundedJson(response) {
  requireCheck(response.body !== null, "empty_response");
  const reader = response.body.getReader();
  const chunks = [];
  let size = 0;
  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) break;
      size += value.byteLength;
      requireCheck(size <= 16 * 1024 * 1024, "snapshot_too_large");
      chunks.push(value);
    }
    const bytes = new Uint8Array(size);
    let offset = 0;
    for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.byteLength; }
    try { return JSON.parse(new TextDecoder().decode(bytes)); }
    catch { throw new AcceptanceError("invalid_json"); }
  } finally { await reader.cancel().catch(() => {}); }
}

export async function runAcceptance({ secret, baseUrl, fetchImpl = fetch } = {}) {
  requireCheck(baseUrl === ORIGIN, "acceptance_url_mismatch");
  requireCheck(typeof secret === "string" && secret.length >= 24, "acceptance_secret_missing");
  const requestId = randomUUID();
  const timestamp = String(Math.floor(Date.now() / 1000));
  const canonical = ["GET", PATH, createHash("sha256").update("").digest("hex"), timestamp, requestId].join("\n");
  const signature = createHmac("sha256", secret).update(canonical).digest("hex");
  let response;
  try {
    response = await fetchImpl(ORIGIN + PATH, {
      method: "GET", redirect: "error", cache: "no-store", signal: AbortSignal.timeout(30000),
      headers: { Accept: "application/json", "X-BREBO-Request-Id": requestId,
        "X-BREBO-Timestamp": timestamp, "X-BREBO-Signature": "v1=" + signature },
    });
  } catch { throw new AcceptanceError("network_or_timeout"); }
  if (response.status !== 200) {
    let providerCode = "unavailable";
    try {
      const failure = await response.clone().json();
      const candidate = failure?.error?.code;
      if (typeof candidate === "string" && /^[a-z0-9_]{1,64}$/.test(candidate)) providerCode = candidate;
    } catch { /* never emit raw provider response bodies */ }
    throw new AcceptanceError("snapshot_http_" + response.status + "_" + providerCode);
  }
  const cache = response.headers.get("Cache-Control") ?? "";
  requireCheck(cache.split(",").map(value => value.trim()).includes("no-store"), "no_store_missing");
  let snapshot;
  try { snapshot = await boundedJson(response); }
  catch (error) {
    if (error instanceof AcceptanceError) throw error;
    throw new AcceptanceError("response_read_failed");
  }
  requireCheck(snapshot.request_id === requestId, "request_id_mismatch");
  return { ...verifySnapshot(snapshot), checked_at: new Date().toISOString(), request_id: requestId };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  runAcceptance({ secret: process.env.BREBO_ACCOUNTING_ACCEPTANCE_SHARED_SECRET,
    baseUrl: process.env.BREBO_ACCOUNTING_ACCEPTANCE_URL })
    .then(evidence => process.stdout.write(JSON.stringify(evidence, null, 2) + "\n"))
    .catch(error => {
      process.stderr.write(JSON.stringify({ status: "failed",
        code: error instanceof AcceptanceError ? error.code : "unexpected_error" }) + "\n");
      process.exitCode = 1;
    });
}
