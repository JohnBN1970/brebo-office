import { env } from "cloudflare:test";
import { describe, expect, it } from "vitest";
import worker from "../src/index";
import type { OnSiteEmployeeLanguageEnv } from "../src/onsite-language";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path="/v1/onsite/employee/language";
const enabled: OnSiteEmployeeLanguageEnv = {...env,ONSITE_EMPLOYEE_LANGUAGE_ENABLED:"enabled",ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED:"enabled"};
const privacyDisabled: OnSiteEmployeeLanguageEnv = {...enabled,ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED:""};
const featureDisabled: OnSiteEmployeeLanguageEnv = {...enabled,ONSITE_EMPLOYEE_LANGUAGE_ENABLED:""};
const payload={contract:"onsite-employee-language-v1",kind:"text",processing_consent:true,text:"Wymiar 1200 mm",source_language:"pl",target_language:"nl"};
async function request(data:unknown,id=crypto.randomUUID(),time=Math.floor(Date.now()/1000)){
  const body=JSON.stringify(data);
  const signature=await hmacSha256Hex("test-shared-secret-with-sufficient-length",["POST",path,await sha256Hex(body),String(time),id].join("\n"));
  return new Request("https://example.test"+path,{method:"POST",body,headers:{"Content-Type":"application/json","X-BREBO-Request-Id":id,"X-BREBO-Timestamp":String(time),"X-BREBO-Signature":"v1="+signature}});
}
describe("Employee language route (synthetic fixture only)",()=>{
  it("fails closed without both flags, valid signature and explicit consent",async()=>{
    expect((await worker.fetch(await request(payload),env)).status).toBe(503);
    expect((await worker.fetch(await request(payload),privacyDisabled)).status).toBe(503);
    expect((await worker.fetch(await request(payload),featureDisabled)).status).toBe(503);
    expect((await worker.fetch(new Request("https://example.test"+path,{method:"POST",body:JSON.stringify(payload),headers:{"Content-Type":"application/json"}}),enabled)).status).toBe(401);
    expect((await worker.fetch(await request(payload,crypto.randomUUID(),1),enabled)).status).toBe(401);
    expect((await worker.fetch(await request({...payload,processing_consent:false}),enabled)).status).toBe(422);
    expect((await worker.fetch(await request({...payload,employee_id:1}),enabled)).status).toBe(422);
    expect((await worker.fetch(await request({contract:payload.contract,kind:"speech",processing_consent:true,target_language:"nl",audio_base64:"A".repeat(9000)}),enabled)).status).toBe(422);
  });
  it("automatic policy is distinct from consent and requires both additional gates",async()=>{
    const {processing_consent, ...rest}=payload;
    const automatic={...rest,processing_policy:"office-automatic-v1"};
    const released:OnSiteEmployeeLanguageEnv={...enabled,ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_ENABLED:"enabled",ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_POLICY_VERIFIED:"enabled"};
    expect((await worker.fetch(await request(automatic),enabled)).status).toBe(503);
    expect((await worker.fetch(await request(automatic),{...released,ONSITE_EMPLOYEE_LANGUAGE_AUTOMATIC_POLICY_VERIFIED:""} as OnSiteEmployeeLanguageEnv)).status).toBe(503);
    expect((await worker.fetch(await request(automatic),{...released,ONSITE_EMPLOYEE_LANGUAGE_PRIVACY_VERIFIED:""} as OnSiteEmployeeLanguageEnv)).status).toBe(503);
    expect((await worker.fetch(await request({...automatic,processing_consent:true}),released)).status).toBe(422);
    const response=await worker.fetch(await request(automatic),released);
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({source_text:payload.text,translated_text:"Maat 1200 mm",status:"translated",human_review_required:true,stored:false,sent:false});
  });
  it("accepts 8,000-byte reports and 16,000-byte instructions and their full translation",async()=>{
    for(const size of [8000,16000]) {
      const prefix="OnSiteLengthFixture Wymiar 1200 mm ";
      const source=prefix+"ą".repeat(Math.floor((size-prefix.length)/2))+"a".repeat((size-prefix.length)%2);
      expect(new TextEncoder().encode(source).byteLength).toBe(size);
      const response=await worker.fetch(await request({...payload,text:source}),enabled);
      expect(response.status).toBe(200);
      expect(await response.json()).toMatchObject({
        source_text:source, translated_text:source.replace("Wymiar","Maat"),status:"translated",
        human_review_required:true,stored:false,sent:false
      });
    }
    expect((await worker.fetch(await request({...payload,text:"ą".repeat(8001)}),enabled)).status).toBe(422);
  });
  it("keeps the original and technical measurement, requires review and rejects replay",async()=>{
    const id=crypto.randomUUID();
    const response=await worker.fetch(await request(payload,id),enabled);
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({contract:payload.contract,kind:"text",request_id:id,status:"translated",source_text:payload.text,translated_text:"Maat 1200 mm",detected_language:"pl",target_language:"nl",human_review_required:true,stored:false,sent:false});
    expect((await worker.fetch(await request(payload,id),enabled)).status).toBe(409);
  });
});
