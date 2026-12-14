import { z } from "zod";

// Fixed public-sector task. Never accept a free-form question, internal IDs or dossier text.
export const MARKET_WEEK_DOMAINS = ["cbs.nl","iplo.nl","rvo.nl","overheid.nl","officielebekendmakingen.nl","rijksoverheid.nl","eib.nl","bouwendnederland.nl","onderhoudnl.nl","tno.nl","cao-bouw-infra.nl"] as const;
export const MARKET_WEEK_MAX_CALLS = 4;
export const MARKET_WEEK_RESERVATION = 24000;
const encoder = new TextEncoder();
const record=(v:unknown):v is Record<string,unknown>=>!!v&&typeof v==="object"&&!Array.isArray(v);
function validDate(v:string):boolean{
  if(!/^\d{4}-\d{2}-\d{2}$/.test(v))return false;
  const d=new Date(v+"T00:00:00Z");
  return Number.isFinite(d.getTime())&&d.toISOString().slice(0,10)===v;
}
export const marketWeekRequestSchema=z.object({
  kind:z.literal("market_week_research"),
  week_end:z.string().refine(v=>validDate(v)&&new Date(v+"T00:00:00Z").getUTCDay()===1),
  public_scope_confirmed:z.literal(true),
}).strict();
export type MarketWeekRequest=z.infer<typeof marketWeekRequestSchema>;
export const marketWeekCategories=["regelgeving","techniek","materiaal","arbeid"] as const;
export const marketWeekClassifications=["voorstel","regel","meting","prognose","techniek","informatie","onzeker"] as const;
export type MarketWeekSource={url:string;title:string};
export type MarketWeekItem={category:string;publication_date:string;classification:string;summary:string;relevance:string;reserve:string;lifespan:string;quality:string;execution:string;action:string;uncertainty:string;sources:MarketWeekSource[]};
export type MarketWeekResult={status:"sources_found"|"no_sources";human_review_required:true;search_calls:number;items:MarketWeekItem[]};
export function marketWeekStart(week:string):string{
  const d=new Date(week+"T00:00:00Z");d.setUTCDate(d.getUTCDate()-7);return d.toISOString().slice(0,10);
}
function source(raw:Record<string,unknown>):MarketWeekSource|null{
  if(typeof raw.url!=="string"||typeof raw.title!=="string"||encoder.encode(raw.url).byteLength>1000||
    !/^https:\/\/[^\s\x00-\x1f\x7f\\]+$/u.test(raw.url))return null;
  try{
    const u=new URL(raw.url);
    if(u.protocol!=="https:"||u.username||u.password||u.port||u.pathname==="/"||
       !MARKET_WEEK_DOMAINS.some(d=>u.hostname===d||u.hostname.endsWith("."+d)))return null;
  }catch{return null;}
  const title=raw.title.replace(/[\x00-\x1f\x7f]/g," ").trim();
  if(!title||encoder.encode(title).byteLength>300)return null;
  return {url:raw.url,title};
}
const official=(s:MarketWeekSource):boolean=>{
  const host=new URL(s.url).hostname;
  return host==="wetten.overheid.nl"||host==="zoek.officielebekendmakingen.nl"||
    host==="officielebekendmakingen.nl"||host==="www.officielebekendmakingen.nl"||host==="lokaleregelgeving.overheid.nl";
};
/** A citation proves a retrieval reference, not that every claim or claimed date is correct.
 * Each accepted development must have an actual annotation on its own line. No generated links.
 */
export function extractMarketWeekResult(request:MarketWeekRequest,raw:unknown):MarketWeekResult{
  const fail=():never=>{throw new Error("Unconfirmed market research response");};
  if(!record(raw)||raw.status!=="completed"||!Array.isArray(raw.output))return fail();
  const output=raw.output;
  if(output.some(x=>!record(x)||!["message","reasoning","web_search_call"].includes(String(x.type))))return fail();
  const searches=output.filter(x=>x.type==="web_search_call");
  if(searches.length<1||searches.length>MARKET_WEEK_MAX_CALLS||searches.some(x=>x.status!=="completed")||
     !searches.some(x=>record(x.action)&&x.action.type==="search"))return fail();
  const messages=output.filter(x=>x.type==="message");
  if(messages.length!==1||messages[0].status!=="completed"||messages[0].role!=="assistant"||!Array.isArray(messages[0].content))return fail();
  const contents=messages[0].content;
  if(contents.length!==1||!record(contents[0])||contents[0].type!=="output_text")return fail();
  const part=contents[0];
  if(typeof part.text!=="string"||!Array.isArray(part.annotations))return fail();
  if(part.annotations.length===0)return {status:"no_sources",human_review_required:true,search_calls:searches.length,items:[]};
  const text=part.text;
  if(!text.trim()||encoder.encode(text).byteLength>12000||Array.from(text).length!==text.length||
      /[\x00-\x09\x0b-\x1f\x7f]/.test(text)||part.annotations.length>30)return fail();
  const annotations=part.annotations.map((a:unknown)=>{
    if(!record(a)||a.type!=="url_citation"||typeof a.start_index!=="number"||typeof a.end_index!=="number"||
      !Number.isInteger(a.start_index)||!Number.isInteger(a.end_index)||a.start_index<0||a.end_index<=a.start_index||a.end_index>text.length)return fail();
    const s=source(a);if(!s)return fail();return {start:a.start_index,end:a.end_index,source:s};
  });
  const result:MarketWeekItem[]=[];let offset=0,used=0;
  const identities=new Set<string>();
  for(const rawLine of text.split("\n")){
    const start=offset,end=offset+rawLine.length;offset=end+1;
    if(!rawLine.trim())continue;
    const refs=annotations.filter(a=>a.start>=start&&a.end<=end);
    used+=refs.length;
    const sources=[...new Map(refs.map(a=>[a.source.url,a.source])).values()];
    if(sources.length<1||sources.length>3||result.length>=5)return fail();
    // Some providers render their own inline markdown citation. Remove only links backed by
    // an annotation on this line; all other model-authored URL text is rejected below.
    const line=rawLine.replace(/\[[^\]\n]*\]\((https:\/\/[^)\s]+)\)/g,(match,url:string)=>sources.some(s=>s.url===url)?"":match).trim();
    if(/https?:\/\/|www\./i.test(line))return fail();
    const fields=line.split("|").map(s=>s.trim());
    if(fields.length!==11||fields.some(s=>!s||encoder.encode(s).byteLength>350))return fail();
    // Length and all eleven nonempty, bounded fields were checked immediately above.
    const [category,publication_date,classification,summary,relevance,reserve,lifespan,quality,execution,action,uncertainty]=fields as [string,string,string,string,string,string,string,string,string,string,string];
    // Date-only evidence: Monday publications go in the following edition, as in the feed monitor.
    if(!marketWeekCategories.some(v=>v===category)||!marketWeekClassifications.some(v=>v===classification)||
      !validDate(publication_date)||publication_date<marketWeekStart(request.week_end)||publication_date>=request.week_end||
      (classification==="regel"&&!sources.some(official)))return fail();
    const identity=summary.toLocaleLowerCase("nl-NL");
    if(identities.has(identity))return fail();identities.add(identity);
    result.push({category,publication_date,classification,summary,relevance,reserve,lifespan,quality,execution,action,uncertainty,sources});
  }
  if(!result.length||used!==annotations.length)return fail();
  return {status:"sources_found",human_review_required:true,search_calls:searches.length,items:result};
}
