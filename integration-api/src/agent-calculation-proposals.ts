import { z } from "zod";

const decimal = z.string().regex(/^(?:0|[1-9][0-9]{0,7})(?:\.[0-9]{1,4})?$/);
const references = z.array(z.string().min(1).max(255)).max(20);
export const calculationProposalSchema = z.object({
  line_id: z.string().regex(/^[A-Za-z0-9_-]{1,60}$/),
  field: z.enum(["quantity", "labor_norm", "unit_price"]),
  proposed_value: decimal.nullable(),
  reason: z.string().min(1).max(2000),
  source_refs: references,
}).strict();
export const recipeProposalSchema = z.object({
  name: z.string().min(1).max(160), reason: z.string().min(1).max(2000), source_refs: references,
  lines: z.array(z.object({
    key: z.string().regex(/^[A-Za-z0-9_-]{1,24}$/), description: z.string().min(1).max(500),
    cost_type: z.enum(["labor", "material", "equipment", "subcontract", "other"]),
    unit: z.string().min(1).max(32), basis: z.enum(["source", "item", "area_m2", "perimeter_m", "line"]),
    parent_line_key: z.string().regex(/^[A-Za-z0-9_-]{1,24}$/).nullable(),
    factor: decimal.nullable(), unit_cost: decimal.nullable(), norm_source: z.string().max(255).nullable(),
  }).strict()).min(1).max(20),
}).strict();
export const agentProposalSchema = z.object({
  text: z.string().max(12000), suggestedTools: z.array(z.string()).max(20),
  calculationProposals: z.array(calculationProposalSchema).max(20),
  recipeProposals: z.array(recipeProposalSchema).max(1),
}).strict();
export type CalculationProposal = z.infer<typeof calculationProposalSchema>;
export type RecipeProposal = z.infer<typeof recipeProposalSchema>;

export function checkedCalculationProposals(value: unknown): CalculationProposal[] {
  const rows = z.array(calculationProposalSchema).max(20).parse(value);
  if (new Set(rows.map(row => `${row.line_id}:${row.field}`)).size !== rows.length) throw new Error("Duplicate calculation proposal.");
  return rows;
}
