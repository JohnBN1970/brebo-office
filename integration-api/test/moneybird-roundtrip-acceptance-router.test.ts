import { env } from "cloudflare:test";
import { afterEach, describe, expect, it, vi } from "vitest";
import acceptance from "../src/moneybird-roundtrip-acceptance-router";
import { sha256Hex } from "../src/crypto";

const path="/v1/document-recognition/documents";
const pdf="%PDF-1.4\nTEST - NIET BOEKEN\n%%EOF\n";
const stamp=(ms:number)=>new Date(ms).toISOString().replace(/\.\d{3}Z$/,"Z");
async function setup(){
  return {...env,BREBO_SHARED_SECRET:"test-shared-secret-with-sufficient-length",
    MONEYBIRD_ADMINISTRATION_ID:"999",MONEYBIRD_ACCESS_TOKEN:"fixture",
    ROUNDTRIP_ACCEPTANCE_ENABLED:"enabled",ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID:"999",
    ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256:await sha256Hex(pdf),
    ROUNDTRIP_ACCEPTANCE_FROM:stamp(Date.now()-60000),ROUNDTRIP_ACCEPTANCE_UNTIL:stamp(Date.now()+3600000)};
}
function upload(content=pdf,admin="999"){
  return new Request("https://test.example"+path,{method:"POST",headers:{"Content-Type":"application/json"},body:JSON.stringify({
    filename:"test.pdf",content_type:"application/pdf",content_base64:btoa(content),expected_administration_id:admin})});
}
describe("isolated single-document roundtrip",()=>{
  afterEach(()=>vi.unstubAllGlobals());
  it("denies missing, disabled, expired, overlong and mismatched admission gates",async()=>{
    const e=await setup(), fetchMock=vi.fn();vi.stubGlobal("fetch",fetchMock);
    for(const override of [{ROUNDTRIP_ACCEPTANCE_ENABLED:"disabled"},{ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256:""},
      {ROUNDTRIP_ACCEPTANCE_UNTIL:stamp(Date.now()-1000)},{ROUNDTRIP_ACCEPTANCE_FROM:stamp(Date.now()-90000000)},
      {ROUNDTRIP_ACCEPTANCE_ADMINISTRATION_ID:"998"}])
      expect((await acceptance.fetch(upload(),{...e,...override})).status).toBe(404);
    expect(fetchMock).not.toHaveBeenCalled();
  });
  it("denies other sources, administration, queries, accounting and sales routes",async()=>{
    const e=await setup(),fetchMock=vi.fn();vi.stubGlobal("fetch",fetchMock);
    for(const req of [upload(pdf+"changed"),upload(pdf,"998"),
      new Request("https://test.example"+path+"/"+"0".repeat(64)+"/result"),
      new Request("https://test.example"+path+"/"+e.ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256+"/result?x=1"),
      new Request("https://test.example/v1/accounting/provider/snapshot"),
      new Request("https://test.example/v1/accounting/sales-invoices",{method:"POST"}),
      new Request("https://test.example/v1/document-recognition/pending")]){
      const res=await acceptance.fetch(req,e);expect(res.status).toBe(404);
      expect(res.headers.get("Cache-Control")).toBe("no-store, private");
    }
    expect(fetchMock).not.toHaveBeenCalled();
  });
  it("preserves core HMAC requirements for exactly permitted source",async()=>{
    const e=await setup(),fetchMock=vi.fn();vi.stubGlobal("fetch",fetchMock);
    expect((await acceptance.fetch(upload(),e)).status).toBe(401);
    expect((await acceptance.fetch(new Request("https://test.example"+path+"/"+e.ROUNDTRIP_ACCEPTANCE_SOURCE_SHA256+"/result"),e)).status).toBe(401);
    expect(fetchMock).not.toHaveBeenCalled();
  });
});
