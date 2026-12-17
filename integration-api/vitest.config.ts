import { cloudflareTest } from "@cloudflare/vitest-pool-workers";
import { defineConfig } from "vitest/config";

export default defineConfig({
  plugins: [
    cloudflareTest({
        // All provider responses in this suite are fictitious outboundService fixtures.
        remoteBindings: false,
        wrangler: { configPath: "./wrangler.jsonc" },
        miniflare: {
          bindings: {
            OPENAI_API_KEY: "test-openai-key",
            BREBO_SHARED_SECRET: "test-shared-secret-with-sufficient-length",
            // Allow normal fixture transport under concurrent CI load; timeout case deliberately exceeds this.
            OPENAI_TIMEOUT_MS: "1000",
          },
          outboundService: async (request) => {
            const payload: unknown = await request.json();
            const userText = extractUserText(payload);
            if (userText.includes("Timeout")) {
              await new Promise((resolve) => setTimeout(resolve, 2000));
            }
            if (!isPrivacySafeProviderRequest(payload)) {
              return Response.json({ error: "unsafe provider request" }, { status: 400 });
            }
            if(payload && typeof payload==="object" && "tools" in payload){
              const p=payload as {tools:unknown;tool_choice?:string;max_tool_calls?:number;max_output_tokens?:number};
              const selected=JSON.parse(userText);
              const prompt=extractPromptText(payload,0);
              if(Object.prototype.hasOwnProperty.call(selected,"start_date")){
                // Exercise the real signed Worker and provider client, never a live AI provider in CI.
                const domains=["cbs.nl","iplo.nl","rvo.nl","overheid.nl","officielebekendmakingen.nl","rijksoverheid.nl","eib.nl","bouwendnederland.nl","onderhoudnl.nl","tno.nl","cao-bouw-infra.nl"];
                if(Object.keys(selected).join(",")!=="start_date,end_date_exclusive"||
                  typeof selected.start_date!=="string"||typeof selected.end_date_exclusive!=="string"||
                  new Date(selected.start_date+"T00:00:00Z").getTime()+604800000!==new Date(selected.end_date_exclusive+"T00:00:00Z").getTime()||
                  JSON.stringify(p.tools)!==JSON.stringify([{type:"web_search",external_web_access:true,filters:{allowed_domains:domains}}])||
                  p.tool_choice!=="required"||p.max_tool_calls!==4||!p.max_output_tokens||p.max_output_tokens>4000||
                  !["regelgeving","onderhoudstechniek","materiaalprijzen","arbeidskosten","MJOP-reservering","levensduur","kwaliteit","uitvoerbaarheid"].every(term=>prompt.includes(term)))
                    return Response.json({error:"unexpected weekly public research contract"},{status:400});
                if(selected.end_date_exclusive==="2026-11-16"){
                  await new Promise(resolve=>setTimeout(resolve,2000));
                }
                if(selected.end_date_exclusive==="2026-11-23")return Response.json({error:"fixture unavailable"},{status:503});
                const published=new Date(selected.start_date+"T00:00:00Z");published.setUTCDate(published.getUTCDate()+2);
                const line="materiaal | "+published.toISOString().slice(0,10)+" | meting | Fictieve prijswaarneming | Onderhoudsraming toetsen | Mogelijk hoger | Onbekend | Geen bewijs | Levertermijn toetsen | Vraag actuele offerte | Geen onderhoudsindex vastgesteld";
                const annotations=selected.end_date_exclusive==="2026-12-07"?[]:[{type:"url_citation",start_index:0,end_index:line.length,
                  url:selected.end_date_exclusive==="2026-11-30"?"https://www.cbs.nl.evil.example/news":"https://www.cbs.nl/nl-nl/nieuws/voorbeeld",title:"Fictieve CI-bron"}];
                return Response.json({status:"completed",output:[
                  {type:"web_search_call",status:"completed",action:{type:"search"}},
                  {type:"message",role:"assistant",status:"completed",content:[{type:"output_text",text:line,annotations}]}
                ]});
              }
              const criteria=["1. Techniek","2. Alternatieven en markt","3. Kosten en businesscase","4. Regelgeving en certificering",
                "5. Intellectueel eigendom","6. Subsidies","7. Milieu en circulariteit","8. Partners en capaciteit",
                "9. Risico en tegenbewijs","10. Kleinste toetsbare proef"];
              if(!criteria.every(label=>prompt.includes(label))||!prompt.includes("nog te onderzoeken")||!prompt.includes("markdownlinks"))
                return Response.json({error:"incomplete fixed public criteria or citation guidance"},{status:400});
              if(JSON.stringify(p.tools)!==JSON.stringify([{type:"web_search",external_web_access:true}])||
                p.tool_choice!=="required"||p.max_tool_calls!==2||!p.max_output_tokens||p.max_output_tokens>2000||
                Object.keys(selected).join(",")!=="category,question,criterion"||
                typeof selected.question!=="string"||typeof selected.category!=="string"||typeof selected.criterion!=="string")
                return Response.json({error:"unexpected research context"},{status:400});
              const answer="Fictieve bronbevinding. Tegenbewijs en vervolgproef nog te beoordelen.";
              const annotations=selected.question.includes("Zonderbron")?[]:[
                {type:"url_citation",start_index:0,end_index:selected.question.includes("Ongeldigeindex")?10000:22,url:selected.question.includes("Ongeldigebron")?"javascript:alert(1)":"https://example.org/research",title:"Fictieve bron"},
              ];
              const output=[
                {type:"web_search_call",status:"completed",action:{type:"search"}},
                {type:"message",role:"assistant",status:"completed",content:[{type:"output_text",text:answer,annotations}]}
              ];
              if(selected.question.includes("Zonderzoekactie"))output.shift();
              return Response.json({status:"completed",output});
            }
            const agent = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_agent_proposal";
            const vision = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_maintenance_photo_observation";
            const editorial = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_maintenance_text";
            const mailRead = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_mail_read";
            const innovation = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_innovation_feasibility";
            if(innovation){const selected=JSON.parse(userText);if(Object.keys(selected).join(",")!=="category,question"||typeof selected.question!=="string"||typeof selected.category!=="string")return Response.json({error:"unexpected innovation context"},{status:400});}
            if(mailRead){const selected=JSON.parse(userText);if(Object.keys(selected).join(",")!=="sourceText,sourceTruncated"||typeof selected.sourceText!=="string"||typeof selected.sourceTruncated!=="boolean")return Response.json({error:"unexpected mail context"},{status:400});}
            if(editorial){const selected=JSON.parse(userText);if(Object.keys(selected).join(",")!=="text"||typeof selected.text!=="string")return Response.json({error:"unexpected context"},{status:400});}
            if (vision && (!JSON.stringify(payload).includes('"type":"input_image"') || !JSON.stringify(payload).includes("data:image/jpeg;base64,"))) {
              return Response.json({ error: "missing photo" }, { status: 400 });
            }
            const language = (payload as { text?: { format?: { name?: string } } })?.text?.format?.name === "brebo_onsite_language";
            const languageSource = language ? (JSON.parse(userText) as {text:string}).text : "";
            const output = userText.includes("Providerfout")
              ? {}
              : mailRead ? { intent:"invoice",summary:"Fictieve factuur ter controle.",evidence:"Factuurnummer 123456",confidence:0.91,human_review_required:true,invoiceFields:{supplier:{value:"Verzonnen leverancier",evidence:"Verzonnen leverancier"},invoice_number:{value:"123456",evidence:"Factuurnummer 123456"},invoice_date:null,amount_ex_vat:null,vat_amount:null,amount_inc_vat:{value:"121,00",evidence:"Totaal incl. BTW: 121,00"},iban:null} }
              : innovation ? { criteria:Object.fromEntries(["technical","alternatives_market","businesscase","regulation","ip","subsidy","environment","partners","risk","pilot"].map(key=>[key,{hypothesis:"Fictieve aanname.",counterpoint:"Fictief tegenargument.",verification:"Meet de proef en toets de grens."}])),human_review_required:true }
              : editorial ? { text:"Professionele fictieve toelichting.",human_review_required:true }
              : vision ? { summary: "Fictieve foto-observatie.", observations: [{ building_part: "Kozijn", visible_evidence: "Verflaag lokaal beschadigd", possible_defect: "Aantasting verflaag", suggested_follow_up: "Ter plaatse controleren" }], limitations: ["Geen verborgen gebreken vastgesteld"], human_review_required: true }
              : language ? {status:"translated",detected_language:"pl",translated_text:languageSource.startsWith("OnSiteLengthFixture ") ? languageSource.replace("Wymiar","Maat") : "Maat 1200 mm",warning:null}
              : agent ? { text: "Controleer dit fictieve voorstel.", suggestedTools: [],
                  calculationProposals: [{ line_id: "frame", field: "quantity", proposed_value: "17.0000", reason: "Fictieve broncontrole", source_refs: ["calculation-line:frame"] }], recipeProposals: [] }
              : {
                  classification: "test",
                  summary: "Fictieve testanalyse.",
                  decisions: [],
                  risks: [],
                  suggested_actions: ["Menselijk controleren"],
                  confidence: 95,
                  human_review_required: true,
                };
            return Response.json({
              output: [{ content: [{ type: "output_text", text: JSON.stringify(output) }] }],
            });
          },
        },
    }),
  ],
});

function extractUserText(value: unknown): string {return extractPromptText(value,1);}

function extractPromptText(value: unknown,index:number): string {
  if (!value || typeof value !== "object" || !("input" in value) || !Array.isArray(value.input)) return "";
  const user = value.input[index];
  if (!user || typeof user !== "object" || !("content" in user) || !Array.isArray(user.content)) return "";
  const item = user.content[0];
  return item && typeof item === "object" && "text" in item && typeof item.text === "string"
    ? item.text
    : "";
}

function isPrivacySafeProviderRequest(value: unknown): boolean {
  return Boolean(value && typeof value === "object" && "store" in value && value.store === false);
}
