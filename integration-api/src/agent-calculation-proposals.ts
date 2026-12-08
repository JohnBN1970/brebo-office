import { z } from "zod";

export const calculationProposalSchema = z.object({
  line_id: z.string().regex(/^[a-zA-Z0-9_-]{1,60}$/),
  field: z.enum(["quantity", "labor_norm", "unit_price"]),
  proposed_value: z.string().regex(
    /^[0-9]{1,8}(?:\.[0-9]{1,4})?$/
  ),
  reason: z.string().trim().min(1).max(2000),
  source: z.string().trim().min(1).max(1000),
}).strict().refine(
  value => value.field !== "quantity" ||
    (/^[0-9]{1,6}(?:\.[0-9]{1,4})?$/.test(
      value.proposed_value
    ) && Number(value.proposed_value) > 0),
  "Invalid quantity"
);

export const calculationProposalsSchema =
  z.array(calculationProposalSchema).max(20).refine(
    proposals => new Set(
      proposals.map(p => p.line_id + ":" + p.field)
    ).size === proposals.length,
    "Duplicate calculation proposal"
  );
