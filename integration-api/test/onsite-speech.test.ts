import { employeeSpeechNeedsReview } from "../src/onsite-language";
import { afterEach, describe, expect, it, vi } from "vitest";
import { decodeSpeechWave, speechPreview, speechRequestSchema } from "../src/onsite-speech";

function wave(length=6400, rate=16000) {
  const data=new Uint8Array(44+length), view=new DataView(data.buffer);
  for(const [offset,tag] of [[0,"RIFF"],[8,"WAVE"],[12,"fmt "],[36,"data"]] as const)
    for(let i=0;i<tag.length;i++) data[offset+i]=tag.charCodeAt(i);
  view.setUint32(4,data.length-8,true);view.setUint32(16,16,true);
  view.setUint16(20,1,true);view.setUint16(22,1,true);view.setUint32(24,rate,true);
  view.setUint32(28,rate*2,true);view.setUint16(32,2,true);view.setUint16(34,16,true);
  view.setUint32(40,length,true);
  let raw=""; for(const byte of data)raw+=String.fromCharCode(byte);
  return btoa(raw);
}
const request=()=>speechRequestSchema.parse({contract:"onsite-speech-v1",test_mode:true,contains_real_data:false,target_language:"pl",audio_base64:wave()});
// Worker fixtures deliberately provide only the provider bindings used by this unit.
const env={OPENAI_API_KEY:"fixture",OPENAI_TIMEOUT_MS:"1000",OPENAI_MODEL:"fixture",OPENAI_MAX_OUTPUT_TOKENS:"2000"} as unknown as Env;

afterEach(()=>vi.unstubAllGlobals());
describe("OnSite bounded speech preview",()=>{
  it("accepts only canonical bounded PCM wave",()=>{
    expect(decodeSpeechWave(wave()).byteLength).toBe(6444);
    for(const input of [wave(6398),wave(6400,44100),wave(6401),wave(960002),"!bad"])
      expect(()=>decodeSpeechWave(input)).toThrow();
    expect(()=>speechRequestSchema.parse({...request(),contains_real_data:true})).toThrow();
  });
  it("returns original, detected language, reviewed translation and never sends",async()=>{
    const mock=vi.fn().mockResolvedValueOnce(Response.json({text:"Maat 1200 mm",languages:[{code:"nl"}]}))
      .mockResolvedValueOnce(Response.json({output:[{content:[{type:"output_text",text:JSON.stringify({
        status:"translated",detected_language:"nl",translated_text:"Wymiar 1200 mm",warning:null})}]}]}));
    vi.stubGlobal("fetch",mock);
    const input=request(), result=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
    expect(result).toMatchObject({source_text:"Maat 1200 mm",detected_languages:["nl"],translated_text:"Wymiar 1200 mm",human_review_required:true,stored:false,sent:false});
    expect(mock).toHaveBeenCalledTimes(2);
    expect(mock.mock.calls[0]?.[1]?.body).toBeInstanceOf(FormData);
  });
  it("uses text language identification only when provider omits language metadata",async()=>{
    const mock=vi.fn().mockResolvedValueOnce(Response.json({text:"Wymiar 1200 mm"}))
      .mockResolvedValueOnce(Response.json({output:[{content:[{type:"output_text",text:JSON.stringify({
        status:"translated",detected_language:"pl",translated_text:"Maat 1200 mm",warning:null})}]}]}));
    vi.stubGlobal("fetch",mock);
    const input={...request(),target_language:"nl"};
    const result=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
    expect(result).toMatchObject({source_text:"Wymiar 1200 mm",detected_languages:["pl"],status:"translated",translated_text:"Maat 1200 mm",stored:false,sent:false});
    expect(mock).toHaveBeenCalledTimes(2);
  });
  it("keeps conflicting speech language detection under review",async()=>{
    const mock=vi.fn()
      .mockResolvedValueOnce(Response.json({
        text:"Jutro zaczynamy montaz o godzinie siodmej.",
        languages:[{code:"sv"}]
      }))
      .mockResolvedValueOnce(Response.json({
        output:[{content:[{type:"output_text",text:JSON.stringify({
          status:"translated",
          detected_language:"pl",
          translated_text:"Morgen beginnen we om zeven uur met de montage.",
          warning:null
        })}]}]
      }));
    vi.stubGlobal("fetch",mock);
    const input={...request(),target_language:"nl"};
    const result=await speechPreview(
      input,decodeSpeechWave(input.audio_base64),env
    );
    expect(result).toMatchObject({
      status:"uncertain",
      translated_text:null,
      human_review_required:true,
      stored:false,
      sent:false
    });
  });

  it("does not bias speech transcription toward the employee preferred language",async()=>{
    const mock=vi.fn()
      .mockResolvedValueOnce(Response.json({
        text:"Wymiar 1200 mm",
        languages:[{code:"pl"}]
      }))
      .mockResolvedValueOnce(Response.json({
        output:[{content:[{type:"output_text",text:JSON.stringify({
          status:"translated",
          detected_language:"pl",
          translated_text:"Maat 1200 mm",
          warning:null
        })}]}]
      }));
    vi.stubGlobal("fetch",mock);
    const input={
      ...request(),
      target_language:"nl",
      source_language_hint:"nl"
    };
    const result=await speechPreview(
      input,decodeSpeechWave(input.audio_base64),env
    );
    const form = mock.mock.calls[0]?.[1]?.body as FormData;
    expect(form.get("prompt")).toContain("language actually spoken");
    expect(form.get("prompt")).toContain("numbers, dimensions, units");
    expect(form.get("prompt")).not.toContain("Expected speaker language");
    expect(form.has("language")).toBe(false);
    expect(form.getAll("keywords[]")).toContain("stelkozijn");
    expect(form.getAll("keywords[]").join(" ")).not.toMatch(/[0-9]/);
    expect(result).toMatchObject({
      status:"translated",
      translated_text:"Maat 1200 mm",
      human_review_required:true,
      stored:false,
      sent:false
    });
  });

  it("retains transcript when translation provider fails",async()=>{
    const mock=vi.fn().mockResolvedValueOnce(Response.json({text:"Wymiar 1200 mm",languages:[{code:"pl"}]}))
      .mockResolvedValueOnce(new Response("",{status:503}));
    vi.stubGlobal("fetch",mock);
    const input={...request(),target_language:"nl"};
    const result=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
    expect(result).toMatchObject({source_text:"Wymiar 1200 mm",detected_languages:["pl"],status:"uncertain",translated_text:null,stored:false,sent:false});
  });
  it("does not translate when detection is uncertain or multilingual",async()=>{
    for(const languages of [[],[{code:"nl"},{code:"pl"}]]) {
      const mock=vi.fn().mockResolvedValueOnce(Response.json({text:"Maat 1200 mm",languages}));
      vi.stubGlobal("fetch",mock);
      const input=request(), result=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
      expect(result).toMatchObject({status:"uncertain",translated_text:null,human_review_required:true});
      expect(mock).toHaveBeenCalledTimes(1);
    }
  });
});

describe("OnSite VPS speech regression", () => {
  async function replay(text: string, detected_language: string, translated_text: string) {
    const mock = vi.fn().mockResolvedValueOnce(Response.json({text, languages:[{code:detected_language}]}))
      .mockResolvedValueOnce(Response.json({output:[{content:[{type:"output_text",text:JSON.stringify({
        status:"translated", detected_language, translated_text, warning:null
      })}]}]}));
    vi.stubGlobal("fetch", mock);
    const input = {...request(), target_language:"nl"};
    const answer = await speechPreview(input, decodeSpeechWave(input.audio_base64), env);
    expect(answer).toMatchObject({source_text:text,human_review_required:true,stored:false,sent:false});
    expect(mock.mock.calls[0]?.[1]?.body.get("prompt")).toContain("without thousands separators");
    return answer;
  }

  it.each([
    ["nl","Het domein is duizend bij honderd millimeter breed en duizend bij honderdvijftig millimeter hoog."],
    ["nl","Het kwam in de tuinent 200 millimeter breed en tuinent 200 meter hoog."],
    ["nl","Het domein is 1200 millimeter breed en 1250 millimeter hoog."],
    ["nl","Het komein is 1200 mm breed en 1250 mm hoog."],
    ["tr","Pencere kasasının genişliği 1-2 yüz milimetre, yüksekliği 1-2 yüz elli milimetre."],
    ["nl","Het kozijn is 1-2 mm te breed."],
    ["pl","Rama ma tysiąc dwieście milimetrów szerokości."],
  ])("holds suspect %s speech even when the translator copies it verbatim (%s)", async (lang,text) => {
    expect(await replay(text,lang,text)).toMatchObject({status:"uncertain",translated_text:null});
  });

  it("accepts English grouped millimetres without mutating the source or relaxing other comparisons", async () => {
    const text = "The window frame is 1,200 millimeters wide and 1,250 millimeters high.";
    const nl = "Het kozijn is 1200 mm breed en 1250 mm hoog.";
    expect(await replay(text,"en",nl)).toMatchObject({status:"translated",translated_text:nl});
    for (const bad of [nl.replace("1250","125"),nl.replace("1200 mm","1200 m"),nl.replace("1200","1,200")])
      expect((await replay(text,"en",bad)).status).toBe("uncertain");
    expect((await replay("1,200 mm","nl","1200 mm")).status).toBe("uncertain");
    expect((await replay("Batch A1,200","en","Batch A1200")).status).toBe("uncertain");
    expect((await replay("1200 mm","nl","1200 mm")).status).toBe("translated");
  });
});

describe("OnSite employee recordings",()=>{
  it.each([
    ["ro","Fereastra are o lățime de 1000 de milimetri și o înălțime de 150 de milimetri."],
    ["tr","Pencerenin genişliği 1200 milimetre, yüksekliği 1200 milimetre."],
    ["nl","Het kozijn is 1,200 millimeter breed en 1,550 millimeter hoog."],
    ["pl","Rama 1200 × 1250 mm"],
    ["uk","Рама 1200 на 1250"],
    ["cs","Šířka 1200 výška 1250"],
    ["en","Width 1200 height 1250"],
    ["nl","1,550 mm"],
    ["nl","1 200 mm"],
    ["tr","1200 mm ve 1250 mm"]
  ])("holds %s dimensions before translation: %s", async (code,text)=>{
    const mock=vi.fn().mockResolvedValueOnce(Response.json({text,languages:[{code}]}));
    vi.stubGlobal("fetch",mock);
    const input={...request(),contract:"onsite-employee-language-v1",target_language:"nl"};
    const answer=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
    expect(mock).toHaveBeenCalledTimes(1);
    expect(answer).toMatchObject({status:"uncertain",source_text:text,translated_text:null,
      human_review_required:true,warning:"Check spoken measurements against the recording."});
  });

  it.each(["The high middle ages 1000–1300","Hoogte 15 meter, gebouwd in 2011 en geopend in 2017",
    "15 metrów w 2011 roku, odbiór w 2017 roku","De 2 monteurs plaatsen 1 kozijn van 900 mm"])
    ("does not treat unrelated numbers as extra measurements: %s",text=>{
      expect(employeeSpeechNeedsReview(text)).toBe(false);
    });

  it.each([
    {hint:"pl",expected:["pl","nl"]},
    {hint:"uk-UA",expected:["uk","nl"]},
    {hint:"nl",expected:["nl"]},
    {hint:"und",expected:[]},
    {hint:undefined,expected:[]}
  ])("keeps independent detection with hint $hint",async({hint,expected})=>{
    const mock=vi.fn().mockResolvedValueOnce(Response.json({text:"Need 10 tubes",languages:[{code:"en"}]}))
      .mockResolvedValueOnce(Response.json({output:[{content:[{type:"output_text",text:JSON.stringify({
        status:"translated",detected_language:"en",translated_text:"10 kokers nodig",warning:null
      })}]}]}));
    vi.stubGlobal("fetch",mock);
    const input={...request(),contract:"onsite-employee-language-v1",target_language:"nl",source_language_hint:hint};
    const answer=await speechPreview(input,decodeSpeechWave(input.audio_base64),env);
    const form=mock.mock.calls[0]?.[1]?.body as FormData;
    expect(form.getAll("languages[]")).toEqual(expected);
    expect(form.has("language")).toBe(false);
    expect(answer).toMatchObject({detected_languages:["en"],status:"translated",translated_text:"10 kokers nodig"});
  });

  it.each([
    ["pl", "Przed godziną 23:35.", "Voor 23:35 uur.", "translated"],
    ["ro", "Nu mai puțin de 20%.", "Niet minder dan 20%.", "translated"],
    ["pl", "O 23:35.", "Om 23 35.", "uncertain"],
    ["pl", "O 23:35.", "Om 23:53.", "uncertain"],
    ["ro", "Reducere 20%.", "Korting 20.", "uncertain"],
    ["ro", "Reducere 20% la 3 produse.", "Korting 20 op 3% producten.", "uncertain"],
    ["tr", "%20 indirim", "20% korting", "translated"]
  ])("checks time and percentage notation without a hint: %s %s → %s", async (code, text, translated_text, status) => {
    const mock = vi.fn().mockResolvedValueOnce(Response.json({text, languages:[{code}]}))
      .mockResolvedValueOnce(Response.json({output:[{content:[{type:"output_text",text:JSON.stringify({
        status:"translated", detected_language:code, translated_text, warning:null
      })}]}]}));
    vi.stubGlobal("fetch", mock);
    const input = {...request(), contract:"onsite-employee-language-v1", target_language:"nl"};
    const answer = await speechPreview(input, decodeSpeechWave(input.audio_base64), env);
    expect(mock.mock.calls[0]?.[1]?.body.get("prompt")).toContain("HH:MM");
    expect(mock.mock.calls[1]?.[1]?.body).toContain("colon and % symbol");
    expect(mock).toHaveBeenCalledTimes(2);
    expect(answer).toMatchObject({source_text:text, status, human_review_required:true,
      translated_text:status === "translated" ? translated_text : null});
  });
});
