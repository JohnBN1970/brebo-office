import type {
  DocumentRecognitionPendingDocument,
  DocumentRecognitionProvider,
  DocumentRecognitionSubmission,
  DocumentRecognitionSubmissionResult,
} from "./document-recognition";
import { moneybirdFetch, MoneybirdResponseError } from "./moneybird";

type MoneybirdDocumentEnv = Pick<Env, "MONEYBIRD_ADMINISTRATION_ID" | "MONEYBIRD_ACCESS_TOKEN">;

interface MoneybirdAttachment {
  id: string;
  filename: string;
  content_type: string;
  size: number;
}

interface MoneybirdTypelessDocument {
  id: string;
  reference: string | null;
  date: string | null;
  state: string;
  created_at: string | null;
  updated_at: string | null;
  version: string | number | null;
  attachments: MoneybirdAttachment[];
}

const MAX_DOCUMENT_BYTES = 10 * 1024 * 1024;

export class MoneybirdDocumentRecognitionProvider implements DocumentRecognitionProvider {
  readonly provider = "moneybird" as const;
  private readonly base: string;

  constructor(private readonly env: MoneybirdDocumentEnv) {
    if (!/^\d+$/.test(env.MONEYBIRD_ADMINISTRATION_ID) || !env.MONEYBIRD_ACCESS_TOKEN.trim()) {
      throw new MoneybirdResponseError(503, "Moneybird document provider is not configured.");
    }
    this.base = `https://moneybird.com/api/v2/${encodeURIComponent(env.MONEYBIRD_ADMINISTRATION_ID)}`;
  }

  async submit(input: DocumentRecognitionSubmission): Promise<DocumentRecognitionSubmissionResult> {
    await this.validateInput(input);
    const reference = `CCDOC-${input.source_sha256}`;
    const existing = await this.findByReference(reference);
    let document: MoneybirdTypelessDocument;
    let duplicate = false;

    if (existing) {
      document = existing;
      const matchingAttachment = document.attachments.find(attachment =>
        attachment.size === input.bytes.byteLength && attachment.content_type === input.content_type
      );
      if (matchingAttachment && document.attachments.length === 1) {
        return this.result(document, input.source_sha256, true);
      }
      if (document.attachments.length > 0) {
        throw new MoneybirdResponseError(409, "Existing Moneybird document has a different attachment.");
      }
      duplicate = true;
    } else {
      const created = await moneybirdFetch(`${this.base}/documents/typeless_documents.json`, this.env, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ typeless_document: { reference } }),
        signal: AbortSignal.timeout(10000),
      });
      const raw: unknown = await created.json();
      document = this.parseDocument(raw);
      if (document.reference !== reference || document.state !== "new") {
        throw new MoneybirdResponseError(502, "Moneybird did not create the expected typeless document.");
      }
    }

    const extension = input.content_type === "application/pdf" ? "pdf" : input.content_type === "image/jpeg" ? "jpg" : "png";
    const originalName = input.filename.replace(/[^A-Za-z0-9._ -]/g, "_").replace(/^\.+/, "").slice(0, 100);
    const filename = `cc-${input.source_sha256.slice(0, 12)}-${originalName || `document.${extension}`}`;
    const fileBuffer = input.bytes.buffer.slice(
      input.bytes.byteOffset,
      input.bytes.byteOffset + input.bytes.byteLength,
    ) as ArrayBuffer;
    const form = new FormData();
    form.set("file", new Blob([fileBuffer], { type: input.content_type }), filename);
    await moneybirdFetch(`${this.base}/documents/typeless_documents/${encodeURIComponent(document.id)}/attachments.json`, this.env, {
      method: "POST",
      body: form,
      signal: AbortSignal.timeout(15000),
    });

    const confirmed = await this.getDocument(document.id);
    const attached = confirmed.id === document.id && confirmed.attachments.length === 1 && confirmed.attachments.some(attachment =>
      attachment.filename === filename &&
      attachment.content_type === input.content_type &&
      attachment.size === input.bytes.byteLength
    );
    if (!attached) {
      throw new MoneybirdResponseError(502, "Moneybird attachment could not be verified.");
    }
    return this.result(confirmed, input.source_sha256, duplicate);
  }

  async listPending(): Promise<DocumentRecognitionPendingDocument[]> {
    const documents: MoneybirdTypelessDocument[] = [];
    for (let page = 1; page <= 10; page++) {
      const filter = "state:new";
      const url = `${this.base}/documents/typeless_documents.json?filter=${encodeURIComponent(filter)}&per_page=100&page=${page}`;
      const response = await moneybirdFetch(url, this.env, { method: "GET", signal: AbortSignal.timeout(10000) });
      const raw: unknown = await response.json();
      if (!Array.isArray(raw)) throw new MoneybirdResponseError(502, "Invalid Moneybird typeless document response.");
      const rows = raw.map(value => this.parseDocument(value));
      documents.push(...rows);
      if (rows.length < 100) break;
      if (page === 10) {
        throw new MoneybirdResponseError(502, "Pending Moneybird document list exceeds the 1,000-document safety limit; reconciliation is incomplete.");
      }
    }
    return documents.map(document => ({
      provider: this.provider,
      provider_document_id: document.id,
      reference: document.reference,
      document_date: document.date,
      state: document.state,
      created_at: document.created_at,
      updated_at: document.updated_at,
      version: document.version,
      attachments: document.attachments.map(({ filename, content_type, size }) => ({ filename, content_type, size })),
    }));
  }

  private async findByReference(reference: string): Promise<MoneybirdTypelessDocument | null> {
    const filter = `reference:${reference}`;
    const url = `${this.base}/documents/typeless_documents.json?filter=${encodeURIComponent(filter)}&per_page=100&page=1`;
    const response = await moneybirdFetch(url, this.env, { method: "GET", signal: AbortSignal.timeout(10000) });
    const raw: unknown = await response.json();
    if (!Array.isArray(raw)) throw new MoneybirdResponseError(502, "Invalid Moneybird typeless document response.");
    const matches = raw.map(value => this.parseDocument(value)).filter(document => document.reference === reference);
    if (matches.length > 1) throw new MoneybirdResponseError(409, "Multiple Moneybird documents use the same source reference.");
    if (matches[0]) return matches[0];

    // Classification moves a document out of the typeless collection. Search
    // the two supported incoming-document collections by the original source
    // reference as a reconciliation fallback. References are mutable; the route's
    // retained source receipt provides deduplication for guarded uploads.
    const classified: MoneybirdTypelessDocument[] = [];
    for (const collection of ["purchase_invoices", "receipts"] as const) {
      const typedUrl = `${this.base}/documents/${collection}.json?filter=${encodeURIComponent(`reference:${reference}`)}&per_page=100&page=1`;
      const typedResponse = await moneybirdFetch(typedUrl, this.env, { method: "GET", signal: AbortSignal.timeout(10000) });
      const typedRaw: unknown = await typedResponse.json();
      if (!Array.isArray(typedRaw)) throw new MoneybirdResponseError(502, "Invalid Moneybird classified document response.");
      classified.push(...typedRaw.map(value => this.parseDocument(value)).filter(document => document.reference === reference));
    }
    if (classified.length > 1) throw new MoneybirdResponseError(409, "Multiple classified Moneybird documents use the same source reference.");
    if (classified[0]) {
      throw new MoneybirdResponseError(409, "Source already exists as a classified Moneybird document; no duplicate was created.");
    }
    return null;
  }

  private async getDocument(id: string): Promise<MoneybirdTypelessDocument> {
    const response = await moneybirdFetch(`${this.base}/documents/typeless_documents/${encodeURIComponent(id)}.json`, this.env, {
      method: "GET",
      signal: AbortSignal.timeout(10000),
    });
    return this.parseDocument(await response.json());
  }

  private parseDocument(value: unknown): MoneybirdTypelessDocument {
    if (!value || typeof value !== "object" || Array.isArray(value)) {
      throw new MoneybirdResponseError(502, "Invalid Moneybird typeless document response.");
    }
    const row = value as Record<string, unknown>;
    if (typeof row.id !== "string" && typeof row.id !== "number") {
      throw new MoneybirdResponseError(502, "Invalid Moneybird typeless document response.");
    }
    const id = String(row.id);
    if (!/^\d+$/.test(id)) throw new MoneybirdResponseError(502, "Invalid Moneybird typeless document response.");
    const attachmentsRaw = Array.isArray(row.attachments) ? row.attachments : [];
    const attachments: MoneybirdAttachment[] = attachmentsRaw.map(candidate => {
      if (!candidate || typeof candidate !== "object" || Array.isArray(candidate)) {
        throw new MoneybirdResponseError(502, "Invalid Moneybird attachment response.");
      }
      const attachment = candidate as Record<string, unknown>;
      const attachmentId = String(attachment.id ?? "");
      const filename = typeof attachment.filename === "string" ? attachment.filename : "";
      const contentType = typeof attachment.content_type === "string" ? attachment.content_type : "";
      const size = Number(attachment.size);
      if (!/^\d+$/.test(attachmentId) || !filename || !contentType
        || !Number.isSafeInteger(size) || size < 0 || size > MAX_DOCUMENT_BYTES) {
        throw new MoneybirdResponseError(502, "Invalid Moneybird attachment response.");
      }
      return { id: attachmentId, filename, content_type: contentType, size };
    });
    return {
      id,
      reference: typeof row.reference === "string" ? row.reference : null,
      date: typeof row.date === "string" ? row.date : null,
      state: typeof row.state === "string" ? row.state : "unknown",
      created_at: typeof row.created_at === "string" ? row.created_at : null,
      updated_at: typeof row.updated_at === "string" ? row.updated_at : null,
      version: typeof row.version === "string" || typeof row.version === "number" ? row.version : null,
      attachments,
    };
  }

  private async validateInput(input: DocumentRecognitionSubmission): Promise<void> {
    if (!/^[a-f0-9]{64}$/.test(input.source_sha256) || input.bytes.byteLength < 8 || input.bytes.byteLength > MAX_DOCUMENT_BYTES
      || typeof input.filename !== "string" || input.filename.length < 1 || input.filename.length > 180
      || /[\/\\\u0000-\u001f]/.test(input.filename)) {
      throw new MoneybirdResponseError(422, "Invalid document source.");
    }
    if (!["application/pdf", "image/jpeg", "image/png"].includes(input.content_type)) {
      throw new MoneybirdResponseError(422, "Unsupported document content type.");
    }
    const extension = input.filename.split(".").pop()?.toLowerCase();
    const expectedExtension = input.content_type === "application/pdf" ? ["pdf"] : input.content_type === "image/jpeg" ? ["jpg", "jpeg"] : ["png"];
    if (!extension || !expectedExtension.includes(extension)) throw new MoneybirdResponseError(422, "Document filename does not match its content type.");
    const bytes = input.bytes;
    const isPdf = input.content_type === "application/pdf" && new TextDecoder().decode(bytes.slice(0, 5)) === "%PDF-";
    const isJpeg = input.content_type === "image/jpeg" && bytes[0] === 0xff && bytes[1] === 0xd8 && bytes[2] === 0xff;
    const isPng = input.content_type === "image/png" && bytes[0] === 0x89 && bytes[1] === 0x50 && bytes[2] === 0x4e && bytes[3] === 0x47
      && bytes[4] === 0x0d && bytes[5] === 0x0a && bytes[6] === 0x1a && bytes[7] === 0x0a;
    if (!isPdf && !isJpeg && !isPng) throw new MoneybirdResponseError(422, "Document content does not match its declared type.");
    const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", bytes));
    const actualHash = Array.from(digest, byte => byte.toString(16).padStart(2, "0")).join("");
    if (actualHash !== input.source_sha256) throw new MoneybirdResponseError(422, "Document source hash does not match its content.");
  }

  private result(document: MoneybirdTypelessDocument, sourceSha256: string, duplicate: boolean): DocumentRecognitionSubmissionResult {
    return {
      provider: this.provider,
      provider_document_id: document.id,
      provider_administration_id: this.env.MONEYBIRD_ADMINISTRATION_ID,
      provider_attachment_id: document.attachments[0]!.id,
      source_sha256: sourceSha256,
      status: "uploaded_untyped",
      recognition_status: "manual_classification_required",
      duplicate,
      attachments: document.attachments.map(({ filename, content_type, size }) => ({ filename, content_type, size })),
    };
  }
}
