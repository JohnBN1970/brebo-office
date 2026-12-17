import { z } from "zod";

// ISO/BCP-47 syntax, not a closed list of six languages. Provider support is
// separately determined; a valid locale is not a promise of translation quality.
export function canonicalLanguage(value: string): string | null {
  if (value.length > 64 || !/^[A-Za-z0-9]+(?:-[A-Za-z0-9]+)*$/.test(value)) return null;
  try {
    const tag = Intl.getCanonicalLocales(value)[0];
    if (!tag || ["und", "mul", "zxx"].includes(tag.split("-")[0] ?? "")) return null;
    return tag;
  } catch { return null; }
}

const language = z.string().refine(value => canonicalLanguage(value) !== null, "Invalid language tag");
const isSafeText = (value: string): boolean => value.isWellFormed() && value.trim().length > 0 &&
  !/[\u0000-\u0008\u000b\u000c\u000e-\u001f\u007f]/.test(value);
const safeText = z.string().min(1).max(4000).refine(isSafeText, "Invalid text");

// Match Office's canonical UTF-8 byte limit for released instructions (16,000)
// and report messages (8,000). Do not enlarge the synthetic preview contract.
export const EMPLOYEE_LANGUAGE_MAX_TEXT_BYTES = 16_000;
const employeeText = z.string().min(1).max(EMPLOYEE_LANGUAGE_MAX_TEXT_BYTES).refine(
  value => isSafeText(value) && new TextEncoder().encode(value).byteLength <= EMPLOYEE_LANGUAGE_MAX_TEXT_BYTES,
  "Invalid or oversized employee text"
);

// Synthetic preview retains its original content limit.
export const languageContentSchema = z.object({
  text: safeText, source_language: language.nullable(), target_language: language,
}).strict();
export const languageRequestSchema = languageContentSchema.extend({
  contract: z.literal("onsite-language-v1"), test_mode: z.literal(true), contains_real_data: z.literal(false),
}).strict();

// Only the separately authorized Office server can use the employee route.
export const employeeLanguageSchema = z.discriminatedUnion("kind", [
  languageContentSchema.extend({text:employeeText,contract:z.literal("onsite-employee-language-v1"),kind:z.literal("text"),processing_consent:z.literal(true)}).strict(),
  z.object({contract:z.literal("onsite-employee-language-v1"),kind:z.literal("speech"),processing_consent:z.literal(true),target_language:language,source_language_hint:language.optional(),audio_base64:z.string().min(60).max(1_280_060)}).strict(),
]);

// The automatic policy is distinct from a per-message user confirmation.
export const automaticEmployeeLanguageSchema = z.discriminatedUnion("kind", [
  languageContentSchema.extend({text:employeeText,contract:z.literal("onsite-employee-language-v1"),kind:z.literal("text"),processing_policy:z.literal("office-automatic-v1")}).strict(),
  z.object({contract:z.literal("onsite-employee-language-v1"),kind:z.literal("speech"),processing_policy:z.literal("office-automatic-v1"),target_language:language,source_language_hint:language.optional(),audio_base64:z.string().min(60).max(1_280_060)}).strict(),
]);

export const languageResultSchema = z.object({
  status: z.enum(["translated", "uncertain", "unsupported"]),
  detected_language: language.nullable(),
  translated_text: safeText.nullable(),
  warning: z.string().max(500).nullable(),
}).strict();

// Response limit matches the Office PHP transport and native read-aloud policy.
export const employeeLanguageResultSchema = languageResultSchema.extend({translated_text:employeeText.nullable()}).strict();

// Optional deployment bindings: absent values must keep employee processing disabled.
export type OnSiteEmployeeLanguageEnv = Env & {
  ONSITE_EMPLOYEE_LANGUAGE_ENABLED?: string;
  ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED?: string;
  ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_ENABLED?: string;
  ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_POLICY_VERIFIED?: string;
};

export type LanguageRequest = z.infer<typeof languageContentSchema>;
export type LanguageResult = z.infer<typeof languageResultSchema>;

// Guard numerical tokens conservatively. This is a review signal, not a guarantee
// that dimensions, specifications, technical vocabulary or safety are correct.
export function numericTokens(text: string): string[] {
  return (text.match(/\p{N}+(?:[.,]\p{N}+)*/gu) ?? []).sort();
}

export function previewLanguage(input: LanguageRequest, result: LanguageResult) {
  const source = input.source_language === null ? null : canonicalLanguage(input.source_language);
  const detected = result.detected_language === null ? null : canonicalLanguage(result.detected_language);
  const target = canonicalLanguage(input.target_language);
  const conflict = source !== null && detected !== null && source !== detected;
  const numbersMatch = result.translated_text !== null &&
    JSON.stringify(numericTokens(input.text)) === JSON.stringify(numericTokens(result.translated_text));
  const usable = result.status === "translated" && detected !== null && !conflict &&
    numbersMatch && result.translated_text !== null;
  return {
    contract: "onsite-language-v1",
    source_text: input.text,
    source_language: source,
    detected_language: detected,
    target_language: target,
    status: usable ? "translated" : result.status === "unsupported" ? "unsupported" : "uncertain",
    translated_text: usable ? result.translated_text : null,
    warning: usable ? result.warning : "Translation requires review; language or technical content could not be verified.",
    human_review_required: true,
    stored: false,
    sent: false,
  } as const;
}
