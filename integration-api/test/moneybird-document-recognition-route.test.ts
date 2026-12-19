import { env } from "cloudflare:test";
import { afterEach, describe, expect, it, vi } from "vitest";
import router from "../src/router";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path = "/v1/document-recognition/documents";
const pendingPath = "/v1/document-recognition/pending";
const secret = "test-shared-secret-with-sufficient-length";

async function signedRequest(pathname: string, method: string, body = ""): Promise<Request> {
  const requestId = crypto.randomUUID();
  const timestamp = String(Math.floor(Date.now() / 1000));
  const signature = await hmacSha256Hex(secret, [
    method.toUpperCase(), pathname, await sha256Hex(body), timestamp, requestId,
  ].join("\n"));
  return new Request("https://example.test" + pathname, {
    method,
    headers: {
      "Content-Type": method === "POST" ? "application/json" : "application/json",
      "X-BREBO-Request-Id": requestId,
      "X-BREBO-Timestamp": timestamp,
      "X-BREBO-Signature": "v1=" + signature,
    },
    ...(method === "POST" ? { body } : {}),
  });
}

function toBase64(bytes: Uint8Array): string {
  let binary = "";
  for (const byte of bytes) binary += String.fromCharCode(byte);
  return btoa(binary);
}

async function fixture() {
  const bytes = new TextEncoder().encode("%PDF-1.4\nBREBO-SYNTHETIC-" + crypto.randomUUID() + "\n");
  const filename = "synthetic-invoice-" + crypto.randomUUID() + ".pdf";
  const body = JSON.stringify({ filename, content_type: "application/pdf", content_base64: toBase64(bytes) });
  const sourceHash = await sha256Hex(new TextDecoder().decode(bytes));
  return { bytes, filename, body, sourceHash };
}

const baseEnv = {
  ...env,
  AI: { toMarkdown: vi.fn() },
  BREBO_SHARED_SECRET: secret,
  MONEYBIRD_ADMINISTRATION_ID: "999",
  MONEYBIRD_ACCESS_TOKEN: "private-provider-token",
  MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED: "enabled",
  MONEYBIRD_DOCUMENT_INTAKE_ENABLED: "enabled",
};

describe("authenticated Moneybird document-recognition routes", () => {
  afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); });

  it("keeps document intake disabled until both explicit flags are enabled", async () => {
    const { body } = await fixture();
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const response = await router.fetch(await signedRequest(path, "POST", body), {
      ...baseEnv, MONEYBIRD_DOCUMENT_INTAKE_ENABLED: "disabled",
    } as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(503);
    expect(((await response.json()) as { error: { code: string } }).error.code).toBe("document_intake_disabled");
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("rejects unsigned uploads before provider access", async () => {
    const { body } = await fixture();
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const response = await router.fetch(new Request("https://example.test" + path, {
      method: "POST", headers: { "Content-Type": "application/json" }, body,
    }), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(401);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("uploads a synthetic PDF once and replays the idempotent result without another Moneybird write", async () => {
    const input = await fixture();
    const reference = "CCDOC-" + input.sourceHash;
    const storedFilename = "cc-" + input.sourceHash.slice(0, 12) + "-" + input.filename;
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json({ id: "987654321", reference, state: "new", attachments: [] }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ id: "55" }))
      .mockResolvedValueOnce(Response.json({
        id: "987654321", reference, state: "new",
        attachments: [{ id: "55", filename: storedFilename, content_type: "application/pdf", size: input.bytes.byteLength }],
      }));
    vi.stubGlobal("fetch", fetchMock);

    const first = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(first.status).toBe(202);
    expect(first.headers.get("Cache-Control")).toBe("no-store, private");
    const firstBody = await first.json() as { document: Record<string, unknown> };
    expect(firstBody.document).toMatchObject({
      provider: "moneybird",
      provider_document_id: "987654321",
      source_sha256: input.sourceHash,
      status: "uploaded_untyped",
      recognition_status: "manual_classification_required",
      duplicate: false,
    });
    expect(fetchMock).toHaveBeenCalledTimes(6);
    const attachInit = fetchMock.mock.calls[4]![1] as RequestInit;
    expect(attachInit.body).toBeInstanceOf(FormData);
    const file = (attachInit.body as FormData).get("file") as File;
    expect(file.name).toBe(storedFilename);
    expect(file.size).toBe(input.bytes.byteLength);

    const replay = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(replay.status).toBe(200);
    expect(await replay.json()).toMatchObject({ idempotent_replay: true, document: { provider_document_id: "987654321" } });
    expect(fetchMock).toHaveBeenCalledTimes(6);

    // Classification may replace the provider reference; replay must not depend
    // on querying that mutable field after ordinary 30-day dispatch cleanup.
    vi.spyOn(Date, "now").mockReturnValue(Date.now() + 31 * 86400 * 1000);
    const later = Math.floor(Date.now() / 1000);
    const commandHash = await sha256Hex("document-recognition:moneybird:" + input.sourceHash);
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(commandHash.slice(0, 2));
    await guard.begin("unrelated-" + crypto.randomUUID(), later + 60, later);
    fetchMock.mockReset();
    fetchMock.mockImplementation(async () => { throw new Error("Provider reference has changed; no new request is allowed"); });
    const retainedReplay = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(retainedReplay.status).toBe(200);
    expect(await retainedReplay.json()).toMatchObject({ idempotent_replay: true, document: { provider_document_id: "987654321" } });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("rejects a PDF payload whose bytes do not match the declared content type", async () => {
    const input = await fixture();
    const body = JSON.stringify({
      filename: "synthetic.png",
      content_type: "image/png",
      content_base64: toBase64(input.bytes),
    });
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const response = await router.fetch(await signedRequest(path, "POST", body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(422);
    expect(((await response.json()) as { error: { code: string } }).error.code).toBe("invalid_document");
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("validates filename compatibility before reserving the source hash", async () => {
    const input = await fixture();
    const wrongBody = JSON.stringify({ filename: "synthetic.png", content_type: "application/pdf", content_base64: toBase64(input.bytes) });
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json({ id: "987654321", reference: "CCDOC-" + input.sourceHash, state: "new", attachments: [] }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ id: "55" }))
      .mockResolvedValueOnce(Response.json({
        id: "987654321", reference: "CCDOC-" + input.sourceHash, state: "new",
        attachments: [{ id: "55", filename: "cc-" + input.sourceHash.slice(0, 12) + "-synthetic-invoice.pdf", content_type: "application/pdf", size: input.bytes.byteLength }],
      }));
    vi.stubGlobal("fetch", fetchMock);
    const rejected = await router.fetch(await signedRequest(path, "POST", wrongBody), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(rejected.status).toBe(422);
    expect(fetchMock).not.toHaveBeenCalled();
    const correctedBody = JSON.stringify({ filename: "synthetic-invoice.pdf", content_type: "application/pdf", content_base64: toBase64(input.bytes) });
    const accepted = await router.fetch(await signedRequest(path, "POST", correctedBody), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(accepted.status).toBe(202);
    expect(fetchMock).toHaveBeenCalledTimes(6);
  });

  it("requires reconciliation after an uncertain provider response and does not retry the write", async () => {
    const input = await fixture();
    const fetchMock = vi.fn().mockResolvedValueOnce(new Response("private-provider-token", { status: 403 }));
    vi.stubGlobal("fetch", fetchMock);
    const first = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(first.status).toBe(502);
    const body = await first.text();
    expect(body).toContain("document_reconciliation_required");
    expect(body).not.toContain("private-provider-token");
    expect(fetchMock).toHaveBeenCalledTimes(1);

    const retry = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(retry.status).toBe(409);
    expect(fetchMock).toHaveBeenCalledTimes(1);

    vi.spyOn(Date, "now").mockReturnValue(Date.now() + 31 * 86400 * 1000);
    const later = Math.floor(Date.now() / 1000);
    const commandHash = await sha256Hex("document-recognition:moneybird:" + input.sourceHash);
    const guard = env.SALES_INVOICE_DISPATCH_GUARD.getByName(commandHash.slice(0, 2));
    await guard.begin("unrelated-" + crypto.randomUUID(), later + 60, later);
    fetchMock.mockClear();
    const retainedRetry = await router.fetch(await signedRequest(path, "POST", input.body), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(retainedRetry.status).toBe(409);
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("returns pending typeless documents as metadata only", async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(Response.json([{
      id: "123", reference: "CCDOC-" + "a".repeat(64), date: "2026-12-19", state: "new",
      created_at: "2026-12-19T10:00:00Z", updated_at: "2026-12-19T10:01:00Z", version: 3,
      attachments: [{ id: "44", filename: "cc-source.pdf", content_type: "application/pdf", size: 345 }],
      events: [{ data: { private: "must-not-be-forwarded" } }],
    }]));
    vi.stubGlobal("fetch", fetchMock);
    const response = await router.fetch(await signedRequest(pendingPath, "GET"), baseEnv as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store, private");
    const body = await response.text();
    expect(body).toContain("provider_document_id");
    expect(body).not.toContain("must-not-be-forwarded");
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it("rejects pending reads when recognition is disabled", async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    const response = await router.fetch(await signedRequest(pendingPath, "GET"), {
      ...baseEnv, MONEYBIRD_DOCUMENT_RECOGNITION_ENABLED: "disabled",
    } as Parameters<typeof router.fetch>[1]);
    expect(response.status).toBe(503);
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
