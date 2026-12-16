import { z } from "zod";

export const mailReadIntents = ["new_enquiry","quote_request","quote_acceptance","direct_order","project_correspondence","invoice","inspection_request","other"] as const;
const hash = z.string().regex(/^[a-f0-9]{64}$/);
const identity = z.string().regex(/^[1-9][0-9]{0,18}$/);
const safeText = (limit: number) => z.string().min(1).max(limit).refine(t => t.trim() !== "" && !/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/.test(t));

/** Signed Office server is responsible for current mailbox ACL and explicit business-source confirmation. */
export const mailReadRequestSchema = z.object({
  kind: z.literal("mail_read"),
  actorId: identity,
  messageId: identity,
  sourceSha256: hash,
  attachmentSha256: hash.nullable(),
  sourceTruncated: z.boolean(),
  business_review_confirmed: z.literal(true),
  sourceText: safeText(12000).refine(t => new TextEncoder().encode(t).byteLength <= 12000),
}).strict();

export const mailReadResultSchema = z.object({
  intent: z.enum(mailReadIntents),
  summary: safeText(1000),
  evidence: safeText(400).nullable(),
  confidence: z.number().min(0).max(1),
  human_review_required: z.literal(true),
}).strict();
export type MailReadRequest = z.infer<typeof mailReadRequestSchema>;
export type MailReadResult = z.infer<typeof mailReadResultSchema>;

// Additive provider result: preserve the existing signed request and five-field observation.
export const invoiceFieldNames = ["supplier","invoice_number","invoice_date","amount_ex_vat","vat_amount","amount_inc_vat","iban"] as const;
const invoiceField = z.object({value:safeText(120),evidence:safeText(220)}).strict().nullable();
export const invoiceFieldsSchema = z.object({supplier:invoiceField,invoice_number:invoiceField,invoice_date:invoiceField,amount_ex_vat:invoiceField,vat_amount:invoiceField,amount_inc_vat:invoiceField,iban:invoiceField}).strict();
export const mailReadProviderSchema = mailReadResultSchema.extend({invoiceFields:invoiceFieldsSchema});
export type MailReadProviderResult = z.infer<typeof mailReadProviderSchema>;
