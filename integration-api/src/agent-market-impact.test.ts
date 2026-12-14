import { describe, it, expect } from "vitest";
import { marketImpactRequestSchema, validateMarketImpactResult, marketImpactProviderInput } from "./agent-market-impact";

const request = {
  kind:"market_impact", context_share_confirmed:true, source_sha256:"a".repeat(64), context_sha256:"b".repeat(64),
  source:{title:"Renovatie",classification:"technical",summary:"Voorbeeld",consequence:"Toets uitvoerbaarheid"},
  context_kind:"maintenance",candidates:[{ref:"r1",kind:"element",label:"Gevel"}],
};
const finding = {
  ref:"r1",relevance:"possible",financial_direction:"unknown",quality:"Te toetsen",lifespan:"Onbekend",
  execution:"Onderzoek nodig",reason:"Mogelijke samenhang",next_check:"Bron en bouwdeel vergelijken",
};
const result = {human_review_required:true,limitations:"Geen bedragen vastgesteld",findings:[finding]};
describe("market impact proposal contract",()=>{
  it("only sends the explicit projection",()=>{
    const parsed=marketImpactRequestSchema.parse(request);
    expect(marketImpactProviderInput(parsed)).toEqual({source:request.source,context_kind:"maintenance",candidates:request.candidates});
    expect(validateMarketImpactResult(parsed,result)).toEqual(result);
  });
  it("rejects unknown context, duplicate references and unexpected private fields",()=>{
    for(const input of [
      {...request,context_share_confirmed:false},
      {...request,projectId:"42"},
      {...request,candidates:[{...request.candidates[0],id:"123"}]},
      {...request,candidates:[{...request.candidates[0],kind:"line"}]},
      {...request,candidates:[...request.candidates,...request.candidates]},
      {...request,source:{...request.source,summary:"x".repeat(2001)}},
    ]) expect(marketImpactRequestSchema.safeParse(input).success).toBe(false);
  });
  it("blocks unbound/duplicate references and action or financial fields",()=>{
    const parsed=marketImpactRequestSchema.parse(request);
    for(const output of [
      {...result,human_review_required:false},
      {...result,findings:[{...finding,ref:"r2"}]},
      {...result,findings:[finding,finding]},
      {...result,findings:[{...finding,amount_cents:10000}]},
      {...result,action:"apply"},
    ]) expect(()=>validateMarketImpactResult(parsed,output)).toThrow();
  });
});
