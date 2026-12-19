import { afterEach, describe, expect, it, vi } from "vitest";
import { sha256Hex } from "../src/crypto";
import { MoneybirdDocumentRecognitionProvider } from "../src/moneybird-document-recognition";

const env = { MONEYBIRD_ADMINISTRATION_ID: "999", MONEYBIRD_ACCESS_TOKEN: "private-token" } as Env;

async function pdfInput() {
  const bytes = new TextEncoder().encode("%PDF-1.4\nBREBO-SYNTHETIC-DOCUMENT\n");
  const source_sha256 = await sha256Hex(new TextDecoder().decode(bytes));
  return { source_sha256, filename: "synthetic-invoice.pdf", content_type: "application/pdf" as const, bytes };
}

describe("Moneybird document-recognition adapter", () => {
  afterEach(() => vi.unstubAllGlobals());

  it("creates a typeless document, attaches the immutable source and verifies the attachment", async () => {
    const input = await pdfInput();
    const reference = "CCDOC-" + input.source_sha256;
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json({ id: "123", reference, state: "new", attachments: [] }, { status: 201 }))
      .mockResolvedValueOnce(Response.json({ id: "44" }))
      .mockResolvedValueOnce(Response.json({
        id: "123", reference, date: "2026-12-19", state: "new",
        attachments: [{ id: "44", filename: `cc-${input.source_sha256.slice(0, 12)}-synthetic-invoice.pdf`, content_type: "application/pdf", size: input.bytes.byteLength }],
      }));
    vi.stubGlobal("fetch", fetchMock);

    const result = await new MoneybirdDocumentRecognitionProvider(env).submit(input);
    expect(result).toMatchObject({
      provider: "moneybird",
      provider_document_id: "123",
      source_sha256: input.source_sha256,
      status: "uploaded_untyped",
      recognition_status: "manual_classification_required",
      duplicate: false,
      attachments: [{ content_type: "application/pdf", size: input.bytes.byteLength }],
    });
    expect(fetchMock).toHaveBeenCalledTimes(6);
    expect(String(fetchMock.mock.calls[0]![0])).toContain("/documents/typeless_documents.json?filter=");
    expect(String(fetchMock.mock.calls[0]![0])).toContain("reference%3ACCDOC-");
    expect(String(fetchMock.mock.calls[0]![0])).not.toContain("period%3A");
    expect(String(fetchMock.mock.calls[1]![0])).toBe("https://moneybird.com/api/v2/999/documents/typeless_documents.json");
    expect(JSON.parse(String((fetchMock.mock.calls[1]![1] as RequestInit).body))).toEqual({ typeless_document: { reference } });
    const attachCall = fetchMock.mock.calls[2]![1] as RequestInit;
    expect(attachCall.method).toBe("POST");
    expect(attachCall.body).toBeInstanceOf(FormData);
    const form = attachCall.body as FormData;
    const file = form.get("file") as File;
    expect(file.type).toBe("application/pdf");
    expect(file.size).toBe(input.bytes.byteLength);
    expect(file.name).toBe(`cc-${input.source_sha256.slice(0, 12)}-synthetic-invoice.pdf`);
    for (const [, init] of fetchMock.mock.calls) {
      const headers = (init as RequestInit).headers as Record<string, string>;
      expect(headers.Authorization).toBe("Bearer private-token");
    }
  });

  it("deduplicates a previously uploaded source by its immutable hash reference", async () => {
    const input = await pdfInput();
    const reference = "CCDOC-" + input.source_sha256;
    const fetchMock = vi.fn().mockResolvedValueOnce(Response.json([{
      id: "123", reference, state: "new",
      attachments: [{ id: "44", filename: "existing.pdf", content_type: "application/pdf", size: input.bytes.byteLength }],
    }]));
    vi.stubGlobal("fetch", fetchMock);
    const result = await new MoneybirdDocumentRecognitionProvider(env).submit(input);
    expect(result.duplicate).toBe(true);
    expect(result.provider_document_id).toBe("123");
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it("blocks a duplicate when the original source has already been classified", async () => {
    const input = await pdfInput();
    const reference = "CCDOC-" + input.source_sha256;
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json([]))
      .mockResolvedValueOnce(Response.json([{
        id: "456", reference, state: "open",
        attachments: [{ id: "78", filename: "classified-invoice.pdf", content_type: "application/pdf", size: input.bytes.byteLength }],
      }]))
      .mockResolvedValueOnce(Response.json([]));
    vi.stubGlobal("fetch", fetchMock);
    await expect(new MoneybirdDocumentRecognitionProvider(env).submit(input))
      .rejects.toThrow(/already exists as a classified Moneybird document/);
    expect(fetchMock).toHaveBeenCalledTimes(3);
    expect(fetchMock.mock.calls.every(([, init]) => (init as RequestInit | undefined)?.method !== "POST")).toBe(true);
  });

  it("recovers a typeless document that was created before an attachment retry", async () => {
    const input = await pdfInput();
    const reference = "CCDOC-" + input.source_sha256;
    const fetchMock = vi.fn()
      .mockResolvedValueOnce(Response.json([{ id: "123", reference, state: "new", attachments: [] }]))
      .mockResolvedValueOnce(Response.json({ id: "44" }))
      .mockResolvedValueOnce(Response.json({
        id: "123", reference, state: "new",
        attachments: [{ id: "44", filename: `cc-${input.source_sha256.slice(0, 12)}-synthetic-invoice.pdf`, content_type: "application/pdf", size: input.bytes.byteLength }],
      }));
    vi.stubGlobal("fetch", fetchMock);
    const result = await new MoneybirdDocumentRecognitionProvider(env).submit(input);
    expect(result.duplicate).toBe(true);
    expect(fetchMock).toHaveBeenCalledTimes(3);
  });

  it("rejects a conflicting existing document instead of adding a second attachment", async () => {
    const input = await pdfInput();
    const reference = "CCDOC-" + input.source_sha256;
    const fetchMock = vi.fn().mockResolvedValueOnce(Response.json([{
      id: "123", reference, state: "new",
      attachments: [{ id: "44", filename: "different.pdf", content_type: "application/pdf", size: input.bytes.byteLength + 1 }],
    }]));
    vi.stubGlobal("fetch", fetchMock);
    await expect(new MoneybirdDocumentRecognitionProvider(env).submit(input)).rejects.toThrow();
    expect(fetchMock).toHaveBeenCalledTimes(1);
  });

  it("rejects mismatched source hashes and document signatures before provider access", async () => {
    const input = await pdfInput();
    const fetchMock = vi.fn();
    vi.stubGlobal("fetch", fetchMock);
    await expect(new MoneybirdDocumentRecognitionProvider(env).submit({ ...input, source_sha256: "0".repeat(64) })).rejects.toThrow();
    await expect(new MoneybirdDocumentRecognitionProvider(env).submit({
      ...input, content_type: "image/png", filename: "wrong.png",
    })).rejects.toThrow();
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it("fails explicitly instead of silently truncating more than 1,000 pending documents", async () => {
    const page = Array.from({ length: 100 }, (_, index) => ({
      id: String(index + 1), reference: null, date: null, state: "new", attachments: [],
    }));
    const fetchMock = vi.fn().mockImplementation(async () => Response.json(page));
    vi.stubGlobal("fetch", fetchMock);
    await expect(new MoneybirdDocumentRecognitionProvider(env).listPending())
      .rejects.toThrow(/exceeds the 1,000-document safety limit/);
    expect(fetchMock).toHaveBeenCalledTimes(10);
  });

  it("lists only safe metadata for pending typeless documents", async () => {
    const fetchMock = vi.fn().mockResolvedValueOnce(Response.json([{
      id: "123", reference: "CCDOC-" + "a".repeat(64), date: "2026-12-19", state: "new",
      created_at: "2026-12-19T10:00:00Z", updated_at: "2026-12-19T10:01:00Z", version: 3,
      attachments: [{ id: "44", filename: "cc-source.pdf", content_type: "application/pdf", size: 345 }],
      events: [{ data: { private: "must-not-be-forwarded" } }],
    }]));
    vi.stubGlobal("fetch", fetchMock);
    const result = await new MoneybirdDocumentRecognitionProvider(env).listPending();
    expect(String(fetchMock.mock.calls[0]![0])).toContain("state%3Anew");
    expect(String(fetchMock.mock.calls[0]![0])).not.toContain("period%3A");
    expect(result).toEqual([{
      provider: "moneybird", provider_document_id: "123", reference: "CCDOC-" + "a".repeat(64),
      document_date: "2026-12-19", state: "new", created_at: "2026-12-19T10:00:00Z",
      updated_at: "2026-12-19T10:01:00Z", version: 3,
      attachments: [{ filename: "cc-source.pdf", content_type: "application/pdf", size: 345 }],
    }]);
    expect(JSON.stringify(result)).not.toContain("must-not-be-forwarded");
  });
});
