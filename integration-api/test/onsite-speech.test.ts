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
