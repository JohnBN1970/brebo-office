import { env } from "cloudflare:test";
import { describe, expect, it } from "vitest";
import worker from "../src/index";
import { hmacSha256Hex, sha256Hex } from "../src/crypto";

const path = "/v1/agent/propose";
const enabled = { ...env, OFFICE_AGENT_PROPOSALS_ENABLED: "enabled", OFFICE_AGENT_CALCULATION_ENABLED: "enabled" };
const payload = () => ({ actorId: "7", calculationDraftId: "1", task: "Fictieve broncontrole", knowledge: [] });
async function request(data: unknown, id = crypto.randomUUID(), time = Math.floor(Date.now() / 1000)): Promise<Request> {
  const body = JSON.stringify(data);
  const signature = await hmacSha256Hex("test-shared-secret-with-sufficient-length", ["POST", path, await sha256Hex(body), String(time), id].join("\n"));
  return new Request("https://example.test" + path, { method: "POST", body, headers: { "Content-Type": "application/json", "X-BREBO-Request-Id": id, "X-BREBO-Timestamp": String(time), "X-BREBO-Signature": "v1=" + signature } });
}
describe("signed existing agent endpoint", () => {
  it("requires both explicit flags and the existing Office HMAC", async () => {
    const calculationDisabled = { ...enabled, OFFICE_AGENT_CALCULATION_ENABLED: "" };
    expect((await worker.fetch(await request(payload()), env)).status).toBe(404);
    expect((await worker.fetch(await request(payload()), calculationDisabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test" + path, { method: "POST", body: JSON.stringify(payload()), headers: { "Content-Type": "application/json" } }), enabled)).status).toBe(401);
    expect((await worker.fetch(await request(payload(), crypto.randomUUID(), 1), enabled)).status).toBe(401);
  });
  it("returns structured proposals without executing tools, and rejects replay", async () => {
    const id = crypto.randomUUID();
    const first = await worker.fetch(await request(payload(), id), enabled);
    expect(first.status).toBe(200);
    expect(await first.json()).toMatchObject({ status: "ok", request_id: id, proposal: { humanReviewRequired: true, suggestedTools: [], calculationProposals: [{ line_id: "frame", proposed_value: "17.0000" }] } });
    expect((await worker.fetch(await request(payload(), id), enabled)).status).toBe(409);
  });
  it("requires an explicit separately authorized project identity when draft knowledge is included", async () => {
    const knowledge = [{ id: "a".repeat(32), revision: 2, title: "Fictieve norm", content: "Twee uren per stuk", source: "Fictieve bron", status: "approved", approvedBy: "8", approvedAt: "2026-01-02T00:00:00Z" }];
    expect((await worker.fetch(await request({ ...payload(), knowledge }), enabled)).status).toBe(400);
    expect((await worker.fetch(await request({ ...payload(), knowledge, knowledgeProjectId: "31" }), enabled)).status).toBe(200);
    expect((await worker.fetch(await request({ ...payload(), projectId: "31" }), enabled)).status).toBe(400);
    expect((await worker.fetch(await request({ ...payload(), knowledge: [{ ...knowledge[0], status: "withdrawn" }], knowledgeProjectId: "31" }), enabled)).status).toBe(400);
  });
  it("rejects invalid provider output and preserves existing rate/budget guards", async () => {
    const bad = await worker.fetch(await request({ ...payload(), task: "Providerfout fictief" }), enabled);
    expect(bad.status).toBe(502);
    const guard = env.USAGE_GUARD.getByName("agent-rate-" + crypto.randomUUID());
    const limited = { ...enabled, MAX_ANALYSES_PER_WINDOW: "1", RATE_WINDOW_SECONDS: "86400", USAGE_GUARD: { getByName: () => guard } } as unknown as Env;
    expect((await worker.fetch(await request(payload()), limited)).status).toBe(200);
    expect((await worker.fetch(await request(payload()), limited)).status).toBe(429);
    const budget = env.USAGE_GUARD.getByName("agent-budget-" + crypto.randomUUID());
    const exhausted = { ...enabled, MONTHLY_TOKEN_BUDGET: "1", USAGE_GUARD: { getByName: () => budget } } as unknown as Env;
    expect((await worker.fetch(await request(payload()), exhausted)).status).toBe(429);
  });
});

describe("signed maintenance photo proposals", () => {
  const vision = { ...enabled, OFFICE_AGENT_MAINTENANCE_PHOTO_ENABLED: "enabled" };
  const photo = () => ({kind:"maintenance_photo",actorId:"7",buildingId:"31",photoId:"99",revision:2,originalSha256:"a".repeat(64),imageBase64:"/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAMABADASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwAooor0jxD/2Q==",task:"Fictieve foto-observatie"});
  it("uses explicit opt-in, signed source, and human review without executing tools", async () => {
    expect((await worker.fetch(await request(photo()), enabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test" + path, { method:"POST",body:JSON.stringify(photo()),headers:{"Content-Type":"application/json"}}),vision)).status).toBe(401);
    const id = crypto.randomUUID();
    const response = await worker.fetch(await request(photo(),id),vision);
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({status:"ok",request_id:id,proposal:{humanReviewRequired:true,suggestedTools:[],source:{buildingId:"31",photoId:"99",revision:2,originalSha256:"a".repeat(64)},maintenanceObservation:{human_review_required:true,observations:[{building_part:"Kozijn"}]}}});
    expect((await worker.fetch(await request(photo(),id),vision)).status).toBe(409);
  });
  it("rejects foreign URL inputs, invalid identity and malformed proposals", async () => {
    for (const invalid of [{...photo(),imageBase64:"https://example.test/photo.jpg"},{...photo(),buildingId:"0"},{...photo(),revision:-1},{...photo(),imageBase64:"a".repeat(24004)},{...photo(),projectId:"31"},{...photo(),originalSha256:"invalid"}]) {
      expect((await worker.fetch(await request(invalid),vision)).status).toBe(400);
    }
    expect((await worker.fetch(await request({...photo(),task:"Providerfout fictief"}),vision)).status).toBe(502);
  });
  it("preserves the shared budget guard", async () => {
    const guard = env.USAGE_GUARD.getByName("maintenance-budget-" + crypto.randomUUID());
    const exhausted = {...vision,MONTHLY_TOKEN_BUDGET:"1",USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    expect((await worker.fetch(await request(photo()),exhausted)).status).toBe(429);
  });
});


describe("signed maintenance editorial proposals",()=>{
  const editorial={...enabled,OFFICE_AGENT_MAINTENANCE_TEXT_ENABLED:"enabled"};
  it("uses explicit flag, exact source hash, shared authentication and replay",async()=>{
    const text="Fictieve rapporttekst";
    const data={kind:"maintenance_text",actorId:"7",buildingId:"31",revision:2,chapter:"technical",contextSha256:"a".repeat(64),textSha256:await sha256Hex(text),text};
    expect((await worker.fetch(await request(data),enabled)).status).toBe(404);
    expect((await worker.fetch(await request({...data,text:"Changed"}),editorial)).status).toBe(400);
    expect((await worker.fetch(await request({...data,photoId:"99"}),editorial)).status).toBe(400);
    const id=crypto.randomUUID();const response=await worker.fetch(await request(data,id),editorial);
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({proposal:{text:"Professionele fictieve toelichting.",humanReviewRequired:true,suggestedTools:[],source:{chapter:"technical",textSha256:data.textSha256,contextSha256:data.contextSha256}}});
    expect((await worker.fetch(await request(data,id),editorial)).status).toBe(409);
  });
});


describe("signed mail read proposals",()=>{
  const flags={...enabled,OFFICE_AGENT_MAIL_READ_ENABLED:"enabled",OFFICE_AGENT_MAIL_PRIVACY_VERIFIED:"enabled"};
  async function mail(sourceText="Fictieve factuur. Factuurnummer 123456. Totaal incl. BTW: 121,00") {
    return {kind:"mail_read",actorId:"7",messageId:"71",sourceSha256:await sha256Hex(sourceText),attachmentSha256:"a".repeat(64),sourceTruncated:false,business_review_confirmed:true,sourceText};
  }
  it("uses the existing HMAC, both privacy flags, exact source hash, and no tools",async()=>{
    const data=await mail();
    expect((await worker.fetch(await request(data),enabled)).status).toBe(404);
    const privacyDisabled = {...flags,OFFICE_AGENT_MAIL_PRIVACY_VERIFIED:""};
    expect((await worker.fetch(await request(data),privacyDisabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test"+path,{method:"POST",body:JSON.stringify(data),headers:{"Content-Type":"application/json"}}),flags)).status).toBe(401);
    for(const bad of [{...data,business_review_confirmed:false},{...data,actorId:"0"},{...data,attachmentSha256:"bad"},{...data,sourceText:"changed"},{...data,sender:"not-approved@example.invalid"},{...data,sourceText:"x".repeat(12001),sourceSha256:await sha256Hex("x".repeat(12001))}]){
      expect((await worker.fetch(await request(bad),flags)).status).toBe(400);
    }
    const id=crypto.randomUUID();
    const response=await worker.fetch(await request(data,id),flags);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store");
    expect(await response.json()).toMatchObject({status:"ok",request_id:id,proposal:{humanReviewRequired:true,suggestedTools:[],mailObservation:{intent:"invoice",evidence:"Factuurnummer 123456",human_review_required:true},invoiceFields:{supplier:null,invoice_number:{value:"123456",evidence:"Factuurnummer 123456"},amount_inc_vat:{value:"121,00",evidence:"Totaal incl. BTW: 121,00"}},source:{actorId:"7",messageId:"71",sourceSha256:data.sourceSha256,attachmentSha256:data.attachmentSha256,sourceTruncated:false}}});
    expect((await worker.fetch(await request(data,id),flags)).status).toBe(409);
  });
  it("rejects invented evidence, malformed provider output and exhausted budget",async()=>{
    expect((await worker.fetch(await request(await mail("Fictief bericht zonder factuurreferentie")),flags)).status).toBe(502);
    expect((await worker.fetch(await request(await mail("Providerfout fictief")),flags)).status).toBe(502);
    const guard=env.USAGE_GUARD.getByName("mail-budget-"+crypto.randomUUID());
    const exhausted={...flags,MONTHLY_TOKEN_BUDGET:"1",USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    expect((await worker.fetch(await request(await mail()),exhausted)).status).toBe(429);
  });
});


describe("signed innovation research proposals",()=>{
  const flags={...enabled,OFFICE_AGENT_INNOVATION_ENABLED:"enabled",OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED:"enabled"};
  async function idea(question="Fictieve algemene vraag over een werkproces.") {
    return {kind:"innovation_feasibility",category:"process",question,questionSha256:await sha256Hex(question),public_scope_confirmed:true};
  }
  it("requires signed opt-in and returns only a complete unverified proposal",async()=>{
    const data=await idea();
    expect((await worker.fetch(await request(data),enabled)).status).toBe(404);
    const privacyDisabled={...flags,OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED:""};
    expect((await worker.fetch(await request(data),privacyDisabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test"+path,{method:"POST",body:JSON.stringify(data),headers:{"Content-Type":"application/json"}}),flags)).status).toBe(401);
    const id=crypto.randomUUID();
    const response=await worker.fetch(await request(data,id),flags);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store, private");
    const result=await response.json() as {proposal:{innovationFeasibility:{criteria:Record<string,unknown>}}};
    expect(result).toMatchObject({status:"ok",request_id:id,proposal:{humanReviewRequired:true,suggestedTools:[],source:{category:data.category,questionSha256:data.questionSha256},innovationFeasibility:{human_review_required:true,criteria:{technical:{hypothesis:"Fictieve aanname."},subsidy:{counterpoint:"Fictief tegenargument."},pilot:{verification:"Meet de proef en toets de grens."}}}}});
    expect(Object.keys(result.proposal.innovationFeasibility.criteria)).toHaveLength(10);
    expect((await worker.fetch(await request(data,id),flags)).status).toBe(409);
  });
  it("rejects foreign dossier fields, altered question, missing consent, bad provider output and exhausted budget",async()=>{
    const data=await idea();
    for(const bad of [{...data,public_scope_confirmed:false},{...data,ideaId:"1"},{...data,projectId:"31"},
      {...data,category:"unknown"},{...data,question:"Changed question"},{...data,question:"x".repeat(301),questionSha256:await sha256Hex("x".repeat(301))}]){
      expect((await worker.fetch(await request(bad),flags)).status).toBe(400);
    }
    expect((await worker.fetch(await request(await idea("Providerfout fictief")),flags)).status).toBe(502);
    const guard=env.USAGE_GUARD.getByName("innovation-budget-"+crypto.randomUUID());
    const exhausted={...flags,MONTHLY_TOKEN_BUDGET:"1",USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    expect((await worker.fetch(await request(data),exhausted)).status).toBe(429);
  });
});


describe("signed bounded innovation public-source research",()=>{
  const flags={...enabled,OFFICE_AGENT_INNOVATION_ENABLED:"enabled",OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED:"enabled",
    OFFICE_AGENT_INNOVATION_WEB_ENABLED:"enabled",OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED:"enabled"};
  async function data(question="Fictieve openbare onderzoeksvraag over materiaal."){
    return {kind:"innovation_web_research",category:"material",criterion:"technical",question,
      questionSha256:await sha256Hex(question),public_scope_confirmed:true};
  }
  it("uses a separate web privacy gate and only retrieved citation metadata",async()=>{
    const input=await data();
    expect((await worker.fetch(await request(input),enabled)).status).toBe(404);
    for(const flag of ["OFFICE_AGENT_INNOVATION_WEB_ENABLED","OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED","OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED"]){
      expect((await worker.fetch(await request(input),{...flags,[flag]:"disabled"})).status).toBe(404);
    }
    const id=crypto.randomUUID();
    const result=await worker.fetch(await request(input,id),flags);
    expect(result.status).toBe(200);
    expect(result.headers.get("Cache-Control")).toBe("no-store, private");
    expect(await result.json()).toMatchObject({status:"ok",proposal:{humanReviewRequired:true,suggestedTools:[],
      source:{category:"material",criterion:"technical",questionSha256:input.questionSha256},
      innovationWebResearch:{status:"sources_found",sources:[{url:"https://example.org/research",title:"Fictieve bron"}],
        segments:[{text:"Fictieve bronbevinding",citations:[1]},{text:". Tegenbewijs en vervolgproef nog te beoordelen.",citations:[]}]}}});
    expect((await worker.fetch(await request(input,id),flags)).status).toBe(409);
  });
  it("provides all ten fixed public criteria for the bounded overview",async()=>{
    const input={...await data("Fictieve brede openbare scan"),criterion:"overview"};
    const guard=env.USAGE_GUARD.getByName("innovation-overview-"+crypto.randomUUID());
    const isolated={...flags,USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    const response=await worker.fetch(await request(input),isolated);
    expect(response.status).toBe(200);
    expect(await response.json()).toMatchObject({proposal:{source:{criterion:"overview"},innovationWebResearch:{status:"sources_found"}}});
  });
  it("rejects foreign context, invalid source/offset and lack of an actual search; discards uncited prose",async()=>{
    const input=await data();
    for(const bad of [{...input,criterion:"unknown"},{...input,public_scope_confirmed:false},{...input,ideaId:"1"},{...input,question:"Fictief gewijzigd"}]){
      expect((await worker.fetch(await request(bad),flags)).status).toBe(400);
    }
    for(const question of ["Ongeldigebron fictieve vraag","Ongeldigeindex fictieve vraag","Zonderzoekactie fictieve vraag"]){
      expect((await worker.fetch(await request(await data(question)),flags)).status).toBe(502);
    }
    const response=await worker.fetch(await request(await data("Zonderbron fictieve vraag")),flags);
    expect(response.status).toBe(200);
    const result=await response.json();
    expect(result).toMatchObject({proposal:{innovationWebResearch:{status:"no_sources",sources:[]}}});
    expect(JSON.stringify(result)).not.toContain("Fictieve bronbevinding");
  });
  it("reserves extra usage before any public search and respects timeout",async()=>{
    const guard=env.USAGE_GUARD.getByName("innovation-web-budget-"+crypto.randomUUID());
    const exhausted={...flags,MONTHLY_TOKEN_BUDGET:"10000",USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    expect((await worker.fetch(await request(await data()),exhausted)).status).toBe(429);
    expect((await worker.fetch(await request(await data("Timeout fictieve webvraag")),flags)).status).toBe(504);
  });
});


describe("innovation route readiness without a provider request",()=>{
  it("distinguishes the live web contract, even when no AI budget can be spent",async()=>{
    const probe={kind:"innovation_web_research"};
    const guard=env.USAGE_GUARD.getByName("innovation-readiness-"+crypto.randomUUID());
    const flags={...enabled,OFFICE_AGENT_INNOVATION_ENABLED:"enabled",OFFICE_AGENT_INNOVATION_PRIVACY_VERIFIED:"enabled",
      OFFICE_AGENT_INNOVATION_WEB_ENABLED:"enabled",OFFICE_AGENT_INNOVATION_WEB_PRIVACY_VERIFIED:"enabled",
      MONTHLY_TOKEN_BUDGET:"1",USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
    const id=crypto.randomUUID();
    const response=await worker.fetch(await request(probe,id),flags);
    expect(response.status).toBe(400);
    expect(await response.json()).toMatchObject({status:"error",request_id:id,error:{code:"invalid_request",message:"Invalid public research request."}});
    const webDisabled={...flags,OFFICE_AGENT_INNOVATION_WEB_ENABLED:"disabled"};
    expect((await worker.fetch(await request(probe),webDisabled)).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test"+path,{method:"POST",body:JSON.stringify(probe),headers:{"Content-Type":"application/json"}}),flags)).status).toBe(401);
  });
});


describe("signed weekly market research through real Worker and mocked provider",()=>{
  const flags={...enabled,OFFICE_AGENT_MARKET_WEEK_ENABLED:"enabled",OFFICE_AGENT_MARKET_WEEK_PUBLIC_VERIFIED:"enabled"};
  const week=(date="2026-12-14")=>({kind:"market_week_research",week_end:date,public_scope_confirmed:true});
  const isolated=()=>{
    const guard=env.USAGE_GUARD.getByName("market-week-"+crypto.randomUUID());
    return {...flags,USAGE_GUARD:{getByName:()=>guard}} as unknown as Env;
  };
  it("enforces both separate flags, signature, request schema and replay; only public date reaches provider",async()=>{
    const f=isolated(), data=week();
    expect((await worker.fetch(await request(data),env)).status).toBe(404);
    for(const flag of ["OFFICE_AGENT_MARKET_WEEK_ENABLED","OFFICE_AGENT_MARKET_WEEK_PUBLIC_VERIFIED"])
      expect((await worker.fetch(await request(data),{...f,[flag]:"disabled"})).status).toBe(404);
    expect((await worker.fetch(new Request("https://example.test"+path,{method:"POST",body:JSON.stringify(data),headers:{"Content-Type":"application/json"}}),f)).status).toBe(401);
    for(const bad of [{...data,actorId:"7"},{...data,projectId:"42"},{...data,question:"private"},{...data,public_scope_confirmed:false},{...data,week_end:"2026-12-13"}])
      expect((await worker.fetch(await request(bad),f)).status).toBe(400);
    const id=crypto.randomUUID(), response=await worker.fetch(await request(data,id),f);
    expect(response.status).toBe(200);
    expect(response.headers.get("Cache-Control")).toBe("no-store, private");
    expect(await response.json()).toMatchObject({status:"ok",request_id:id,proposal:{humanReviewRequired:true,suggestedTools:[],source:{week_end:"2026-12-14"},
      marketWeekResearch:{status:"sources_found",human_review_required:true,search_calls:1,response_sha256:expect.stringMatching(/^[a-f0-9]{64}$/),
        items:[{publication_date:"2026-12-09",category:"materiaal",reserve:"Mogelijk hoger",sources:[{url:"https://www.cbs.nl/nl-nl/nieuws/voorbeeld",title:"Fictieve CI-bron"}]}]}}});
    expect((await worker.fetch(await request(data,id),f)).status).toBe(409);
  });
  it("distinguishes no sources, malformed evidence, provider outage and timeout",async()=>{
    const f=isolated();
    const empty=await worker.fetch(await request(week("2026-12-07")),f);
    expect(empty.status).toBe(200);
    expect(await empty.json()).toMatchObject({proposal:{marketWeekResearch:{status:"no_sources",items:[]}}});
    expect((await worker.fetch(await request(week("2026-11-30")),f)).status).toBe(502);
    expect((await worker.fetch(await request(week("2026-11-23")),f)).status).toBe(502);
    expect((await worker.fetch(await request(week("2026-11-16")),f)).status).toBe(504);
  });
  it("requires budget before searching and offers a no-spend signed route readiness probe",async()=>{
    const f={...isolated(),MONTHLY_TOKEN_BUDGET:"1"} as unknown as Env;
    const id=crypto.randomUUID(), probe={kind:"market_week_research"};
    const response=await worker.fetch(await request(probe,id),f);
    expect(response.status).toBe(400);
    expect(await response.json()).toMatchObject({status:"error",request_id:id,error:{code:"invalid_request",message:"Invalid weekly market research request."}});
    expect((await worker.fetch(await request(week()),f)).status).toBe(429);
  });
});
