import { z } from "zod";

/** Signed Office server chooses the authorized building/document; no browser URL or path. */
export const maintenancePhotoRequestSchema = z.object({
  kind: z.literal("maintenance_photo"),
  actorId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  buildingId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  photoId: z.string().regex(/^[1-9][0-9]{0,18}$/),
  revision: z.number().int().nonnegative().max(Number.MAX_SAFE_INTEGER),
  originalSha256: z.string().regex(/^[a-f0-9]{64}$/),
  imageBase64: z.string().min(8).max(24000).refine(value => {
    try {
      const decoded = atob(value);
      return btoa(decoded) === value && decoded.length >= 4 &&
        decoded.charCodeAt(0) === 255 && decoded.charCodeAt(1) === 216 &&
        decoded.charCodeAt(decoded.length - 2) === 255 && decoded.charCodeAt(decoded.length - 1) === 217;
    } catch { return false; }
  }),
  task: z.string().trim().min(1).max(1200),
}).strict();
export type MaintenancePhotoRequest = z.infer<typeof maintenancePhotoRequestSchema>;

/** No score, measured quantities, costs or definitive planning may be manufactured from a photo. */
export const maintenancePhotoObservationSchema = z.object({
  summary: z.string().trim().min(1).max(1200),
  observations: z.array(z.object({
    building_part: z.string().trim().min(1).max(180),
    visible_evidence: z.string().trim().min(1).max(500),
    possible_defect: z.string().max(400).nullable(),
    suggested_follow_up: z.string().max(400).nullable(),
  }).strict()).max(8),
  limitations: z.array(z.string().trim().min(1).max(400)).max(8),
  human_review_required: z.literal(true),
}).strict();
export type MaintenancePhotoObservation = z.infer<typeof maintenancePhotoObservationSchema>;
