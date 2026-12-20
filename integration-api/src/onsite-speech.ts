import { z } from "zod";
import { canonicalLanguage, languageContentSchema, previewLanguage, speechNeedsReview, employeeSpeechNeedsReview } from "./onsite-language";
import { ProviderResponseError, ProviderTimeoutError, translateOnSiteText } from "./openai";

// A deliberately narrow test transport: metadata-free PCM WAV, mono, 16 kHz,
// 16 bit, at most 30 seconds. Mobile M4A conversion is a separate acceptance gate.
export const MAX_SPEECH_BODY_BYTES = 1_300_000;
export const speechRequestSchema = z.object({
  contract: z.literal("onsite-speech-v1"),
  test_mode: z.literal(true),
  contains_real_data: z.literal(false),
  target_language: z.string().refine(value => canonicalLanguage(value) !== null),
  audio_base64: z.string().min(60).max(1_280_060),
}).strict();
type SpeechRequest = z.infer<typeof speechRequestSchema>;

export function decodeSpeechWave(encoded: string): Uint8Array<ArrayBuffer> {
  if (encoded.length > 1_280_060 || encoded.length % 4 !== 0 ||
      !/^[A-Za-z0-9+/]+={0,2}$/.test(encoded)) throw new Error("Invalid audio encoding");
  const raw = atob(encoded);
  if (btoa(raw) !== encoded) throw new Error("Noncanonical audio encoding");
  const data = new Uint8Array(raw.length);
  for (let i = 0; i < raw.length; i++) data[i] = raw.charCodeAt(i);
  if (data.length < 6444 || data.length > 960044) throw new Error("Audio duration outside test limit");
  const v = new DataView(data.buffer);
  const bytes = (offset: number, tag: string) => [...tag].every((c,i) => data[offset+i] === c.charCodeAt(0));
  if (!bytes(0,"RIFF") || !bytes(8,"WAVE") || !bytes(12,"fmt ") || !bytes(36,"data") ||
      v.getUint32(4,true) !== data.length-8 || v.getUint32(16,true) !== 16 ||
      v.getUint16(20,true) !== 1 || v.getUint16(22,true) !== 1 ||
      v.getUint32(24,true) !== 16000 || v.getUint32(28,true) !== 32000 ||
      v.getUint16(32,true) !== 2 || v.getUint16(34,true) !== 16 ||
      v.getUint32(40,true) !== data.length-44 || (data.length-44)%2 !== 0) throw new Error("Invalid PCM WAV");
  return data;
}

const providerSchema = z.object({
  text: z.string().max(4000),
  languages: z.array(z.object({code:z.string().max(64)})).max(32).optional(),
});

// Digits alone cannot distinguish "23:35" from "23 35", or "20%" from "20".
// Bind each symbol to its number, including Turkish prefix percentages.
function speechNumberFormats(text: string): string[] {
  return Array.from(text.matchAll(/\\p{N}+(?:[.,]\\p{N}+)*/gu), match => {
    const before = text.slice(0, match.index);
    const after = text.slice(match.index + match[0].length);
    if (/^\\s*:\\s*\\p{N}/u.test(after)) return "clock";
    if (/^\\s*%/u.test(after) || /%$/u.test(before)) return "percent";
    return "";
  });
}

export async function speechPreview(input: Pick<SpeechRequest, "target_language"> & {source_language_hint?: string | undefined; contract?: string}, audio: Uint8Array<ArrayBuffer>, env: Env) {
  const form = new FormData();
  form.set("file", new Blob([audio.buffer], {type:"audio/wav"}), "sample.wav");
  form.set("model", "gpt-transcribe");
  form.set("response_format","json");
  const employee = input.contract === "onsite-employee-language-v1";
  // A preference is a hint, never a forced language or a detection result.
  const preferred = canonicalLanguage(input.source_language_hint ?? "")?.split("-")[0];
  if (employee && preferred && ["nl","pl","uk","cs","ro","tr","en"].includes(preferred)) {
    for (const tag of new Set([preferred,"nl"])) form.append("languages[]",tag);
  }
  // Spelling hints only. Never suggest example measurements or force a language.
  for (const word of ["kozijn", "stelkozijn", "negge", "glaslat", "ościeżnica", "склопакет",
                      "zárubeň", "tâmplărie", "doğrama", "glazing bead"]) {
    form.append("keywords[]", word);
  }
  // Preserve the spoken language and technical quantities; a profile preference is not evidence of the recording language.
  form.set("prompt", "Transcribe verbatim in the language actually spoken, including language switches. Preserve spoken numbers, dimensions, units and construction terminology. Window frame vocabulary where audible: kozijn, rama okienna, віконна рама, okenní rám, tocul ferestrei, pencere kasası. Write unambiguous measurements in digits without thousands separators. Write clearly spoken clock times as HH:MM and percentages with the % symbol. Keep unclear quantities in words. Use the original script, including Ukrainian Cyrillic when spoken. Do not translate, correct measurements, or invent missing words.");
  const controller = new AbortController();
  const configured = Number(env.OPENAI_TIMEOUT_MS);
  const timeout = setTimeout(()=>controller.abort(), Number.isFinite(configured)&&configured>0 ? Math.min(configured,60000):30000);
  let candidate: unknown;
  try {
    const response = await fetch("https://api.openai.com/v1/audio/transcriptions", {
      method:"POST", headers:{Authorization:`Bearer ${env.OPENAI_API_KEY}`}, body:form, signal:controller.signal,
    });
    if(!response.ok) throw new ProviderResponseError("Audio provider rejected request.");
    candidate=await response.json();
  } catch (error) {
    if(controller.signal.aborted) throw new ProviderTimeoutError("Audio provider timed out.");
    throw error;
  } finally {clearTimeout(timeout);}
  const parsed=providerSchema.safeParse(candidate);
  if(!parsed.success) throw new ProviderResponseError("Invalid transcription response.");
  const text=parsed.data.text;
  const detected=[...new Set((parsed.data.languages??[]).map(x=>canonicalLanguage(x.code)).filter((x):x is string=>x!==null))];
  const translation=languageContentSchema.safeParse({
    text,
    source_language:detected.length===1?detected[0]:null,target_language:input.target_language,
  });
  // Explicit empty/multiple/invalid audio language results remain uncertain.
  // Some providers return only text; in that case ask the existing text
  // translator to identify its language, preserving the original transcript.
  let result: ReturnType<typeof previewLanguage> | null = null;
  const needsReview = employee ? employeeSpeechNeedsReview : speechNeedsReview;
  const hold = employee && needsReview(text);
  if (!hold && translation.success && (detected.length===1 || parsed.data.languages===undefined)) {
    try {
      const independentInput = {
        ...translation.data,
        source_language: null
      };
      const independentResult = await translateOnSiteText(independentInput,env,false,true);
      // Compare English grouped millimetres only after independent detection.
      // Keep the original transcript for display. Never strip decimal commas
      // from Dutch speech, codes, unlabelled numbers or the translated text.
      const english = independentResult.detected_language?.split("-")[0] === "en";
      const comparison = english && input.target_language.split("-")[0] === "nl"
        ? text.replace(/(?<![\p{L}\p{N}.,])([1-9]\d{0,2}),(\d{3})(?=\s*(?:mm|millimet(?:er|re)s?)\b)/giu, "$1$2")
        : text;
      const checked = previewLanguage({...translation.data, text:comparison}, independentResult);
      result = checked.status === "translated" &&
        (needsReview(text) || needsReview(checked.translated_text ?? "") ||
          JSON.stringify(speechNumberFormats(comparison)) !== JSON.stringify(speechNumberFormats(checked.translated_text ?? "")))
        ? {...checked, status:"uncertain", translated_text:null, warning:"Check spoken dimensions and terminology against the recording."}
        : checked;
      if (parsed.data.languages===undefined && result.detected_language!==null)
        detected.push(result.detected_language);
    } catch (error) {
      // A failed second provider call must not discard a valid transcript.
      if (!(error instanceof ProviderResponseError) && !(error instanceof ProviderTimeoutError) && !(error instanceof TypeError)) throw error;
    }
  }
  return {contract:"onsite-speech-v1",source_text:translation.success?text:null,detected_languages:detected,
    target_language:canonicalLanguage(input.target_language),status:result?.status??"uncertain",
    translated_text:result?.translated_text??null,
    warning:hold ? "Check spoken measurements against the recording." : result?.warning??(result?null:"Speech or source language requires manual review."),
    human_review_required:true,stored:false,sent:false};
}
