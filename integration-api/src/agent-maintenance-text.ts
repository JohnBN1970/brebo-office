import { z } from "zod";
export const maintenanceTextRequestSchema = z.object({
  kind: z.literal("maintenance_text"),
  actorId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  buildingId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  revision: z.number().int().nonnegative().max(Number.MAX_SAFE_INTEGER),
  chapter: z.enum(["intro","technical","defects","planning","financial","conclusion"]),
  contextSha256: z.string().regex(/^[a-f0-9]{64}$/),
  textSha256: z.string().regex(/^[a-f0-9]{64}$/),
  text: z.string().min(1).max(6000).refine(t => t.trim() !== "" && [...t].length <= 3000 && !/[\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F]/.test(t)),
}).strict();
export type MaintenanceTextRequest=z.infer<typeof maintenanceTextRequestSchema>;
export const maintenanceTextResultSchema=z.object({
  text:z.string().min(1).max(6000).refine(t=>t.trim()!==""&&[...t].length<=3000),
  human_review_required:z.literal(true),
}).strict();
export type MaintenanceTextResult=z.infer<typeof maintenanceTextResultSchema>;
