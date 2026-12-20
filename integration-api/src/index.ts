import { speechBudgetUnits } from "./speech-budget";
import { analyzeRequestSchema } from "./contracts";
import { z } from "zod";
import { AgentEngine, type AgentContext } from "./agent-engine";
import { KnowledgeEngine } from "./agent-knowledge";
import { createAgentProvider, translateOnSiteText, observeMaintenancePhoto } from "./openai";
import { maintenancePhotoRequestSchema } from "./agent-maintenance-photo";
import { maintenanceTextRequestSchema } from "./agent-maintenance-text";
import { marketImpactRequestSchema } from "./agent-market-impact";
import { marketWeekRequestSchema, MARKET_WEEK_RESERVATION } from "./agent-market-week";
import { researchMarketWeek } from "./openai";
import { proposeMarketImpact } from "./openai";
import { rewriteMaintenanceText, readMailProposal } from "./openai";
import { mailReadRequestSchema } from "./agent-mail-read";
import { innovationFeasibilityRequestSchema, innovationWebRequestSchema, INNOVATION_WEB_EXTRA_RESERVATION } from "./agent-innovation-feasibility";
import { proposeInnovationFeasibility, researchInnovationWeb } from "./openai";
import { languageRequestSchema, employeeLanguageSchema, automaticEmployeeLanguageSchema, previewLanguage, type OnSiteEmployeeLanguageEnv } from "./onsite-language";
import { speechRequestSchema, decodeSpeechWave, speechPreview, MAX_SPEECH_BODY_BYTES } from "./onsite-speech";
import { fixedTimeEqual, hmacSha256Hex, sha256Hex } from "./crypto";
import { checkMoneybirdConnection, createAndSendSalesInvoice, getBusinessHealth, listPurchaseInvoices, listSalesInvoices, MoneybirdResponseError, SalesInvoiceDispatch } from "./moneybird";
import { analyzeWithOpenAI, ProviderResponseError, ProviderTimeoutError } from "./openai";
import { getMoneybirdBankData, MoneybirdBankResponseError } from "./moneybird-bank";
import { MoneybirdDocumentRecognitionProvider } from "./moneybird-document-recognition";
import { MoneybirdAccountingProvider } from "./moneybird-accounting-provider";
export { ReplayGuard } from "./replay-guard";
export { UsageGuard } from "./usage-guard";
export { SalesInvoiceDispatchGuard } from "./sales-invoice-dispatch-guard";

const UUID_V4 = /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const SIGNATURE = /^v1=([a-f0-9]{64})$/;

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const startedAt = Date.now();
    const url = new URL(request.url);
    const requestId = request.headers.get("X-BREBO-Request-Id") ?? crypto.randomUUID();
    let response: Response;

    try {
      if (url.pathname === "/health/status" && request.method === "GET") {
        response = await authenticatedHealth(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/connection" && request.method === "GET") {
        response = await accountingConnection(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/bank-data") {
        response = await accountingBankData(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/document-recognition/pending" && request.method === "GET") {
        response = await documentRecognitionPending(request, env, url.pathname, requestId);
      } else if (/^\/v1\/document-recognition\/documents\/[a-f0-9]{64}\/result$/.test(url.pathname) && request.method === "GET") {
        response = await recognitionDocumentResult(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/document-recognition/documents" && request.method === "POST") {
        response = await submitRecognitionDocument(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/provider/snapshot" && request.method === "GET") {
        response = await accountingProviderSnapshot(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/purchase-invoices" && request.method === "GET") {
        response = await accountingPurchaseInvoices(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/sales-invoices" && request.method === "GET") {
        response = await accountingSalesInvoices(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/business-health" && request.method === "GET") {
        response = await accountingBusinessHealth(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/communications/analyze" && request.method === "POST") {
        response = await analyze(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/onsite/employee/language" && request.method === "POST") {
        response = await onsiteEmployeeLanguage(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/onsite/speech/preview" && request.method === "POST") {
        response = await onsiteSpeechPreview(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/onsite/language/preview" && request.method === "POST") {
        response = await onsiteLanguagePreview(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/agent/propose" && request.method === "POST") {
        response = await agentProposal(request, env, url.pathname, requestId);
      } else if (url.pathname === "/v1/accounting/sales-invoices" && request.method === "POST") {
        response = await dispatchSalesInvoice(request, env, url.pathname, requestId);
      } else {
        response = errorResponse(404, "not_found", "Endpoint not found.", requestId);
      }
    } catch (error) {
      const category = error instanceof Error ? error.constructor.name : "UnknownError";
      console.error(JSON.stringify({ event: "request_failed", endpoint: url.pathname, category }));
      response = errorResponse(500, "internal_error", "Internal service error.", requestId);
    }

    if (url.pathname === "/v1/accounting/bank-data") response.headers.set("Cache-Control", "no-store, private");
    if (url.pathname.startsWith("/v1/document-recognition/")) response.headers.set("Cache-Control", "no-store, private");
    if (url.pathname.startsWith("/v1/accounting/provider/")) response.headers.set("Cache-Control", "no-store, private");
    console.log(JSON.stringify({ event: "request_completed", request_hash: await sha256Hex(requestId), endpoint: url.pathname, status: response.status, duration_ms: Date.now() - startedAt, worker_version: env.WORKER_VERSION }));
    return response;
  },
} satisfies ExportedHandler<Env>;

async function authenticatedHealth(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  return Response.json({ status: "healthy", api_version: env.API_VERSION, worker_version: env.WORKER_VERSION });
}

async function accountingBankData(request: Request, env: Env & { MONEYBIRD_BANK_READ_ENABLED?: string }, path: string, requestId: string): Promise<Response> {
  if (typeof env.BREBO_SHARED_SECRET !== "string" || env.BREBO_SHARED_SECRET.length < 24) {
    return errorResponse(503, "bank_not_configured", "Bank provider configuration is incomplete.", requestId);
  }
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (request.method !== "GET") return errorResponse(405, "method_not_allowed", "Bank data is read-only.", requestId, { Allow: "GET" });
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Bank data does not accept query parameters.", requestId);
  if (env.MONEYBIRD_BANK_READ_ENABLED !== "enabled") return errorResponse(503, "bank_read_disabled", "Bank read is not enabled.", requestId);
  if (!env.MONEYBIRD_ACCESS_TOKEN || !/^\d+$/.test(env.MONEYBIRD_ADMINISTRATION_ID ?? "")) {
    return errorResponse(503, "bank_not_configured", "Bank provider configuration is incomplete.", requestId);
  }
  try {
    const bank = await getMoneybirdBankData(env);
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", bank });
  } catch (error) {
    // Never log provider payloads, account numbers, bank descriptions or credentials.
    const details = error instanceof MoneybirdResponseError
      ? { category: error.message === "Invalid Moneybird bank response." ? "invalid_bank_response" : "provider_http_error", provider_status: error.status }
      : { category: "bank_transport_error" };
    return Response.json({ status:"error", request_id:safeRequestId(requestId), error:{
      code:"bank_read_failed", message:"Bank provider read failed.", ...details,
      ...(error instanceof MoneybirdBankResponseError ? { stage:error.stage } : {}),
    } }, { status:502 });
  }
}

async function accountingConnection(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (!env.MONEYBIRD_ACCESS_TOKEN || !env.MONEYBIRD_ADMINISTRATION_ID || env.MONEYBIRD_ADMINISTRATION_ID === "REPLACE_IN_DEPLOYMENT") {
    return errorResponse(503, "accounting_not_configured", "Accounting provider configuration is incomplete.", requestId);
  }
  try {
    const administration = await checkMoneybirdConnection(env);
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", connection: "healthy", administration });
  } catch (error) {
    if (error instanceof MoneybirdResponseError) {
      console.error(JSON.stringify({ event: "moneybird_connection_failed", request_hash: await sha256Hex(requestId), provider_status: error.status }));
      return errorResponse(502, "accounting_connection_failed", "Accounting provider connection check failed.", requestId);
    }
    throw error;
  }
}

async function accountingPurchaseInvoices(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (!env.MONEYBIRD_ACCESS_TOKEN || !env.MONEYBIRD_ADMINISTRATION_ID || env.MONEYBIRD_ADMINISTRATION_ID === "REPLACE_IN_DEPLOYMENT") {
    return errorResponse(503, "accounting_not_configured", "Accounting provider configuration is incomplete.", requestId);
  }
  try {
    const purchaseInvoices = await listPurchaseInvoices(env);
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", purchase_invoices: purchaseInvoices });
  } catch (error) {
    if (error instanceof MoneybirdResponseError) {
      console.error(JSON.stringify({ event: "moneybird_purchase_invoice_read_failed", request_hash: await sha256Hex(requestId), provider_status: error.status }));
      return errorResponse(502, "accounting_read_failed", "Accounting provider purchase invoice read failed.", requestId);
    }
    throw error;
  }
}

const MAX_RECOGNITION_UPLOAD_BYTES = 10 * 1024 * 1024;
const MAX_RECOGNITION_BODY_BYTES = 14 * 1024 * 1024;
const recognitionUploadSchema = z.object({
  filename: z.string().trim().min(1).max(180).regex(/^[A-Za-z0-9][A-Za-z0-9._ -]*\.(pdf|jpg|jpeg|png)$/i),
  content_type: z.enum(["application/pdf", "image/jpeg", "image/png"]),
  content_base64: z.string().min(12).max(MAX_RECOGNITION_BODY_BYTES),
  expected_administration_id: z.string().regex(/^\d{1,32}$/).optional(),
}).strict();

async function documentRecognitionPending(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & { MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED?: string };
  if (!env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length < 24) {
    return errorResponse(503, "document_recognition_not_configured", "Document recognition is not configured.", requestId);
  }
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (flags.MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED !== "enabled") {
    return errorResponse(503, "document_recognition_disabled", "Document recognition is not enabled.", requestId);
  }
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Unexpected query.", requestId);
  if (!env.MONEYBIRD_ACCESS_TOKEN || !/^\d+$/.test(env.MONEYBIRD_ADMINISTRATION_ID ?? "")) {
    return errorResponse(503, "document_recognition_not_configured", "Document recognition provider is not configured.", requestId);
  }
  try {
    const documents = await new MoneybirdDocumentRecognitionProvider(env).listPending();
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", documents }, {
      headers: { "Cache-Control": "no-store, private" },
    });
  } catch (error) {
    const providerStatus = error instanceof MoneybirdResponseError ? error.status : null;
    console.error(JSON.stringify({ event: "document_recognition_pending_failed", request_hash: await sha256Hex(requestId), provider_status: providerStatus }));
    return errorResponse(502, "document_recognition_read_failed", "Pending documents could not be read.", requestId, { "Cache-Control": "no-store, private" });
  }
}

async function submitRecognitionDocument(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & {
    MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED?: string;
    MONEYBIRD_DOCUMENT_INTAKE_ENABLED?: string;
  };
  if (!env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length < 24) {
    return errorResponse(503, "document_intake_not_configured", "Document intake is not configured.", requestId);
  }
  const body = await authenticatedJsonBody(request, env, path, requestId, MAX_RECOGNITION_BODY_BYTES);
  if (body instanceof Response) return body;
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Unexpected query.", requestId);
  if (flags.MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED !== "enabled" || flags.MONEYBIRD_DOCUMENT_INTAKE_ENABLED !== "enabled") {
    return errorResponse(503, "document_intake_disabled", "Document intake is not enabled.", requestId);
  }
  if (!env.MONEYBIRD_ACCESS_TOKEN || !/^\d+$/.test(env.MONEYBIRD_ADMINISTRATION_ID ?? "")) {
    return errorResponse(503, "document_intake_not_configured", "Document intake provider is not configured.", requestId);
  }

  let raw: unknown;
  try { raw = JSON.parse(body); } catch { return errorResponse(400, "invalid_request", "Request body is not valid JSON.", requestId); }
  const parsed = recognitionUploadSchema.safeParse(raw);
  if (!parsed.success) return errorResponse(422, "invalid_document", "Document upload does not match the supported contract.", requestId);
  if (parsed.data.expected_administration_id !== undefined &&
      parsed.data.expected_administration_id !== env.MONEYBIRD_ADMINISTRATION_ID) {
    return errorResponse(409, "document_administration_mismatch", "Document administration does not match.", requestId);
  }
  const encoded = parsed.data.content_base64;
  if (!/^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$/.test(encoded)) {
    return errorResponse(422, "invalid_document", "Document data is not valid base64.", requestId);
  }

  let binary: string;
  try { binary = atob(encoded); } catch { return errorResponse(422, "invalid_document", "Document data is not valid base64.", requestId); }
  if (binary.length < 8 || binary.length > MAX_RECOGNITION_UPLOAD_BYTES) {
    return errorResponse(413, "payload_too_large", "Document exceeds the 10 MB limit.", requestId);
  }
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index++) bytes[index] = binary.charCodeAt(index);
  const isPdf = parsed.data.content_type === "application/pdf" && new TextDecoder().decode(bytes.slice(0, 5)) === "%PDF-";
  const isJpeg = parsed.data.content_type === "image/jpeg" && bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff;
  const isPng = parsed.data.content_type === "image/png" && bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4e && bytes[3] === 0x47
    && bytes[4] === 0x0d && bytes[5] === 0x0a && bytes[6] === 0x1a && bytes[7] === 0x0a;
  if (!isPdf && !isJpeg && !isPng) return errorResponse(422, "invalid_document", "Document content does not match its declared type.", requestId);
  const extension = parsed.data.filename.split(".").pop()?.toLowerCase();
  const expectedExtensions = parsed.data.content_type === "application/pdf" ? ["pdf"] : parsed.data.content_type === "image/jpeg" ? ["jpg", "jpeg"] : ["png"];
  if (!extension || !expectedExtensions.includes(extension)) return errorResponse(422, "invalid_document", "Document filename does not match its declared type.", requestId);

  const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", bytes));
  const sourceSha256 = Array.from(digest, byte => byte.toString(16).padStart(2, "0")).join("");
  const commandHash = await sha256Hex("document-recognition:moneybird:" + sourceSha256);
  const commandFingerprint = await sha256Hex(sourceSha256 + "\n" + parsed.data.content_type);
  const now = Math.floor(Date.now() / 1000);
  const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(commandHash.slice(0, 2));
  let started: {
    accepted: boolean;
    record: { state: "provider_pending" | "completed" | "reconciliation_required"; response_json: string | null; updated_at: number };
  };
  try {
    started = await guard.beginRetained(commandHash, now);
  } catch {
    return errorResponse(503, "document_intake_guard_unavailable", "Document intake could not be safely authorized.", requestId);
  }
  if (!started.accepted) {
    if (started.record.state === "completed" && started.record.response_json) {
      try {
        const recorded = JSON.parse(started.record.response_json) as { command_fingerprint?: string; document?: { provider_administration_id?: string } };
        if (recorded.command_fingerprint !== commandFingerprint || !recorded.document ||
            recorded.document.provider_administration_id !== env.MONEYBIRD_ADMINISTRATION_ID) {
          return errorResponse(409, "document_reconciliation_required", "Stored document source differs; reconcile before retry.", requestId);
        }
        return Response.json({
          status: "ok", request_id: requestId, provider: "moneybird", document: recorded.document, idempotent_replay: true,
        }, { headers: { "Cache-Control": "no-store, private" } });
      } catch {
        return errorResponse(500, "document_intake_state_error", "Stored document result could not be read.", requestId);
      }
    }
    return errorResponse(409, "document_reconciliation_required", "Document upload is already in progress or requires reconciliation.", requestId);
  }

  try {
    const document = await new MoneybirdDocumentRecognitionProvider(env).submit({
      source_sha256: sourceSha256,
      filename: parsed.data.filename,
      content_type: parsed.data.content_type,
      bytes: bytes as Uint8Array<ArrayBuffer>,
    });
    await guard.complete(commandHash, JSON.stringify({ command_fingerprint: commandFingerprint, document }), Math.floor(Date.now() / 1000));
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", document }, {
      status: document.duplicate ? 200 : 202,
      headers: { "Cache-Control": "no-store, private" },
    });
  } catch (error) {
    try { await guard.requireReconciliation(commandHash, Math.floor(Date.now() / 1000)); } catch { /* retain the provider outcome as uncertain */ }
    const providerStatus = error instanceof MoneybirdResponseError ? error.status : null;
    console.error(JSON.stringify({ event: "document_intake_failed", request_hash: await sha256Hex(requestId), provider_status: providerStatus, reconciliation_required: true }));
    return errorResponse(502, "document_reconciliation_required", "Moneybird document upload outcome requires reconciliation before retry.", requestId, { "Cache-Control": "no-store, private" });
  }
}

/** Return only the classified document bound to a retained upload receipt. No list, no posting. */
async function recognitionDocumentResult(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & { MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED?: string; MONEYBIRD_DOCUMENT_RESULT_ENABLED?: string; MONEYBIRD_DOCUMENT_DOWNLOAD_HOST?: string };
  if (!env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length < 24)
    return errorResponse(503, "document_result_not_configured", "Document result is not configured.", requestId);
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Unexpected query.", requestId);
  if (flags.MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED !== "enabled" || flags.MONEYBIRD_DOCUMENT_RESULT_ENABLED !== "enabled")
    return errorResponse(503, "document_result_disabled", "Document result is not enabled.", requestId);
  const admin = env.MONEYBIRD_ADMINISTRATION_ID;
  const host = flags.MONEYBIRD_DOCUMENT_DOWNLOAD_HOST;
  if (!env.MONEYBIRD_ACCESS_TOKEN || !/^\d{1,32}$/.test(admin ?? "") ||
      !host || !/^[a-z0-9][a-z0-9.-]+\.[a-z]{2,}$/.test(host) ||
      host.endsWith(".localhost") || host.endsWith(".local") || host.endsWith(".internal"))
    return errorResponse(503, "document_result_not_configured", "Document result is not configured.", requestId);
  const source = path.split("/")[4]!;
  const commandHash = await sha256Hex("document-recognition:moneybird:" + source);
  const noStore = { "Cache-Control": "no-store, private" };
  try {
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(commandHash.slice(0, 2));
    const retained = await guard.readRetained(commandHash);
    if (!retained || retained.state !== "completed" || !retained.response_json)
      return errorResponse(409, "document_reconciliation_required", "A completed source receipt is required.", requestId, noStore);
    const receipt = JSON.parse(retained.response_json).document;
    if (receipt?.provider !== "moneybird" || receipt.source_sha256 !== source || receipt.provider_administration_id !== admin ||
        typeof receipt.provider_document_id !== "string" || !/^\d{1,32}$/.test(receipt.provider_document_id) ||
        typeof receipt.provider_attachment_id !== "string" || !/^\d{1,32}$/.test(receipt.provider_attachment_id) ||
        !Array.isArray(receipt.attachments) || receipt.attachments.length !== 1)
      return errorResponse(409, "document_reconciliation_required", "Source receipt does not match this administration.", requestId, noStore);
    const provider = new MoneybirdAccountingProvider(env);
    let invoice;
    try { invoice = await provider.getPurchaseInvoice(receipt.provider_document_id); }
    catch (error) {
      if (error instanceof MoneybirdResponseError && error.status === 404)
        return Response.json({ status: "waiting_for_purchase_invoice", provider: "moneybird", source_sha256: source,
          provider_administration_id: admin, provider_document_id: receipt.provider_document_id }, { headers: noStore });
      throw error;
    }
    const original = receipt.attachments[0];
    const matching = invoice.attachments.filter(a => a.provider_attachment_id === receipt.provider_attachment_id);
    if (matching.length !== 1 || matching[0]!.filename !== original.filename || matching[0]!.size !== original.size ||
        matching[0]!.content_type !== original.content_type || !Number.isSafeInteger(original.size) || original.size < 8 ||
        original.size > MAX_RECOGNITION_UPLOAD_BYTES)
      return errorResponse(409, "document_reconciliation_required", "Classified attachment does not match the source receipt.", requestId, noStore);
    // Moneybird documents a temporary redirect URL for downloads. Never forward the bearer token to that URL.
    const downloadPath = `https://moneybird.com/api/v2/${admin}/documents/purchase_invoices/${receipt.provider_document_id}/attachments/${receipt.provider_attachment_id}/download.json`;
    const redirect = await fetch(downloadPath, { method: "GET", headers: { Authorization: `Bearer ${env.MONEYBIRD_ACCESS_TOKEN}` },
      redirect: "manual", signal: AbortSignal.timeout(10000) });
    const location = redirect.headers.get("Location");
    if (redirect.status !== 302 || !location) throw new Error("download unavailable");
    const destination = new URL(location);
    if (destination.protocol !== "https:" || destination.hostname !== host || destination.port || destination.username || destination.password)
      return errorResponse(409, "document_download_host_unverified", "Attachment download destination is not approved.", requestId, noStore);
    const downloaded = await fetch(destination.toString(), { method: "GET", redirect: "manual", signal: AbortSignal.timeout(15000) });
    if (!downloaded.ok || !downloaded.body) throw new Error("download unavailable");
    const reader = downloaded.body.getReader();
    const bytes = new Uint8Array(original.size); let length = 0;
    try {
      while (true) {
        const { done, value } = await reader.read();
        if (done) break;
        if (length + value.byteLength > bytes.length) throw new Error("download size mismatch");
        bytes.set(value, length); length += value.byteLength;
      }
    } finally { await reader.cancel().catch(() => {}); }
    const hash = Array.from(new Uint8Array(await crypto.subtle.digest("SHA-256", bytes)), b => b.toString(16).padStart(2, "0")).join("");
    if (length !== bytes.length || hash !== source)
      return errorResponse(409, "document_source_mismatch", "Attachment bytes differ from the original.", requestId, noStore);
    const [accounts, taxes] = await Promise.all([provider.listLedgerAccounts(), provider.listTaxRates()]);
    // Return only referenced rubrication, no bank, payment, catalog or other invoice data.
    const lines = invoice.lines.map(line => ({
      provider_line_id: line.provider_line_id, description: line.description, quantity: line.quantity,
      unit_price: line.unit_price, net_amount: line.net_amount, tax_rate_id: line.tax_rate_id,
      ledger_account_id: line.ledger_account_id, row_order: line.row_order, is_optional: line.is_optional,
      is_selected: line.is_selected,
      ledger_name: accounts.filter(a => a.provider_account_id === line.ledger_account_id).length === 1 ?
        accounts.find(a => a.provider_account_id === line.ledger_account_id)!.name : null,
      tax_percentage: taxes.filter(t => t.provider_tax_rate_id === line.tax_rate_id && t.tax_rate_type === "purchase_invoice").length === 1 ?
        taxes.find(t => t.provider_tax_rate_id === line.tax_rate_id && t.tax_rate_type === "purchase_invoice")!.percentage : null,
    }));
    if (lines.length > 200) return errorResponse(409, "document_result_too_large", "Too many invoice lines for automatic review.", requestId, noStore);
    return Response.json({ status: "recognized", provider: "moneybird", source_sha256: source, source_bytes_verified: true,
      provider_administration_id: admin, provider_document_id: receipt.provider_document_id,
      provider_attachment_id: receipt.provider_attachment_id,
      proposal: { supplier_name: invoice.supplier_name, provider_contact_id: invoice.provider_contact_id, reference: invoice.reference,
        date: invoice.date, due_date: invoice.due_date, currency: invoice.currency,
        prices_are_incl_tax: invoice.prices_are_incl_tax, net: invoice.totals.net, gross: invoice.totals.gross,
        provider_updated_at: invoice.updated_at, lines } }, { headers: noStore });
  } catch {
    return errorResponse(502, "document_result_unavailable", "Document result could not be verified.", requestId, noStore);
  }
}

async function accountingProviderSnapshot(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & { MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED?: string };
  if (!env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length < 24) {
    return errorResponse(503, "accounting_provider_not_configured", "Accounting provider is not configured.", requestId);
  }
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (flags.MONEYBIRD_ACCOUNTING_PROVIDER_READ_ENABLED !== "enabled") {
    return errorResponse(503, "accounting_provider_read_disabled", "Accounting provider read access is not enabled.", requestId);
  }
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Unexpected query.", requestId);
  if (!env.MONEYBIRD_ACCESS_TOKEN || !/^\d+$/.test(env.MONEYBIRD_ADMINISTRATION_ID ?? "")) {
    return errorResponse(503, "accounting_provider_not_configured", "Accounting provider is not configured.", requestId);
  }
  try {
    const provider = new MoneybirdAccountingProvider(env);
    const [invoices, accounts, taxes] = await Promise.allSettled([
      provider.listPurchaseInvoices(),
      provider.listLedgerAccounts(),
      provider.listTaxRates(),
    ]);
    if (invoices.status === "rejected" || accounts.status === "rejected" || taxes.status === "rejected") {
      const requestHash = await sha256Hex(requestId);
      for (const [stage, result] of [["purchase_invoices", invoices], ["ledger_accounts", accounts], ["tax_rates", taxes]] as const) {
        if (result.status !== "rejected") continue;
        const error: unknown = result.reason;
        const providerStatus = error instanceof MoneybirdResponseError ? error.status : null;
        const kind = error instanceof MoneybirdResponseError
          ? error.message === "Moneybird request failed." ? "provider_http_error" : "invalid_provider_response"
          : "unexpected_provider_error";
        console.error(JSON.stringify({ event: "accounting_provider_snapshot_failed", request_hash: requestHash,
          provider_stage: stage, provider_status: providerStatus, provider_error_kind: kind }));
      }
      return errorResponse(502, "accounting_provider_read_failed", "Accounting provider snapshot could not be read.", requestId, { "Cache-Control": "no-store, private" });
    }
    const purchase_invoices = invoices.value, ledger_accounts = accounts.value, tax_rates = taxes.value;
    return Response.json({
      status: "ok",
      request_id: requestId,
      provider: provider.provider,
      purchase_invoices,
      ledger_accounts,
      tax_rates,
    }, { headers: { "Cache-Control": "no-store, private" } });
  } catch (error) {
    const providerStatus = error instanceof MoneybirdResponseError ? error.status : null;
    console.error(JSON.stringify({ event: "accounting_provider_snapshot_failed", request_hash: await sha256Hex(requestId), provider_status: providerStatus }));
    return errorResponse(502, "accounting_provider_read_failed", "Accounting provider snapshot could not be read.", requestId, { "Cache-Control": "no-store, private" });
  }
}

async function accountingSalesInvoices(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (!env.MONEYBIRD_ACCESS_TOKEN || !env.MONEYBIRD_ADMINISTRATION_ID || env.MONEYBIRD_ADMINISTRATION_ID === "REPLACE_IN_DEPLOYMENT") {
    return errorResponse(503, "accounting_not_configured", "Accounting provider configuration is incomplete.", requestId);
  }
  try {
    const salesInvoices = await listSalesInvoices(env);
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", sales_invoices: salesInvoices });
  } catch (error) {
    if (error instanceof MoneybirdResponseError) {
      console.error(JSON.stringify({ event: "moneybird_sales_invoice_read_failed", request_hash: await sha256Hex(requestId), provider_status: error.status }));
      return errorResponse(502, "accounting_read_failed", "Accounting provider sales invoice read failed.", requestId);
    }
    throw error;
  }
}

async function accountingBusinessHealth(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const auth = await authenticate(request, env, path, "", requestId);
  if (auth) return auth;
  if (!env.MONEYBIRD_ACCESS_TOKEN || !env.MONEYBIRD_ADMINISTRATION_ID || env.MONEYBIRD_ADMINISTRATION_ID === "REPLACE_IN_DEPLOYMENT") {
    return errorResponse(503, "accounting_not_configured", "Accounting provider configuration is incomplete.", requestId);
  }
  try {
    const businessHealth = await getBusinessHealth(env);
    return Response.json({ status: "ok", request_id: requestId, provider: "moneybird", business_health: businessHealth });
  } catch (error) {
    if (error instanceof MoneybirdResponseError) {
      console.error(JSON.stringify({ event: "moneybird_business_health_read_failed", request_hash: await sha256Hex(requestId), provider_status: error.status }));
      return errorResponse(502, "accounting_read_failed", "Accounting provider business-health read failed.", requestId);
    }
    throw error;
  }
}

async function dispatchSalesInvoice(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const bodyResult = await authenticatedJsonBody(request, env, path, requestId);
  if (bodyResult instanceof Response) return bodyResult;
  let raw: unknown;
  try { raw = JSON.parse(bodyResult); } catch { return errorResponse(400, "invalid_request", "Request body is not valid JSON.", requestId); }
  if (!raw || typeof raw !== "object") return errorResponse(400, "invalid_request", "Request does not match the contract.", requestId);
  const value = raw as Record<string, unknown>;
  if (typeof value.idempotency_key !== "string" || value.idempotency_key.length < 16 || !value.sales_invoice || typeof value.sales_invoice !== "object" || Array.isArray(value.sales_invoice) || (value.sending !== undefined && (!value.sending || typeof value.sending !== "object" || Array.isArray(value.sending)))) {
    return errorResponse(400, "invalid_request", "Request does not match the contract.", requestId);
  }

  if (!env.MONEYBIRD_ACCESS_TOKEN || !env.MONEYBIRD_ADMINISTRATION_ID || env.MONEYBIRD_ADMINISTRATION_ID === "REPLACE_IN_DEPLOYMENT") {
    return errorResponse(503, "accounting_not_configured", "Accounting provider configuration is incomplete.", requestId);
  }

  const commandHash = await sha256Hex(`sales-invoice:${value.idempotency_key}`);
  const commandFingerprint = await sha256Hex(bodyResult);
  const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(commandHash.slice(0, 2));
  const now = Math.floor(Date.now() / 1_000);
  const started = await guard.begin(commandHash, now + numberSetting(env.OUTBOUND_IDEMPOTENCY_TTL_SECONDS, 2_592_000), now);
  if (!started.accepted) {
    if (started.record.state === "completed" && started.record.response_json) {
      try {
        const recorded = JSON.parse(started.record.response_json);
        if (recorded.command_fingerprint !== commandFingerprint)
          return errorResponse(409, "reconciliation_required", "Stored dispatch command differs or lacks exact command proof; reconcile before retry.", requestId);
        return Response.json(recorded, { status: 200, headers: { "X-BREBO-Idempotent-Replay": "true" } });
      } catch {
        return errorResponse(500, "dispatch_state_error", "Stored accounting result could not be read.", requestId);
      }
    }
    return errorResponse(409, "reconciliation_required", "Sales invoice command is already in progress or requires reconciliation before retry.", requestId);
  }

  try {
    const invoice = await createAndSendSalesInvoice(value as unknown as SalesInvoiceDispatch, env);
    const responsePayload = { status: "ok", request_id: requestId, provider: "moneybird", sales_invoice: invoice, command_fingerprint: commandFingerprint };
    await guard.complete(commandHash, JSON.stringify(responsePayload), Math.floor(Date.now() / 1_000));
    return Response.json(responsePayload);
  } catch (error) {
    await guard.requireReconciliation(commandHash, Math.floor(Date.now() / 1_000));
    if (error instanceof MoneybirdResponseError) {
      console.error(JSON.stringify({ event: "moneybird_sales_invoice_failed", request_hash: await sha256Hex(requestId), provider_status: error.status, reconciliation_required: true }));
      return errorResponse(502, "reconciliation_required", "Accounting provider outcome requires reconciliation before retry.", requestId);
    }
    console.error(JSON.stringify({ event: "moneybird_sales_invoice_uncertain", request_hash: await sha256Hex(requestId), reconciliation_required: true }));
    return errorResponse(502, "reconciliation_required", "Accounting provider outcome is uncertain and requires reconciliation before retry.", requestId);
  }
}

async function analyze(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const bodyResult = await authenticatedJsonBody(request, env, path, requestId);
  if (bodyResult instanceof Response) return bodyResult;
  const body = bodyResult;
  let raw: unknown;
  try { raw = JSON.parse(body); } catch { return errorResponse(400, "invalid_request", "Request body is not valid JSON.", requestId); }
  const parsed = analyzeRequestSchema.safeParse(raw);
  if (!parsed.success) {
    const unsafeTestData = parsed.error.issues.some((issue) => issue.path[0] === "contains_real_data");
    return errorResponse(unsafeTestData ? 422 : 400, unsafeTestData ? "unsafe_or_unprocessable" : "invalid_request", unsafeTestData ? "Test mode cannot process real data." : "Request does not match the contract.", requestId);
  }
  if (parsed.data.communication.message.length > numberSetting(env.MAX_INPUT_CHARS, 12_000)) return errorResponse(400, "invalid_request", "Message exceeds the configured limit.", requestId);
  const requestHash = await sha256Hex(requestId);
  const replay = env.REPLAY_GUARD.getByName(requestHash.slice(0, 2));
  const now = Math.floor(Date.now() / 1_000);
  if (!(await replay.useOnce(requestHash, now + numberSetting(env.REPLAY_TTL_SECONDS, 600), now))) return errorResponse(409, "replayed_request", "Request identifier was already used.", requestId);
  const usage = env.USAGE_GUARD.getByName("brebo-office");
  const maxOutputTokens = numberSetting(env.OPENAI_MAX_OUTPUT_TOKENS, 2_000);
  const usageDecision = await usage.reserve(now, numberSetting(env.RATE_WINDOW_SECONDS, 60), numberSetting(env.MAX_ANALYSES_PER_WINDOW, 30), new Date(now * 1_000).toISOString().slice(0, 7), Math.ceil(body.length / 4) + maxOutputTokens, numberSetting(env.MONTHLY_TOKEN_BUDGET, 2_000_000));
  if (usageDecision === "rate_limited") return errorResponse(429, "rate_limited", "Analysis rate limit reached.", requestId, { "Retry-After": String(numberSetting(env.RATE_WINDOW_SECONDS, 60)) });
  if (usageDecision === "budget_exhausted") return errorResponse(429, "budget_exhausted", "Monthly AI budget limit reached.", requestId);
  try {
    const analysis = await analyzeWithOpenAI(parsed.data, env);
    return Response.json({ status: "ok", mode: parsed.data.test_mode ? "test" : "production", stored: false, sent: false, request_id: requestId, analysis });
  } catch (error) {
    if (error instanceof ProviderTimeoutError) return errorResponse(504, "provider_timeout", "AI provider timed out.", requestId);
    if (error instanceof ProviderResponseError) return errorResponse(502, "provider_error", "AI provider could not complete the analysis.", requestId);
    throw error;
  }
}

export const agentRequestSchema = z.object({
  actorId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  projectId: z.string().regex(/^[1-9][0-9]{0,18}$/).optional(),
  calculationDraftId: z.string().regex(/^[1-9][0-9]{0,18}$/).optional(),
  knowledgeProjectId: z.string().regex(/^[1-9][0-9]{0,18}$/).optional(),
  task: z.string().trim().min(1).max(12000),
  knowledge: z.array(z.object({
    id: z.string().regex(/^[a-f0-9]{32}$/), revision: z.number().int().positive(),
    title: z.string().min(1).max(255), content: z.string().min(1).max(40000),
    source: z.string().min(1).max(1000), status: z.literal("approved"),
    approvedBy: z.string().min(1).max(191), approvedAt: z.string().refine(v => Number.isFinite(Date.parse(v))),
  }).strict()).max(20),
}).strict().refine(v => Boolean(v.projectId) !== Boolean(v.calculationDraftId)
  && (!v.knowledgeProjectId || Boolean(v.calculationDraftId))
  && (!v.calculationDraftId || v.knowledge.length === 0 || Boolean(v.knowledgeProjectId)));

/** Signed Office server is the sole authority for draft and independent knowledge-project ACL. */
async function agentProposal(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & { OFFICE_AGENT_PROPOSALS_ENABLED?: string; OFFICE_AGENT_CALCULATION_ENABLED?: string };
  if (flags.OFFICE_AGENT_PROPOSALS_ENABLED !== "enabled") return errorResponse(404, "not_found", "Endpoint not found.", requestId);
  const body = await authenticatedJsonBody(request, env, path, requestId);
  if (body instanceof Response) return body;
  let raw: unknown;
  try { raw = JSON.parse(body); } catch { return errorResponse(400, "invalid_request", "Invalid JSON.", requestId); }
  if (raw && typeof raw === "object" && "kind" in raw && raw.kind === "maintenance_photo") {
    const photoFlags = env as Env & { OFFICE_AGENT_MAINTENANCE_PHOTO_ENABLED?: string };
    if (photoFlags.OFFICE_AGENT_MAINTENANCE_PHOTO_ENABLED !== "enabled") return errorResponse(404, "not_found", "Endpoint not found.", requestId);
    const photo = maintenancePhotoRequestSchema.safeParse(raw);
    if (!photo.success) return errorResponse(400, "invalid_request", "Invalid maintenance photo request.", requestId);
    // Office server attests to the authenticated actor, building ACL and verified source
    // through the existing HMAC. No browser-side credential or image URL is accepted.
    const usageError = await reserveAgentUsage(env, requestId, body.length);
    if (usageError) return usageError;
    try {
      const result = await observeMaintenancePhoto(photo.data, env);
      return Response.json({ status: "ok", request_id: requestId, proposal: {
        text: result.summary, suggestedTools: [], humanReviewRequired: true,
        maintenanceObservation: result,
        source: { buildingId: photo.data.buildingId, photoId: photo.data.photoId, revision: photo.data.revision, originalSha256: photo.data.originalSha256 },
      } }, { headers: { "Cache-Control": "no-store" } });
    } catch (error) {
      if (error instanceof ProviderTimeoutError) return errorResponse(504, "provider_timeout", "AI provider timed out.", requestId);
      if (error instanceof ProviderResponseError) return errorResponse(502, "provider_error", "AI provider failed.", requestId);
      throw error;
    }
  }
  if (raw && typeof raw === "object" && "kind" in raw && raw.kind === "maintenance_text") {
    const textFlags=env as Env & { OFFICE_AGENT_MAINTENANCE_TEXT_ENABLED?:string };
    if(textFlags.OFFICE_AGENT_MAINTENANCE_TEXT_ENABLED!=="enabled")return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed=maintenanceTextRequestSchema.safeParse(raw);
    if(!parsed.success || await sha256Hex(parsed.data.text)!==parsed.data.textSha256)return errorResponse(400,"invalid_request","Invalid maintenance text request.",requestId);
    const usageError=await reserveAgentUsage(env,requestId,body.length);
    if(usageError)return usageError;
    const {buildingId,revision,chapter,contextSha256,textSha256}=parsed.data;
    try{
      const result=await rewriteMaintenanceText(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{text:result.text,suggestedTools:[],humanReviewRequired:true,source:{buildingId,revision,chapter,contextSha256,textSha256}}},{headers:{"Cache-Control":"no-store"}});
    }catch(error){
      if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if(error instanceof ProviderResponseError)return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }
  if (raw && typeof raw === "object" && "kind" in raw && raw.kind === "mail_read") {
    const mailFlags=env as Env & { OFFICE_AGENT_MAIL_READ_ENABLED?:string; OFFICE_AGENT_MAIL_PRIVACY_VERIFIED?:string };
    if(mailFlags.OFFICE_AGENT_MAIL_READ_ENABLED!=="enabled" || mailFlags.OFFICE_AGENT_MAIL_PRIVACY_VERIFIED!=="enabled")return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed=mailReadRequestSchema.safeParse(raw);
    if(!parsed.success || await sha256Hex(parsed.data.sourceText)!==parsed.data.sourceSha256)return errorResponse(400,"invalid_request","Invalid mail read request.",requestId);
    const usageError=await reserveAgentUsage(env,requestId,new TextEncoder().encode(body).byteLength);
    if(usageError)return usageError;
    const {actorId,messageId,sourceSha256,attachmentSha256,sourceTruncated}=parsed.data;
    try{
      const {invoiceFields,...result}=await readMailProposal(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{text:result.summary,suggestedTools:[],humanReviewRequired:true,mailObservation:result,invoiceFields,source:{actorId,messageId,sourceSha256,attachmentSha256,sourceTruncated}}},{headers:{"Cache-Control":"no-store"}});
    }catch(error){
      if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if(error instanceof ProviderResponseError)return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }
  if(raw && typeof raw==="object" && "kind" in raw && raw.kind==="innovation_web_research"){
    const webFlags=env as Env & { OFFICE_AGENT_INNOVATION_ENABLED?:string; OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED?:string;
      OFFICE_AGENT_INNOVATION_WEB_ENABLED?:string; OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED?:string };
    if(webFlags.OFFICE_AGENT_INNOVATION_ENABLED!=="enabled"||webFlags.OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED!=="enabled"||
      webFlags.OFFICE_AGENT_INNOVATION_WEB_ENABLED!=="enabled"||webFlags.OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED!=="enabled")
      return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed=innovationWebRequestSchema.safeParse(raw);
    if(!parsed.success||await sha256Hex(parsed.data.question)!==parsed.data.questionSha256)
      return errorResponse(400,"invalid_request","Invalid public research request.",requestId);
    const usageError=await reserveAgentUsage(env,requestId,new TextEncoder().encode(body).byteLength,INNOVATION_WEB_EXTRA_RESERVATION);
    if(usageError)return usageError;
    try{
      const result=await researchInnovationWeb(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{
        text:"Openbaar bronnenonderzoek; onafhankelijk te beoordelen.",suggestedTools:[],humanReviewRequired:true,
        innovationWebResearch:result,source:{category:parsed.data.category,questionSha256:parsed.data.questionSha256,criterion:parsed.data.criterion}
      }},{headers:{"Cache-Control":"no-store, private"}});
    }catch(error){
      if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if(error instanceof ProviderResponseError)return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }
  if(raw && typeof raw==="object" && "kind" in raw && raw.kind==="innovation_feasibility"){
    const innovationFlags=env as Env & { OFFICE_AGENT_INNOVATION_ENABLED?:string; OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED?:string };
    if(innovationFlags.OFFICE_AGENT_INNOVATION_ENABLED!=="enabled" || innovationFlags.OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED!=="enabled")
      return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed=innovationFeasibilityRequestSchema.safeParse(raw);
    if(!parsed.success || await sha256Hex(parsed.data.question)!==parsed.data.questionSha256)
      return errorResponse(400,"invalid_request","Invalid innovation research request.",requestId);
    const usageError=await reserveAgentUsage(env,requestId,new TextEncoder().encode(body).byteLength);
    if(usageError)return usageError;
    try{
      const result=await proposeInnovationFeasibility(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{
        text:"Concept onderzoeksopzet; geen bronnen geverifieerd.",suggestedTools:[],humanReviewRequired:true,
        innovationFeasibility:result,source:{category:parsed.data.category,questionSha256:parsed.data.questionSha256}
      }},{headers:{"Cache-Control":"no-store, private"}});
    }catch(error){
      if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if(error instanceof ProviderResponseError)return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }

  if(raw && typeof raw==="object" && "kind" in raw && raw.kind==="market_week_research"){
    const marketFlags=env as Env & { OFFICE_AGENT_MARKET_WEEK_ENABLED?:string; OFFICE_AGENT_MARKET_WEEK_PUBLIC_VERIFIED?:string };
    if(marketFlags.OFFICE_AGENT_MARKET_WEEK_ENABLED!=="enabled"||marketFlags.OFFICE_AGENT_MARKET_WEEK_PUBLIC_VERIFIED!=="enabled")
      return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed=marketWeekRequestSchema.safeParse(raw);
    if(!parsed.success)return errorResponse(400,"invalid_request","Invalid weekly market research request.",requestId);
    const usageError=await reserveAgentUsage(env,requestId,new TextEncoder().encode(body).byteLength,MARKET_WEEK_RESERVATION);
    if(usageError)return usageError;
    try{
      const result=await researchMarketWeek(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{
        text:"Openbare sectoranalyse; menselijke controle vereist.",suggestedTools:[],humanReviewRequired:true,
        marketWeekResearch:result,source:{week_end:parsed.data.week_end}
      }},{headers:{"Cache-Control":"no-store, private"}});
    }catch(error){
      if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if(error instanceof ProviderResponseError)return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }
  if (raw && typeof raw === "object" && "kind" in raw && raw.kind === "market_impact") {
    const marketFlags = env as Env & { OFFICE_AGENT_MARKET_IMPACT_ENABLED?: string; OFFICE_AGENT_MARKET_IMPACT_PRIVACY_VERIFIED?: string };
    if (marketFlags.OFFICE_AGENT_MARKET_IMPACT_ENABLED !== "enabled" || marketFlags.OFFICE_AGENT_MARKET_IMPACT_PRIVACY_VERIFIED !== "enabled")
      return errorResponse(404,"not_found","Endpoint not found.",requestId);
    const parsed = marketImpactRequestSchema.safeParse(raw);
    if (!parsed.success) return errorResponse(400,"invalid_request","Invalid market impact request.",requestId);
    const usageError = await reserveAgentUsage(env,requestId,new TextEncoder().encode(body).byteLength);
    if (usageError) return usageError;
    try {
      const result = await proposeMarketImpact(parsed.data,env);
      return Response.json({status:"ok",request_id:requestId,proposal:{
        text:"Concept impactanalyse, menselijke beoordeling verplicht.",suggestedTools:[],humanReviewRequired:true,
        marketImpact:result,source:{source_sha256:parsed.data.source_sha256,context_sha256:parsed.data.context_sha256}
      }},{headers:{"Cache-Control":"no-store, private"}});
    } catch (error) {
      if (error instanceof ProviderTimeoutError) return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
      if (error instanceof ProviderResponseError) return errorResponse(502,"provider_error","AI provider failed.",requestId);
      throw error;
    }
  }
  const parsed = agentRequestSchema.safeParse(raw);
  if (!parsed.success) return errorResponse(400, "invalid_request", "Invalid agent request.", requestId);
  const data = parsed.data;
  if (data.calculationDraftId && flags.OFFICE_AGENT_CALCULATION_ENABLED !== "enabled") return errorResponse(404, "not_found", "Endpoint not found.", requestId);
  if (new Set(data.knowledge.map(k => k.id)).size !== data.knowledge.length) return errorResponse(400, "invalid_request", "Duplicate knowledge.", requestId);
  const usageError = await reserveAgentUsage(env, requestId, body.length);
  if (usageError) return usageError;
  const context: AgentContext = { actorId: data.actorId, scope: data.calculationDraftId ? { kind: "calculation_draft", id: data.calculationDraftId } : { kind: "project", id: data.projectId! } };
  const matches = (c: AgentContext) => c.actorId === context.actorId && c.scope.kind === context.scope.kind && c.scope.id === context.scope.id;
  const knowledge = new KnowledgeEngine({ current: async c => matches(c) ? data.knowledge : [] }, { canRead: async c => matches(c) });
  const engine = new AgentEngine(createAgentProvider(env), { canAccess: async c => matches(c), canUse: async () => false }, [], knowledge);
  try {
    const proposal = await engine.propose(context, data.task, data.knowledge.map(k => k.id));
    return Response.json({ status: "ok", request_id: requestId, proposal }, { headers: { "Cache-Control": "no-store" } });
  } catch (error) {
    if (error instanceof ProviderTimeoutError) return errorResponse(504, "provider_timeout", "AI provider timed out.", requestId);
    if (error instanceof ProviderResponseError) return errorResponse(502, "provider_error", "AI provider failed.", requestId);
    throw error;
  }
}

/** Existing replay, rate and budget guards shared by all agent proposal kinds. */
async function reserveAgentUsage(env: Env, requestId: string, bodyLength: number, extraReservation = 0): Promise<Response | null> {
  const now = Math.floor(Date.now() / 1000), requestHash = await sha256Hex(requestId);
  if (!(await env.REPLAY_GUARD.getByName(requestHash.slice(0, 2)).useOnce(requestHash, now + numberSetting(env.REPLAY_TTL_SECONDS, 600), now))) return errorResponse(409, "replayed_request", "Request identifier was already used.", requestId);
  const decision = await env.USAGE_GUARD.getByName("brebo-office").reserve(now, numberSetting(env.RATE_WINDOW_SECONDS, 60), numberSetting(env.MAX_ANALYSES_PER_WINDOW, 30), new Date(now * 1000).toISOString().slice(0, 7), Math.ceil(bodyLength / 4) + numberSetting(env.OPENAI_MAX_OUTPUT_TOKENS, 2000) + extraReservation, numberSetting(env.MONTHLY_TOKEN_BUDGET, 2000000));
  if (decision === "rate_limited" || decision === "budget_exhausted") return errorResponse(429, decision, "AI usage limit reached.", requestId);
  return null;
}


async function onsiteLanguagePreview(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags = env as Env & { ONSITE_LANGUAGE_PREVIEW_ENABLED?: string };
  // Deliberately disabled by default; only the authenticated Office server may
  // request a synthetic preview. No device or public-client access.
  if (flags.ONSITE_LANGUAGE_PREVIEW_ENABLED !== "enabled" ||
      !env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length < 24 ||
      !env.OPENAI_API_KEY?.trim()) {
    return errorResponse(503, "onsite_language_disabled", "Language preview is not enabled.", requestId);
  }
  if (new URL(request.url).search !== "") return errorResponse(400, "invalid_request", "Unexpected query.", requestId);
  const body = await authenticatedJsonBody(request, env, path, requestId);
  if (body instanceof Response) return body;
  let raw: unknown;
  try { raw = JSON.parse(body); } catch { return errorResponse(400, "invalid_request", "Invalid JSON.", requestId); }
  const parsed = languageRequestSchema.safeParse(raw);
  if (!parsed.success) return errorResponse(422, "invalid_request", "Only the synthetic language preview contract is accepted.", requestId);
  const usage = await reserveOnSitePreview(env, requestId, new TextEncoder().encode(body).byteLength);
  if (usage) return usage;
  try {
    const result = previewLanguage(parsed.data, await translateOnSiteText(parsed.data, env));
    return Response.json({ ...result, request_id: requestId }, { headers: { "Cache-Control": "no-store, private" } });
  } catch (error) {
    if (error instanceof ProviderTimeoutError) return errorResponse(504, "provider_timeout", "AI provider timed out.", requestId);
    return errorResponse(502, "provider_error", "AI provider could not prepare the language preview.", requestId);
  }
}



async function reserveOnSitePreview(
  env: Env,
  requestId: string,
  units: number,
  budgetKind: "text" | "speech" = "text"
): Promise<Response | null> {
  const now = Math.floor(Date.now() / 1000), requestHash = await sha256Hex(requestId);
  try {
    if (!(await env.REPLAY_GUARD.getByName(requestHash.slice(0, 2)).useOnce(requestHash, now + numberSetting(env.REPLAY_TTL_SECONDS, 600), now))) {
      return errorResponse(409, "replayed_request", "Request identifier was already used.", requestId);
    }
    const decision = await env.USAGE_GUARD.getByName("brebo-office").reserve(
      now, numberSetting(env.RATE_WINDOW_SECONDS, 60), numberSetting(env.MAX_ANALYSES_PER_WINDOW, 30),
      new Date(now * 1000).toISOString().slice(0, 7),
      units + numberSetting(env.OPENAI_MAX_OUTPUT_TOKENS, 2000),
      budgetKind === "speech"
        ? numberSetting(
            (env as Env & { MONTHLY_SPEECH_BUDGET?: string }).MONTHLY_SPEECH_BUDGET ?? "100000",
            100000
          )
        : numberSetting(env.MONTHLY_TOKEN_BUDGET, 2000000),
      budgetKind
    );
    if (decision === "rate_limited" || decision === "budget_exhausted") return errorResponse(429, decision, "AI usage limit reached.", requestId);
    if (decision !== "accepted") return errorResponse(503, "usage_guard_unavailable", "AI usage could not be authorized.", requestId);
  } catch {
    return errorResponse(503, "usage_guard_unavailable", "AI usage could not be authorized.", requestId);
  }
  return null;
}

async function onsiteEmployeeLanguage(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags: OnSiteEmployeeLanguageEnv = env;
  // Separate from the synthetic preview. Server-to-server HMAC only; neither
  // a client-supplied employee ID nor a test-data assertion grants access.
  if(flags.ONSITE_EMPLOYEE_LANGUAGE_ENABLED!=="enabled" || flags.ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED!=="enabled" ||
     !env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length<24 || !env.OPENAI_API_KEY?.trim()) {
    return errorResponse(503,"onsite_employee_language_disabled","Employee language processing is not enabled.",requestId);
  }
  if(new URL(request.url).search!=="")return errorResponse(400,"invalid_request","Unexpected query.",requestId);
  const body=await authenticatedJsonBody(request,env,path,requestId,MAX_SPEECH_BODY_BYTES);
  if(body instanceof Response)return body;
  let raw:unknown;try{raw=JSON.parse(body);}catch{return errorResponse(400,"invalid_request","Invalid JSON.",requestId);}
  const manual=employeeLanguageSchema.safeParse(raw);
  const automatic=automaticEmployeeLanguageSchema.safeParse(raw);
  if(!manual.success&&!automatic.success)return errorResponse(422,"invalid_request","Invalid language processing authorization.",requestId);
  if(automatic.success&&(flags.ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_ENABLED!=="enabled"||
     flags.ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_POLICY_VERIFIED!=="enabled"))
    return errorResponse(503,"onsite_automatic_language_disabled","Automatic language processing is not enabled.",requestId);
  const input=manual.success?manual.data:automatic.data!;
  let audio:Uint8Array<ArrayBuffer>|null=null;
  if(input.kind==="speech"){
    try{audio=decodeSpeechWave(input.audio_base64);}catch{return errorResponse(422,"invalid_audio","Expected bounded PCM WAV.",requestId);}
  }
  const usage = audio
    ? await reserveOnSitePreview(env, requestId, speechBudgetUnits(audio), "speech")
    : await reserveOnSitePreview(env, requestId, new TextEncoder().encode(body).byteLength);
  if(usage)return usage;
  try {
    const result=input.kind==="speech"&&audio
      ? await speechPreview(input,audio,env)
      : input.kind==="text" ? previewLanguage(input,await translateOnSiteText(input,env,true)) : null;
    if(!result)throw new Error("Missing speech input");
    return Response.json({...result,contract:"onsite-employee-language-v1",kind:input.kind,request_id:requestId},
      {headers:{"Cache-Control":"no-store, private"}});
  }catch(error){
    if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
    return errorResponse(502,"provider_error","AI provider could not process the language request.",requestId);
  }
}

async function onsiteSpeechPreview(request: Request, env: Env, path: string, requestId: string): Promise<Response> {
  const flags=env as Env & {ONSITE_LANGUAGE_PREVIEW_ENABLED?:string;ONSITE_SPEECH_PREVIEW_ENABLED?:string};
  if(flags.ONSITE_LANGUAGE_PREVIEW_ENABLED!=="enabled" || flags.ONSITE_SPEECH_PREVIEW_ENABLED!=="enabled" ||
     !env.BREBO_SHARED_SECRET || env.BREBO_SHARED_SECRET.length<24 || !env.OPENAI_API_KEY?.trim()) {
    return errorResponse(503,"onsite_speech_disabled","Speech preview is not enabled.",requestId);
  }
  if(new URL(request.url).search!=="")return errorResponse(400,"invalid_request","Unexpected query.",requestId);
  const body=await authenticatedJsonBody(request,env,path,requestId,MAX_SPEECH_BODY_BYTES);
  if(body instanceof Response)return body;
  let raw:unknown;try{raw=JSON.parse(body);}catch{return errorResponse(400,"invalid_request","Invalid JSON.",requestId);}
  const parsed=speechRequestSchema.safeParse(raw);
  if(!parsed.success)return errorResponse(422,"invalid_request","Only synthetic audio preview is accepted.",requestId);
  let audio:Uint8Array<ArrayBuffer>;
  try{audio=decodeSpeechWave(parsed.data.audio_base64);}catch{return errorResponse(422,"invalid_audio","Expected bounded PCM WAV test audio.",requestId);}
  const usage = await reserveOnSitePreview(
    env, requestId, speechBudgetUnits(audio), "speech"
  );
  if(usage)return usage;
  try {
    const result=await speechPreview(parsed.data,audio,env);
    return Response.json({...result,request_id:requestId},{headers:{"Cache-Control":"no-store, private"}});
  }catch(error){
    if(error instanceof ProviderTimeoutError)return errorResponse(504,"provider_timeout","AI provider timed out.",requestId);
    return errorResponse(502,"provider_error","AI provider could not prepare the speech preview.",requestId);
  }
}

async function authenticatedJsonBody(request: Request, env: Env, path: string, requestId: string, limitOverride?: number): Promise<string | Response> {
  const contentType = request.headers.get("Content-Type")?.split(";", 1)[0]?.trim().toLowerCase();
  if (contentType !== "application/json") return errorResponse(415, "unsupported_media_type", "Content-Type must be application/json.", requestId);
  const maxBytes = limitOverride ?? numberSetting(env.MAX_BODY_BYTES, 32_768);
  const contentLength = Number(request.headers.get("Content-Length"));
  if (Number.isFinite(contentLength) && contentLength > maxBytes) return errorResponse(413, "payload_too_large", "Request body is too large.", requestId);
  const body = await readBoundedBody(request, maxBytes);
  if (body === null) return errorResponse(413, "payload_too_large", "Request body is too large.", requestId);
  const auth = await authenticate(request, env, path, body, requestId);
  return auth ?? body;
}

async function authenticate(request: Request, env: Env, path: string, body: string, requestId: string): Promise<Response | null> {
  const timestampText = request.headers.get("X-BREBO-Timestamp") ?? "";
  const signatureText = request.headers.get("X-BREBO-Signature") ?? "";
  const signature = SIGNATURE.exec(signatureText)?.[1];
  const timestamp = Number(timestampText);
  if (!UUID_V4.test(requestId) || !Number.isInteger(timestamp) || timestamp <= 0 || !signature) return errorResponse(401, "invalid_signature", "Request authentication failed.", safeRequestId(requestId));
  const now = Math.floor(Date.now() / 1_000);
  if (Math.abs(now - timestamp) > numberSetting(env.MAX_CLOCK_SKEW_SECONDS, 300)) return errorResponse(401, "invalid_signature", "Request authentication failed.", requestId);
  const bodyHash = await sha256Hex(body);
  const canonical = [request.method.toUpperCase(), path, bodyHash, timestampText, requestId].join("\n");
  const expected = await hmacSha256Hex(env.BREBO_SHARED_SECRET, canonical);
  if (!(await fixedTimeEqual(signature, expected))) return errorResponse(401, "invalid_signature", "Request authentication failed.", requestId);
  return null;
}

async function readBoundedBody(request: Request, maxBytes: number): Promise<string | null> {
  if (!request.body) return "";
  const reader = request.body.getReader(); const decoder = new TextDecoder("utf-8", { fatal: true }); let received = 0; let value = "";
  try { while (true) { const chunk = await reader.read(); if (chunk.done) break; received += chunk.value.byteLength; if (received > maxBytes) { await reader.cancel(); return null; } value += decoder.decode(chunk.value, { stream: true }); } value += decoder.decode(); return value; } catch { return ""; }
}

function errorResponse(status: number, code: string, message: string, requestId: string, headers?: HeadersInit): Response { return Response.json({ status: "error", request_id: safeRequestId(requestId), error: { code, message } }, headers ? { status, headers } : { status }); }
function safeRequestId(value: string): string { return UUID_V4.test(value) ? value : "00000000-0000-4000-8000-000000000000"; }
function numberSetting(value: string, fallback: number): number { const parsed = Number.parseInt(value, 10); return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback; }
