import M from 'mdb-reader';
import {Buffer} from 'buffer';
export const names={calculaties:'Calculatiekop',data:'Calculatieregels',staart:'Staartblad',uren:'Uren',tarieven:'Tarieven',uittrekstaten:'Uittrekstaten',teksten:'Teksten',valuta:'Valuta',dbspecs:'Bestandsversie'};
export const types=['long','integer','text','memo','datetime','double','boolean'];
const check=(x,msg)=>{if(!x)throw Error(msg)};
function typed(x,type) {
 if(x===null)return null;
 if(type==='datetime'){check(x instanceof Date&&Number.isFinite(x.valueOf()),'Afwijkende datum in bron');return x.toISOString()}
 check(typeof x===(type==='boolean'?'boolean':['memo','text'].includes(type)?'string':'number'),'Afwijkende veldwaarde');
 if(typeof x==='number')check(Number.isFinite(x),'Afwijkende getalwaarde');
 return x;
}
export function tables(db) {
 let out=[],size=0;
 const set=db.getTableNames();
 check(Object.keys(names).every(n=>set.includes(n)),'Onbekende bestandsindeling. Niet alle WpCalc-tabellen zijn aanwezig.');
 for(const n of set){
  const t=db.getTable(n),columns=t.getColumns();
  check(columns.length>0&&columns.every(c=>types.includes(c.type))&&new Set(columns.map(c=>c.name)).size===columns.length,'Onbekend veldtype of dubbele veldnaam in '+n);
  check(t.rowCount<5000&&t.rowCount*columns.length<450000,'Te veel gegevens in '+n);
  const fields=columns.map(c=>[c.name,c.type]);
  const rows=t.getData().map(row=>columns.map(c=>typed(row[c.name],c.type)));
  check(rows.length===t.rowCount,'Afwijkend aantal rijen in '+n);
  size+=JSON.stringify(rows).length;
  check(size<8000000,'Te veel brongegevens voor deze import');
  out.push({name:n,fields,rows});
 }
 return out;
}
async function convert(bytes,encode){
 const ctor=encode?CompressionStream:DecompressionStream;
 const rd=new Blob([bytes]).stream().pipeThrough(new ctor('gzip')).getReader();
 const a=[];let n=0;
 for(;;){const {done,value}=await rd.read();if(done)break;n+=value.length;
 if(n>(encode?44500:12000000)){await rd.cancel();throw Error('Te veel brongegevens voor deze import. Niets is ingekort.')}
 a.push(value)}
 return new Uint8Array(await new Blob(a).arrayBuffer());
}
export async function pack(sheets,filename) {
 const json=JSON.stringify(sheets),bytes=new TextEncoder().encode(json);
 const compressed=await convert(bytes,true);
 const wp={schema:1,format:'gzip+base64',filename,fields:sheets.reduce((n,t)=>n+t.fields.length,0),records:sheets.reduce((n,t)=>n+t.rows.length,0),content:Buffer.from(compressed).toString('base64')};
 const restored=await unpack(wp);
 check(JSON.stringify(restored)===json,'Afwijking bij broncontrole');
 return wp;
}
export async function unpack(wp) {
 check(wp.schema===1&&wp.format==='gzip+base64'&&wp.content.length<60000,'Onbekende versie van het bronarchief');
 const tables=JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(await convert(Buffer.from(wp.content,'base64'),false)));
 check(Array.isArray(tables)&&tables.every(t=>typeof t.name==='string'&&Array.isArray(t.fields)&&Array.isArray(t.rows)&&t.rows.every(r=>Array.isArray(r)&&r.length===t.fields.length)),'Afwijkende bronstructuur');
 check(wp.fields===tables.reduce((n,t)=>n+t.fields.length,0)&&wp.records===tables.reduce((n,t)=>n+t.rows.length,0),'Afwijkende telling bronarchief');
 return tables;
}
export function original(bytes) {return tables(new M(Buffer.from(bytes)))}
