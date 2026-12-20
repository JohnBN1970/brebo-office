export type DocumentRecognitionProviderId = "moneybird" | "brebo";

export interface DocumentRecognitionAttachment {
  filename: string;
  content_type: string;
  size: number;
}

export interface DocumentRecognitionSubmission {
  source_sha256: string;
  filename: string;
  content_type: "application/pdf" | "image/jpeg" | "image/png";
  bytes: Uint8Array<ArrayBuffer>;
}

export interface DocumentRecognitionSubmissionResult {
  provider: DocumentRecognitionProviderId;
  provider_document_id: string;
  provider_administration_id: string;
  provider_attachment_id: string;
  source_sha256: string;
  status: "uploaded_untyped";
  recognition_status: "manual_classification_required";
  duplicate: boolean;
  attachments: DocumentRecognitionAttachment[];
}

export interface DocumentRecognitionPendingDocument {
  provider: DocumentRecognitionProviderId;
  provider_document_id: string;
  reference: string | null;
  document_date: string | null;
  state: string;
  created_at: string | null;
  updated_at: string | null;
  version: string | number | null;
  attachments: DocumentRecognitionAttachment[];
}

/**
 * Recognition is deliberately separate from accounting. Implementations may
 * ingest and retrieve documents, but may not post journal entries or payments.
 */
export interface DocumentRecognitionProvider {
  readonly provider: DocumentRecognitionProviderId;
  submit(input: DocumentRecognitionSubmission): Promise<DocumentRecognitionSubmissionResult>;
  listPending(): Promise<DocumentRecognitionPendingDocument[]>;
}
