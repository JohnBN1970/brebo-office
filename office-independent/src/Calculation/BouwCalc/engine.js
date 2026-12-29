import M from 'mdb-reader';
import {Buffer} from 'buffer';
const round=n=>Math.sign(n)*Math.round((Math.abs(n)+1e-9)*100)/100;
const need=(b,s)=>{if(!b)throw Error(s)};
const close=(a,b)=>a!=null&&b!=null&&Math.abs(round(a)-round(b))<.001;
const parts=['loon','materiaal','materieel','onderaanneming','stelpost'];
import {calc} from './wpmodel.js';
export function read(bytes, preview){
 need(bytes.byteLength>0&&bytes.byteLength<=16777216,'Kies een .calc-bestand van maximaal 16 MB.');
 let db=new M(Buffer.from(bytes));function table(n){let t=db.getTable(n);need(t.rowCount<5000,'Te veel regels');return t.getData()}
 let specs=table('dbspecs');need(specs.length>0&&specs.every(r=>r.versie==29),'Onbekende databaseversie. Alleen WpCalc 29 is getest.');
 let headers=table('calculaties'),a=headers[0],data=table('data'),t=table('staart').sort((a,b)=>a.volgnr-b.volgnr),hours=table('uren'),rates=table('tarieven');
 need(a&&headers.every(r=>['docnr','totaaluren','totaalexclbtw','totaalinclbtw','btwhoog'].every(k=>r[k]===a[k])),'Meerdere verschillende calculatiekoppen in de bron.');
 let d={v:29,doc:a.docnr,h:a.totaaluren,e:a.totaalexclbtw,i:a.totaalinclbtw,heads:headers.length,docs:[...new Set(data.map(r=>r.docnr))],rows:[],tail:[]};
 need(a.btwhoog===.21&&data.every(r=>r.rectype!==0||r.btwcode===2),'Afwijkende btw-verdeling. Controleer het bronbestand.');
 need(data.length>0&&data.length<=250&&new Set(data.map(r=>r.recnr)).size===data.length,'Geen regels, dubbele regels of meer dan 250 regels.');
 data.sort((a,b)=>a.groep-b.groep||a.paragraaf-b.paragraaf||a.volgnr-b.volgnr||a.recnr-b.recnr);
 for(let x of data){
 let priced=x.rectype===0&&x.aantal!=null&&x.kosteneh!=null,skip=x.rectype===0&&!priced&&(x.prijs||x.norm);
 let k=({8:'Hoofdstuk',4:'Paragraaf',5:'Paragraaf',16:'Subtotaal',0:priced?(x.prijs<0?'Minderwerk':x.stelpost?'Stelpost':'Normaal'):skip?'Verdisconteerd':x.memotekst?'Notitie':'Tekst'})[x.rectype];
 need(k,'Onbekend regeltype '+x.rectype);
 let r={id:x.recnr,g:String(x.groep).padStart(2,'0'),b:[8,16].includes(x.rectype)?'':String(x.paragraaf),k,s:x.omschrijving||x.memotekst||(k==='Subtotaal'?'Subtotaal hoofdstuk':''),u:x.eenheid||'',q:x.aantal||0,n:x.norm||0,t:0,p:x.prijs||0,c:x.stelpost?4:x.onderaanneming?3:x.materieel?2:1,code:x.tariefgroep||'',type:x.rectype};
 if(priced){
 need(x.wfa===1&&x.wfm===1&&!x.tarief&&!x.procent&&r.q>0&&r.n>=0&&!(r.p<0&&r.n)&&[x.materieel,x.stelpost,x.onderaanneming].filter(Boolean).length<2,'Afwijkende calculatieregel '+x.recnr);
 if(r.n){let found=rates.filter(y=>y.tariefgroep===r.code&&y.uurtarief);need(found.length===1&&found[0].tarief>0,'Onbekend arbeidstarief');r.t=found[0].tarief}
 need(Math.abs(r.n*r.t+r.p-x.kosteneh)<.00001,'Afwijkende eenheidsprijs op regel '+x.recnr);
 if(r.p<0){r.q=-r.q;r.p=-r.p}
 }
 d.rows.push(r)
 }
 let direct=t.filter(x=>x.itemtype===32);need(direct.length===1,'Totaal kolommen ontbreekt.');d.direct=round(direct[0].totaal);
 for(let x of t){
 need([1,4,8,32,64,128,256,512].includes(x.itemtype),'Onbekende staartpost');
 if([1,8].includes(x.itemtype)){
 let keys=parts.flatMap((k,i)=>x[k]!=null?[i]:[]);
 d.tail.push({type:x.itemtype,s:x.omschrijving||'',keys,p:x.percentage||0})
 }}
 let z=calc(d);need(z.sums.every((v,i)=>close(v,direct[0][parts[i]]||0))&&close(z.direct,d.direct),'Kosten per kostensoort sluiten niet aan.');
 need(close(z.h,d.h)&&hours.some(x=>!x.tariefgroep&&close(x.aantal,d.h)),'Verschil in de bronuren.');
 need(z.tail.every((x,j)=>close(x.amount,t.filter(y=>[1,8].includes(y.itemtype))[j].subtotaal)),'Verschil op een staartregel.');
 need(close(z.e,d.e)&&close(z.i,d.i)&&[64,128].every((v,j)=>t.some(x=>x.itemtype===v&&close(x.totaal,j?d.i:d.e))),'De verkoopbedragen sluiten niet aan.');
 if(preview){
  const key=k=>[...new Set(headers.map(h=>String(h[k]??'').trim()).filter(Boolean))].join(' / ');
  Object.assign(preview,{title:key('calculatietitel')||key('onderwerp'),client:key('naam'),quote:key('offertenr')});
 }
 return d
}
