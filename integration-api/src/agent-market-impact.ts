import { z } from "zod";

// No Office record IDs, financial values, free-form tasks or action commands.
const shortText = (limit: number) => z.string().min(1).max(limit).refine(
  value => value.trim() !== "" && new TextEncoder().encode(value).length <= limit && !/[\u0000-\u001f\u007f]/.test(value)
);
const hash = z.string().regex(/^[a-f0-9]{64}$/);
const reference = z.string().regex(/^r(?:[1-9]|[12][0-9]|30)$/);
export const marketImpactRequestSchema = z.object({
  kind: z.literal("market_impact"),
  context_share_confirmed: z.literal(true),
  source_sha256: hash,
  context_sha256: hash,
  source: z.object({
    title: shortText(1000),
    classification: z.enum(["proposal","definitive_rule","measurement","forecast","technical","information","uncertain"]),
    summary: shortText(2000),
    consequence: shortText(2000),
  }).strict(),
  context_kind: z.enum(["maintenance","calculation","project"]),
  candidates: z.array(z.object({
    ref: reference,
    kind: z.enum(["element","measure","recipe","line","project","dmjop_asset"]),
    label: shortText(180),
  }).strict()).min(1).max(30),
}).strict().superRefine((request, ctx) => {
  const permitted = {
    maintenance: ["element","measure","dmjop_asset"],
    calculation: ["recipe","line"],
    project: ["project","element"],
  }[request.context_kind];
  if (new Set(request.candidates.map(c => c.ref)).size !== request.candidates.length ||
      request.candidates.some(c => !permitted.includes(c.kind))) {
    ctx.addIssue({code:"custom",message:"Candidate references or context invalid"});
  }
});
export type MarketImpactRequest = z.infer<typeof marketImpactRequestSchema>;

export const marketImpactResultSchema = z.object({
  human_review_required: z.literal(true),
  limitations: shortText(350),
  findings: z.array(z.object({
    ref: reference,
    relevance: z.enum(["possible","uncertain","no_effect_identified"]),
    financial_direction: z.enum(["increase_possible","decrease_possible","unknown","no_effect_identified"]),
    quality: shortText(180),
    lifespan: shortText(180),
    execution: shortText(180),
    reason: shortText(250),
    next_check: shortText(250),
  }).strict()).max(5),
}).strict();
export type MarketImpactResult = z.infer<typeof marketImpactResultSchema>;

// The provider cannot add a new record or return the same candidate twice.
export function validateMarketImpactResult(request: MarketImpactRequest, raw: unknown): MarketImpactResult {
  const result = marketImpactResultSchema.parse(raw);
  const allowed = new Set(request.candidates.map(candidate => candidate.ref));
  const seen = new Set<string>();
  for (const finding of result.findings) {
    if (!allowed.has(finding.ref) || seen.has(finding.ref)) throw new Error("Unbound market impact candidate");
    seen.add(finding.ref);
  }
  return result;
}

// Explicitly exclude source/revision hashes, consent flags, and routing metadata from provider input.
export function marketImpactProviderInput(request: MarketImpactRequest) {
  return {source: request.source, context_kind: request.context_kind, candidates: request.candidates};
}
