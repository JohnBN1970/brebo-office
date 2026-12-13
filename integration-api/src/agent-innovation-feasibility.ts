import { z } from "zod";

export const innovationCategories = ["product","material","process","software","sustainability","commercial","cost","safety","other"] as const;
const safeText = (limit: number, min=1) => z.string().min(min).max(limit).refine(t =>
  t.trim()===t && new TextEncoder().encode(t).byteLength<=limit && !/[\u0000-\u001f\u007f]/.test(t));

/** Signed Office server verifies its authenticated administrator, revision and explicit public scope. */
export const innovationFeasibilityRequestSchema = z.object({
  kind: z.literal("innovation_feasibility"),
  category: z.enum(innovationCategories),
  question: safeText(300,10),
  questionSha256: z.string().regex(/^[a-f0-9]{64}$/),
  public_scope_confirmed: z.literal(true),
}).strict();

const criterion = z.object({
  hypothesis: safeText(85),
  counterpoint: safeText(80),
  verification: safeText(95),
}).strict();

// Fixed complete criterion set. No source URL, verified fact, GO or executable tool is part of the contract.
export const innovationFeasibilityResultSchema = z.object({
  criteria: z.object({
    technical: criterion, alternatives_market: criterion, businesscase: criterion,
    regulation: criterion, ip: criterion, subsidy: criterion, environment: criterion,
    partners: criterion, risk: criterion, pilot: criterion,
  }).strict(),
  human_review_required: z.literal(true),
}).strict();
export type InnovationFeasibilityRequest = z.infer<typeof innovationFeasibilityRequestSchema>;
export type InnovationFeasibilityResult = z.infer<typeof innovationFeasibilityResultSchema>;
