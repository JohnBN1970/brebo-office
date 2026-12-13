import { z } from "zod";

export const innovationCategories = ["product","material","process","software","sustainability","commercial","cost","safety","other"] as const;
const safeText = (limit: number, min=1) => z.string().min(min).max(limit).refine(t =>
  t.trim()===t && new TextEncoder().encode(t).byteLength<=limit && !/[\u0000-\u001f\u007f]/.test(t));

/** Signed Office server verifies its authenticated administrator, revision and explicit public scope. */
export const innovationFeasibilityRequestSchema = z.object({
  kind: z.literal("innovation_feasibility"),
  category: z.enum(innovationCategories),
  question: safeText(300,10),
  questionSha256: z.string().regex(/^[a-f0-9]{64}$/),
  public_scope_confirmed: z.literal(true),
}).strict();

const criterion = z.object({
  hypothesis: safeText(85),
  counterpoint: safeText(80),
  verification: safeText(95),
}).strict();

// Fixed complete criterion set. No source URL, verified fact, GO or executable tool is part of the contract.
export const innovationFeasibilityResultSchema = z.object({
  criteria: z.object({
    technical: criterion, alternatives_market: criterion, businesscase: criterion,
    regulation: criterion, ip: criterion, subsidy: criterion, environment: criterion,
    partners: criterion, risk: criterion, pilot: criterion,
  }).strict(),
  human_review_required: z.literal(true),
}).strict();
export type InnovationFeasibilityRequest = z.infer<typeof innovationFeasibilityRequestSchema>;
export type InnovationFeasibilityResult = z.infer<typeof innovationFeasibilityResultSchema>;


// Public web research is a separate, explicitly authorized request, not the existing hypothesis proposal.
export const innovationResearchCriteria = ["overview","technical","alternatives_market","businesscase","regulation","ip","subsidy","environment","partners","risk","pilot"] as const;
export const innovationWebRequestSchema = innovationFeasibilityRequestSchema.extend({
  kind: z.literal("innovation_web_research"),
  criterion: z.enum(innovationResearchCriteria),
}).strict();
export type InnovationWebRequest = z.infer<typeof innovationWebRequestSchema>;
export const innovationWebLabels: Record<InnovationWebRequest["criterion"],string> = {
  overview:"Eerste brede scan van alle tien criteria",technical:"Techniek",alternatives_market:"Alternatieven en markt",
  businesscase:"Kosten en businesscase",regulation:"Regelgeving en certificering",ip:"Intellectueel eigendom",
  subsidy:"Subsidies",environment:"Milieu en circulariteit",partners:"Partners en capaciteit",
  risk:"Risico en tegenbewijs",pilot:"Kleinste toetsbare proef",
};
export type InnovationWebResult = {
  status:"sources_found"|"no_sources";
  segments:Array<{text:string; citations:number[]}>;
  sources:Array<{url:string; title:string}>;
};
export const INNOVATION_NO_SOURCES = "Geen bruikbare bronverwijzing ontvangen. De onderzoeksvraag blijft onbeantwoord; handmatige broncontrole is nodig.";
// A deliberately bounded usage reservation, not a monetary cost estimate or provider billing guarantee.
export const INNOVATION_WEB_MAX_CALLS = 2;
export const INNOVATION_WEB_EXTRA_RESERVATION = 12000;
const encoder = new TextEncoder();
const record = (value:unknown):value is Record<string,unknown> => !!value && typeof value==="object" && !Array.isArray(value);
function sourceUrl(value:unknown):value is string {
  if(typeof value!=="string"||encoder.encode(value).byteLength>320||!/^https:\/\/[^\s\x00-\x1f\x7f]+$/u.test(value))return false;
  try {
    const url=new URL(value);
    return url.protocol==="https:"&&!url.username&&!url.password&&!url.port&&/^[a-z0-9.-]+\.[a-z]{2,}$/i.test(url.hostname)
      && !/[\\]/.test(value);
  }catch{return false;}
}
function sourceTitle(value:unknown):string|null {
  if(typeof value!=="string")return null;
  let title="";
  for(const char of value.replace(/[\x00-\x1f\x7f]/g," ").trim()){
    if(encoder.encode(title+char).byteLength>100)break;
    title+=char;
  }
  return title.trim()||null;
}
/** Only tool-produced citation annotations can become source links; model-written URLs are never trusted.
 * This confirms a retrieval reference, not the truth, relevance or legal applicability of a claim. */
export function extractInnovationWebResult(raw:unknown):InnovationWebResult {
  const fail=():never=>{throw new Error("Unconfirmed web research response");};
  if(!record(raw)||raw.status!=="completed"||!Array.isArray(raw.output))return fail();
  const items=raw.output;
  if(items.some(x=>!record(x)||!["message","reasoning","web_search_call"].includes(String(x.type))))return fail();
  const searches=items.filter(x=>x.type==="web_search_call");
  if(searches.length<1||searches.length>INNOVATION_WEB_MAX_CALLS||
    searches.some(x=>x.status!=="completed")||!searches.some(x=>record(x.action)&&x.action.type==="search"))return fail();
  const messages=items.filter(x=>x.type==="message");
  if(messages.length!==1||messages[0].status!=="completed"||messages[0].role!=="assistant"||!Array.isArray(messages[0].content))return fail();
  const contents=messages[0].content;
  if(contents.length!==1||!record(contents[0])||contents[0].type!=="output_text")return fail();
  const item=contents[0];
  if(typeof item.text!=="string"||!Array.isArray(item.annotations))return fail();
  // No unsupported generated text is returned as research when retrieval has no usable citations.
  if(item.annotations.length===0)return {status:"no_sources",segments:[{text:INNOVATION_NO_SOURCES,citations:[]}],sources:[]};
  const text=item.text;
  // Restrict to BMP characters so Unicode code-point and UTF-16 offsets cannot diverge.
  if(!text.trim()||encoder.encode(text).byteLength>1800||Array.from(text).length!==text.length||
    /[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/.test(text)||item.annotations.length>12)return fail();
  const sources:InnovationWebResult["sources"]=[];
  const ends=new Map<number,Set<number>>();
  for(const a of item.annotations){
    if(!record(a)||a.type!=="url_citation"||!sourceUrl(a.url)||typeof a.start_index!=="number"||
      typeof a.end_index!=="number"||!Number.isInteger(a.start_index)||!Number.isInteger(a.end_index)||
      a.start_index<0||a.end_index<=a.start_index||a.end_index>text.length)return fail();
    const title=sourceTitle(a.title);if(!title)return fail();
    const url=a.url;
    let id=sources.findIndex(s=>s.url===url)+1;
    if(id===0){if(sources.length>=3)return fail();sources.push({url,title});id=sources.length;}
    if(!ends.has(a.end_index))ends.set(a.end_index,new Set());
    ends.get(a.end_index)!.add(id);
  }
  const segments:InnovationWebResult["segments"]=[];
  let start=0;
  for(const end of [...ends.keys()].sort((a,b)=>a-b)){
    segments.push({text:text.slice(start,end),citations:[...ends.get(end)!].sort((a,b)=>a-b)});
    start=end;
  }
  if(start<text.length)segments.push({text:text.slice(start),citations:[]});
  return {status:"sources_found",segments,sources};
}
