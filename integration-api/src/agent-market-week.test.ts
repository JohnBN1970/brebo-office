import {describe,it,expect} from "vitest";
import {extractMarketWeekResult,marketWeekRequestSchema,marketWeekStart} from "./agent-market-week";
const request=marketWeekRequestSchema.parse({kind:"market_week_research",week_end:"2026-12-14",public_scope_confirmed:true});
const line="materiaal | 2026-12-10 | meting | Fictieve prijswaarneming | Onderhoudsraming toetsen | Mogelijk hoger | Onbekend | Geen bewijs | Levertermijn toetsen | Vraag actuele offerte | Geen onderhoudsindex vastgesteld";
const citation={type:"url_citation",url:"https://www.cbs.nl/nl-nl/nieuws/voorbeeld",title:"CI bron",start_index:0,end_index:line.length};
const raw=(text:string,annotations:unknown[],calls=1)=>({status:"completed",output:[
  ...Array.from({length:calls},()=>({type:"web_search_call",status:"completed",action:{type:"search"}})),
  {type:"message",status:"completed",role:"assistant",content:[{type:"output_text",text,annotations}]}
]});
describe("public weekly sector research",()=>{
  it("only accepts fixed dated public scope",()=>{
    expect(marketWeekStart(request.week_end)).toBe("2026-12-07");
    for(const input of [{...request,projectId:"42"},{...request,question:"private"},{...request,week_end:"2026-12-13"},{...request,week_end:"2026-02-30"},{...request,public_scope_confirmed:false}])
      expect(marketWeekRequestSchema.safeParse(input).success).toBe(false);
  });
  it("binds a dated development to an actual tool annotation",()=>{
    const result=extractMarketWeekResult(request,raw(line,[citation]));
    expect(result.items[0]!.sources).toEqual([{url:citation.url,title:citation.title}]);
    expect(result.items[0]!.reserve).toBe("Mogelijk hoger");
    expect(result.human_review_required).toBe(true);
    expect(extractMarketWeekResult(request,raw(line,[])).items).toEqual([]);
  });
  it("rejects invented or unbound citations, old dates, unsupported definitive law and oversized research",()=>{
    for(const candidate of [
      raw(line,[{...citation,url:"https://cbs.nl.evil.example/news"}]),
      raw(line,[{...citation,url:"https://www.cbs.nl/"}]),
      raw(line+"\n"+line,[citation]),
      raw(line.replace("2026-12-10","2026-12-01"),[citation]),
      raw(line.replace("2026-12-10","2026-12-14"),[citation]),
      raw(line.replace("meting","regel "),[citation]),
      raw(line,[{...citation,end_index:line.length+1}]),
      raw(line,[citation],5),
      raw(line,[citation],0),
    ]) expect(()=>extractMarketWeekResult(request,candidate)).toThrow();
  });
});
