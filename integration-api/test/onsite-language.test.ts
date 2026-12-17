import { describe, expect, it } from "vitest";
import { canonicalLanguage, languageRequestSchema, employeeLanguageSchema, employeeLanguageResultSchema, languageResultSchema, previewLanguage } from "../src/onsite-language";

const request = (overrides = {}) => languageRequestSchema.parse({
  contract: "onsite-language-v1", test_mode: true, contains_real_data: false,
  source_language: null, target_language: "uk-UA",
  text: "Controleer woning 24 en maat 1200 mm.", ...overrides
});
const result = (overrides = {}) => languageResultSchema.parse({
  status: "translated", detected_language: "nl", translated_text: "Перевірте квартиру 24 та розмір 1200 мм.",
  warning: null, ...overrides
});

describe("OnSite language preview", () => {
  it("uses open language tags instead of a fixed employee language list", () => {
    for (const tag of ["ar", "uk-UA", "zh-Hant", "sr-Latn", "sw", "fa", "hi", "nl"]) {
      expect(canonicalLanguage(tag)).not.toBeNull();
      expect(request({ target_language: tag }).target_language).toBe(tag);
    }
    expect(canonicalLanguage("EN-us")).toBe("en-US");
    for (const tag of ["", "und", "not a language", "x-private", "en<script>"]) expect(canonicalLanguage(tag)).toBeNull();
  });
  it("rejects real data, blank text, unexpected fields and oversized requests", () => {
    for (const invalid of [{ test_mode: false }, { contains_real_data: true }, { text: " " },
      { text: "a".repeat(4001) }, { text: "bad\u0000" }, { actorId: "123" }]) {
      expect(() => request(invalid)).toThrow();
    }
  });
  it("preserves source and requires review without sending or storing", () => {
    const preview = previewLanguage(request(), result());
    expect(preview).toMatchObject({
      source_text: "Controleer woning 24 en maat 1200 mm.",
      detected_language: "nl", target_language: "uk-UA", status: "translated",
      human_review_required: true, stored: false, sent: false
    });
  });
  it("blocks changed measurements, unknown source, source conflict and uncertain translation", () => {
    expect(previewLanguage(request(), result({ translated_text: "Перевірте квартиру 24, 1500 мм." })).translated_text).toBeNull();
    expect(previewLanguage(request(), result({ detected_language: null })).status).toBe("uncertain");
    expect(previewLanguage(request({ source_language: "pl" }), result()).status).toBe("uncertain");
    expect(previewLanguage(request(), result({ status: "uncertain" })).translated_text).toBeNull();
    expect(previewLanguage(request(), result({ status: "unsupported", translated_text: null })).status).toBe("unsupported");
  });
  it("rejects provider output outside the result contract", () => {
    expect(() => result({ status: "approved" })).toThrow();
    expect(() => result({ detected_language: "und" })).toThrow();
    expect(() => result({ action: "send" })).toThrow();
  });
});


describe("Employee language contract",()=>{
  it("accepts the full canonical UTF-8 Office instruction and report limits without widening synthetic previews",()=>{
    const base={contract:"onsite-employee-language-v1",kind:"text",processing_consent:true,
      source_language:"pl",target_language:"nl"};
    for (const text of ["x".repeat(8000),"x".repeat(16000),"ą".repeat(8000),"🧰".repeat(4000)]) {
      const parsed=employeeLanguageSchema.safeParse({...base,text});
      expect(parsed.success).toBe(true);
      if(parsed.success && parsed.data.kind==="text")expect(parsed.data.text).toBe(text);
      expect(employeeLanguageResultSchema.safeParse({status:"translated",detected_language:"pl",translated_text:text,warning:null}).success).toBe(true);
    }
    for (const text of ["x".repeat(16001),"ą".repeat(8001),"🧰".repeat(4001),"x\u0000"," "]) {
      expect(employeeLanguageSchema.safeParse({...base,text}).success).toBe(false);
      expect(employeeLanguageResultSchema.safeParse({status:"translated",detected_language:"pl",translated_text:text,warning:null}).success).toBe(false);
    }
    expect(()=>request({text:"x".repeat(4001)})).toThrow();
    expect(()=>result({translated_text:"x".repeat(4001)})).toThrow();
  });
  it("requires explicit processing consent and rejects synthetic bypasses or identity fields",()=>{
    const input={contract:"onsite-employee-language-v1",kind:"text",processing_consent:true,
      text:"Fixture 1200 mm",source_language:null,target_language:"ar"};
    expect(employeeLanguageSchema.safeParse(input).success).toBe(true);
    for(const invalid of [{processing_consent:false},{contains_real_data:false},{employee_id:"123"},{project_id:"10"}])
      expect(employeeLanguageSchema.safeParse({...input,...invalid}).success).toBe(false);
  });
});

it("retains the transcript and withholds swapped or changed dimensions", () => {
  const input = request({ text: "Stelkozijn 1200 × 1250 mm" });
  for (const translated_text of ["Рама 1250 × 1200 мм", "Рама 1200 × 1200 мм"]) {
    expect(previewLanguage(input, result({ translated_text }))).toMatchObject({
      source_text: input.text, status: "uncertain", translated_text: null
    });
  }
  expect(previewLanguage(input, result({ translated_text: "Рама 1200 × 1250 мм" })).status)
    .toBe("translated");
});

it("guards the units associated with each number across seven languages", () => {
  const input = request({ text: "1200 millimeter" });
  for (const unit of ["mm", "міліметрів", "milimetrów", "milimetrů", "milimetri", "milimetre", "millimetres"]) {
    expect(previewLanguage(input, result({ translated_text: "1200 " + unit })).status).toBe("translated");
  }
  for (const value of ["1200", "1200 m", "1200 cm", "1200 метрів"]) {
    expect(previewLanguage(input, result({ translated_text: value })).translated_text).toBeNull();
  }
  expect(previewLanguage(request({text:"12 cm, 12 mm"}), result({translated_text:"12 mm, 12 cm"})).status)
    .toBe("uncertain");
});

it("checks Romanian linking de before the unit", () => {
  const input = request({text:"1200 de milimetri"});
  expect(previewLanguage(input, result({translated_text:"1200 mm"})).status).toBe("translated");
  expect(previewLanguage(input, result({translated_text:"1200 m"})).status).toBe("uncertain");
});
