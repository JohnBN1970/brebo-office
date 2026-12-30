(function(){
"use strict";
// new
const manualRates={A:47.50,B:53,C:78};
function manualLine(id,g,b,k){
 return {id,g,b,k,s:k==='Hoofdstuk'?'Nieuw hoofdstuk':k==='Paragraaf'?'Nieuwe paragraaf':'',u:k==='Normaal'?'st':'',q:k==='Normaal'?1:0,n:0,t:0,p:0,c:1,code:'A',type:k==='Hoofdstuk'?8:k==='Paragraaf'?4:0};
}
function blank(){
 return {v:29,herkomst:'Handmatig',doc:0,docs:[],heads:0,rows:[manualLine(1,'01','','Hoofdstuk'),manualLine(2,'01','1','Normaal')],tail:[
 {type:1,s:'Bouwplaatskosten',keys:[0,1,2,3,4],p:0},
 {type:8,s:'Algemene kosten',keys:[],p:0},
 {type:8,s:'Risico',keys:[],p:0},
 {type:8,s:'Winst',keys:[],p:0}
 ],direct:0,h:0,e:0,i:0}
}

// outline
// Only the view uses these indices. Keep them out of the document and its revisions.
function outline(rows){
 const nodes=rows.map(r=>({key:r.k+':'+r.id,parents:[],size:0}));
 let stack=[];
 for(const [i,r] of rows.entries()){
  if(r.k==='Hoofdstuk')stack=[];
  else if(r.k==='Paragraaf'){
   const level=String(r.b).split('.').length;
   stack=stack.filter(j=>rows[j].k==='Hoofdstuk'||String(rows[j].b).split('.').length<level)
  }
  nodes[i].parents=stack.filter(j=>rows[j].g===r.g&&(rows[j].k==='Hoofdstuk'||
    (r.b&&(r.b===rows[j].b||r.b.startsWith(rows[j].b+'.')))));
  for(const p of nodes[i].parents)nodes[p].size++;
  if(r.k==='Hoofdstuk'||r.k==='Paragraaf')stack.push(i)
 }
 return nodes
}

function shownRows(rows,nodes,folded,query){
 const q=query.toLowerCase().trim();
 if(!q)return nodes.map(n=>!n.parents.some(p=>folded.has(nodes[p].key)));
 // Search temporarily reveals matching lines together with their heading path.
 const shown=rows.map(()=>false);
 rows.forEach((r,i)=>{
  if(![r.s,r.g,r.k,flagOf(r),r.b,r.b?r.g+'.'+r.b:'',r.classCode,r.system,r.STABU,r.NL_SfB,r.Merk,r.Blok,r.Vrije_code].join(' ').toLowerCase().includes(q))return;
  shown[i]=true;
  for(const p of nodes[i].parents)shown[p]=true
 });
 return shown
}

// wpmodel
const round=n=>Math.sign(n)*Math.round((Math.abs(n)+1e-9)*100)/100;
function calc(d){
 let sums=[0,0,0,0,0,0],h=0,groups=new Map(),seq=[],total=0;
 for(let r of d.rows){
 let v=[0,0,0,0,0,0],u=0;
 if(priced(r)){
 u=r.q*r.n;v=parts(r,r.q,r.q,true);h+=u;
 v.forEach((x,i)=>sums[i]+=x);
 for(let key of [r.g,r.g+'/'+r.b]){
 let a=groups.get(key)||[0,0];a[0]+=u;a[1]+=v.reduce((x,y)=>x+y,0);groups.set(key,a)
 }
 }
 seq.push([u,v.reduce((x,y)=>x+y,0)])
 }
 let direct=sums.reduce((a,b)=>a+b,0);total=direct;
 let tail=d.tail.map(x=>{let base=x.type===1?x.keys.reduce((n,k)=>n+sums[k],0):total;let amount=base*x.p;total+=amount;return {...x,base,amount,total}});
 d.rows.forEach((r,i)=>{if(['Hoofdstuk','Paragraaf','Subtotaal'].includes(r.k))seq[i]=groups.get(r.k==='Paragraaf'?r.g+'/'+r.b:r.g)||[0,0]});
 const e=round(total),vat=round(total*.21);return {h:round(h),direct:round(direct),e,vat,i:round(e+vat),seq,sums,tail}
}

// model
const cash=n=>Math.sign(n)*Math.round((Math.abs(n)+1e-9)*100)/100;
const four=n=>Math.sign(n)*Math.round((Math.abs(n)+1e-10)*1e4)/1e4;
const costLine=r=>['Normaal','Stelpost','Minderwerk','Meerwerk'].includes(r.k);
const priced=r=>costLine(r)&&r.flag!=='Notitie';
const flags=['Verdisconteren','Stelpost','Notitie'];
const flagOf=r=>r.flag||(r.k==='Verdisconteerd'?flags[0]:flags.includes(r.k)?r.k:'');
const unitNames=['Materiaal','Materieel','Onderaanneming','Overig'];
// Older worksheets and the WpCalc reader supply a single unit price and a category.
// Keep the original basis for allowance amounts when evaluating WpCalc surcharges.
function units(r){
 if(r.costs)return r.costs;
 const values=[0,0,0,0];
 values[r.c===4?0:r.c-1]=r.p;
 return values
}
function parts(r,q,materialQty,wp){
 const [m,e,s,o]=units(r),amounts=[q*r.n*r.t,r.c===4?0:materialQty*m,q*e,q*s,r.c===4?materialQty*m:0,q*o];
 return wp?amounts:amounts.map(cash)
}
const heading=r=>['Hoofdstuk','Paragraaf','Subtotaal'].includes(r.k);
const source=d=>d.herkomst!=='Handmatig';
const fmt=(n,d=4)=>Number(n).toLocaleString('nl-NL',{maximumFractionDigits:d});
const euro=new Intl.NumberFormat('nl-NL',{style:'currency',currency:'EUR'}).format;
const num=n=>Number(String(n??'').replace(',','.'))||0;
const rid=v=>String(v&&typeof v==='object'?(v.ID||''):v||'');
const validID=x=>/^[1-9]\d{0,18}$/.test(String(x));
const visible=x=>String(x??'').trim();
const groups=['Arbeid','Materiaal','Materieel','Onderaanneming','Stelpost (bronbedrag)','Overig'];
function newDoc(){let d=blank();d.rows[0].s='Algemeen';return d}
function line(id,g,b,k){let r=manualLine(id,g,b,k);if(priced(r)){r.u='st';r.q=k==='Minderwerk'?-1:1;r.c=k==='Stelpost'?4:1}
 if(k==='Subtotaal'){r.type=16;r.b='';r.s='Subtotaal'}return r}
function nativeParts(r){
 let q=r.q*(r.f??1),h=q*r.n,v=r.mult??1,amount=q*v*(1+(r.waste||0)/100);
 if(r.pack>0)amount=Math.sign(amount)*Math.ceil(Math.abs(amount)/r.pack)*r.pack;
 const values=parts(r,q,amount,false);
 return {values,h:four(h),price:cash(values.reduce((a,b)=>a+b,0))}
}
function compute(d){
 if(source(d))return calc(d);
 let sums=[0,0,0,0,0,0],h=0,net={0:0,9:0,21:0},seq=[];
 for(let r of d.rows){
   if(!priced(r)){seq.push([0,0]);continue}
   const part=nativeParts(r);h+=part.h;part.values.forEach((v,i)=>sums[i]+=v);
   seq.push([part.h,part.price]);net[r.vat??21]+=part.price;
 }
 const nodes=outline(d.rows);
 for(const [i,n] of nodes.entries())if(priced(d.rows[i])){
   for(const p of n.parents){seq[p][0]+=seq[i][0];seq[p][1]+=seq[i][1]}
 }
 for(const [i,r] of d.rows.entries())if(heading(r)){
   if(r.k==='Subtotaal')seq[i]=seq[nodes[i].parents.at(-1)]||[0,0];
   seq[i]=[four(seq[i][0]),cash(seq[i][1])]
 }
 const direct=cash(sums.reduce((a,b)=>a+b,0));let e=direct;
 const tail=d.tail.map(x=>{let base=e,amount=cash(base*x.p);e=cash(base+amount);return {...x,base,amount,total:e}});
 const ratio=direct?e/direct:1,vat=cash(cash(net[9]*ratio*.09)+cash(net[21]*ratio*.21));
 return {h:four(h),sums,direct,e,vat,i:cash(e+vat),seq,tail,net};
}
function rateCard(d,defaults){
 let a={...defaults,...d.tariefkaart};for(const r of d.rows)if(priced(r)&&r.code&&r.t)a[r.code]=r.t;
 return a
}

// data
// An authenticated Office-test workbench never reads the local demonstration store.
const config=document.getElementById('cc-context');
const cc=config?JSON.parse(config.textContent):null;
const report=cc?location.pathname+'?draft_id='+encodeURIComponent(cc.draft):'';
const localKey='CompanyControl.BouwCalc.v1.';
const manuals=['Hoofdstuk','Paragraaf','Subtotaal','Tekst','Notitie','Verdisconteerd','Normaal','Stelpost','Meerwerk','Minderwerk'];
const typeset=['free','stabu','nlsfb'];
const isNumber=n=>Number.isFinite(n)&&Math.abs(n)<=1e10;
function checkDoc(d){
 const codes=new Set();
 for(const r of d.rows){
  if(source(d)||!['Hoofdstuk','Paragraaf'].includes(r.k))continue;
  const code=(r.classCode??(r.g+(r.b?'.'+r.b:''))).trim(),system=r.system||'free';
  const pattern=system==='free'?/^[\p{L}\p{N}][\p{L}\p{N} ._\/-]{0,39}$/u:/^[0-9]{2}(?:\.[0-9]{1,4}){0,3}$/;
  if(!typeset.includes(system)||!pattern.test(code))return 'Controleer de classificatiecode van '+(r.s||'de kop')+'.';
  if(codes.has(system+':'+code))return 'Classificatiecode '+code+' is dubbel.';
  codes.add(system+':'+code)
 }
 return ''
}
function workbook(d,m,rates){
 const packet=structuredClone(d);
 packet.tariefkaart={...rates};
 const z=compute(packet);
 const c={...m,Status:'Concept',Calc_herkomst:source(packet)?'WpCalc 29':'Handmatig',Arbeidsuren:z.h,Directe_kosten:z.direct,Verkoopprijs:z.e,BTW_bedrag:z.vat,Inclusief_BTW:z.i};
 return {schema:packet.rows.some(r=>r.costs||r.flag)?2:1,c,packet}
}
function verify(v,allowBlank=false){
 const fail=()=>{throw Error('Ongeldig of onvolledig BouwCalc-bestand.')};
 if(!v||![1,2].includes(v.schema)||!v.c||!v.packet)fail();
 const {c,packet:d}=v;
 if(d.printCustomer!==undefined&&!customerOK(d.printCustomer))fail();
 const safe=(s,n)=>typeof s==='string'&&s.length<=n;
 if(!Number.isSafeInteger(c.Revisie)||c.Revisie<1||c.Revisie>10000000||
    !safe(c.Calculatienummer,60)||!safe(c.Projectnaam,240)||!safe(c.Opdrachtgever,240)||
    typeof c.Deal_ID!=='string'||c.Deal_ID&&!validID(c.Deal_ID)||!allowBlank&&(!visible(c.Projectnaam)||!visible(c.Calculatienummer)))fail();
 if(d.v!==29||!Array.isArray(d.rows)||!d.rows.length||d.rows.length>250||
    !Array.isArray(d.tail)||d.tail.length>250||!d.tariefkaart||typeof d.tariefkaart!=='object'||
    Array.isArray(d.tariefkaart)||Object.keys(d.tariefkaart).length>256)fail();
 if(source(d)&&(!isNumber(d.doc)||!isNumber(d.e)))fail();
 for(const [key,val] of Object.entries(d.tariefkaart)){
  if(!/^[A-Za-z0-9_-]{1,16}$/.test(key)||['constructor','prototype','__proto__'].includes(key)||!isNumber(val)||val<0)fail()
 }
 const ids=new Set();
 for(const r of d.rows){
  if(!r||!manuals.includes(r.k)||!Number.isSafeInteger(r.id)||ids.has(r.id)||
     !safe(r.s,4000)||!safe(r.g,80)||!safe(r.b,100)||!safe(r.u,32)||!safe(r.code,32)||
     !['q','n','t','p'].every(k=>isNumber(r[k]))||![1,2,3,4].includes(r.c)||
     ![0,9,21].includes(r.vat??21)||!safe(r.classCode??'',40)||!typeset.includes(r.system??'free'))fail();
  if(r.costs!==undefined||r.flag!==undefined){
   if(v.schema!==2||!costLine(r))fail();
   if(r.flag!==undefined&&!flags.includes(r.flag))fail();
   if(r.costs!==undefined&&(r.p!==0||!Array.isArray(r.costs)||r.costs.length!==4||
      !r.costs.every(n=>isNumber(n)&&n>=0&&n<=1e8)))fail()
  }
  ids.add(r.id);
  for(const field of ['mult','f','pack','waste'])if(r[field]!=null&&(!isNumber(r[field])||r[field]<0))fail();
  for(const field of ['Blok','Merk','Bouwtype','Discipline','NL_SfB','STABU','Vrije_code'])if(!safe(r[field]??'',100))fail();
 }
 for(const s of d.tail){
  if(!s||!safe(s.s,300)||!isNumber(s.p)||![1,8].includes(s.type)||!Array.isArray(s.keys)||
     s.keys.length>5||!s.keys.every(k=>[0,1,2,3,4].includes(k)))fail()
 }
 const z=compute(d);
 for(const [k,n] of Object.entries({h:'Arbeidsuren',direct:'Directe_kosten',e:'Verkoopprijs',vat:'BTW_bedrag',i:'Inclusief_BTW'})){
  if(!Number.isFinite(z[k])||z[k]!==c[n])throw Error('Verschil bij controle van '+n+'.')
 }
 return v
}
const cache=new Map();
async function request(action,extra={}){
 const post=action==='save';
 const url=new URL(report,location.origin);url.searchParams.set('bouwcalc',action);
 if(!post&&extra.id)url.searchParams.set('revision',extra.id);
 const options={credentials:'same-origin',cache:'no-store',redirect:'error',mode:'same-origin'};
 if(post){
  const payload=new FormData();
  for(const [k,v] of Object.entries({draft_id:cc.draft,csrf:cc.csrf,action:'save_bouwcalc',expected_revision:cc.token,worksheet:JSON.stringify(extra)}))payload.append(k,v);
  options.method='POST';options.body=payload
 }
 let response;
 try{response=await fetch(url,options)}catch{throw Error('Geen bevestiging van CC. Controleer de revisielijst voordat je opnieuw opslaat.')}
 if(response.status===409)throw Error('De calculatie is intussen gewijzigd. Bewaar je werk als bestand en open de actuele revisie opnieuw.');
 if(!response.ok||!response.headers.get('content-type')?.includes('application/json'))throw Error('CC kon de revisie niet bevestigen. Controleer toegang en invoer.');
 const data=await response.json();
 if(data.error)throw Error(data.error);
 return data
}
async function connect(){if(!cc){try{void localStorage.length}catch{throw Error('Geen lokale opslag. Bewaar het werkblad via Bestand.')}}}
async function rateList(){return cc?cc.rates:manualRates}
async function list(){
 if(cc)return (await request('list')).records;
 const results=[];
 for(let i=0;i<localStorage.length;i++){
  const k=localStorage.key(i);if(!k?.startsWith(localKey))continue;
  try{const item=verify(JSON.parse(localStorage.getItem(k)));results.push({...item.c,ID:k})}catch{}
 }
 return results.sort((a,b)=>b.created-a.created)
}
async function getDoc(id){
 let v=cc?(cache.get(id)||await request('open',{id})):JSON.parse(localStorage.getItem(id));
 v=verify(structuredClone(v));
 if(cc&&v.c.Deal_ID!==String(cc.deal))throw Error('Een ander dealnummer is aangetroffen.');
 return v
}
async function saveDoc(d,z,m,rates){
 const doc=verify(workbook(d,m,rates));
 let id;
 if(cc){
  const result=await request('save',doc);
  id=result.id;
  const saved=verify(result.data);
  if(saved.c.Deal_ID!==String(cc.deal)||JSON.stringify(saved.packet)!==JSON.stringify(doc.packet))throw Error('CC heeft een afwijkende revisie teruggegeven. Open de revisielijst.');
  cache.set(id,saved);cc.token=result.token;cc.next=saved.c.Revisie+1
 }else{
  doc.c.created=Date.now();id=localKey+crypto.randomUUID();
  localStorage.setItem(id,JSON.stringify(doc));
 }
 const readBack=await getDoc(id);
 if(readBack.c.Calculatienummer!==m.Calculatienummer||readBack.c.Verkoopprijs!==z.e||readBack.c.Inclusief_BTW!==z.i)throw Error('De opgeslagen revisie wijkt af. Controleer de revisielijst.');
 return {...readBack.c,ID:id}
}

// native
// A native copy is shown only when its reviewed costs can be represented exactly.
function copyFromCC(ctx){
 if(!ctx?.lines?.length||ctx.custom)return null;
 const doc=newDoc(),seen=new Set(),headings=new Map(),linesByHead=new Map();
 doc.rows=[];let id=0,chapter=0;
 for(const row of ctx.lines){
  const key=Number(row.heading_id||0);
  if(!linesByHead.has(key))linesByHead.set(key,[]);
  linesByHead.get(key).push(row)
 }
 function append(key,g,b){
  for(const a of linesByHead.get(key)||[]){
   if(a.rule_type!=='normal'||a.price_source_type!=='manual'||a.building_element_id||
      a.material_loss_percent||a.extra_labor_hours||String(a.line_id).startsWith('rcp-')||seen.has(a.line_id))return false;
   seen.add(a.line_id);
   const costs=a.cost_components;
   const prices=['material','equipment','subcontract','other'].map(k=>Number(costs[k]??0));
   const q=Number(a.quantity_decimal),n=Number(a.labor_norm),t=Number(a.labor_hourly_rate);
   if(!prices.every(v=>Number.isFinite(v)&&v>=0&&v<=1e8)||!(q>0)||
      Math.abs(n*t-Number(costs.labor))>.0001||![0,9,21].includes(Number(a.vat_percent)))return false;
   const r=line(++id,g,b,'Normaal');
   Object.assign(r,{ccLine:a.line_id,s:a.description,u:a.unit||'st',q,n,t,code:a.labor_rate_code||'',
    costs:prices,vat:Number(a.vat_percent)});
   if(Math.abs(nativeParts(r).price-Number(a.direct_total))>.005)return false;
   doc.rows.push(r)
  }
  return true
 }
 for(const h of ctx.headings||[]){
  const parent=h.parent_heading_id?headings.get(+h.parent_heading_id):null;
  if(h.parent_heading_id&&!parent)return null;
  const g=parent?parent.g:String(++chapter).padStart(2,'0');
  const b=parent?(parent.b?parent.b+'.':'')+(++parent.children):'';
  headings.set(+h.id,{g,b,children:0});
  doc.rows.push({...line(++id,g,b,b?'Paragraaf':'Hoofdstuk'),s:h.title,system:h.code_system,classCode:h.heading_code});
  if(!append(+h.id,g,b))return null
 }
 if(linesByHead.has(0)){
  const g=String(++chapter).padStart(2,'0');
  doc.rows.push({...line(++id,g,'','Hoofdstuk'),s:'Algemeen'});
  if(!append(0,g,''))return null
 }
 if(seen.size!==ctx.lines.length||doc.rows.length>250)return null;
 for(const [i,k] of ['ak','risk','profit'].entries())doc.tail[i+1].p=Number(ctx.defaults?.[k]||0)/100;
 if(compute(doc).direct!==cash(ctx.direct))return null;
 return doc
}
if(cc)cc.native=copyFromCC(cc);

// view
const folded=new Set(),overviewFolded=new Set();
let tree=[];
const $=id=>document.getElementById(id);
function el(p,t,v='',cl=''){let e=document.createElement(t);if(cl)e.className=cl;e.textContent=v;p.append(e);return e}
function btn(p,v,action,cl=''){const b=el(p,'button',v,cl||'calc-secondary-button');b.onclick=action;return b}
function opt(p,key,text){const o=el(p,'option',text);o.value=key;return o}
function choose(p,label,choices,val,fn){let s=el(p,'select');s.setAttribute('aria-label',label);for(const [k,v] of choices)opt(s,k,v);s.value=val;s.onchange=()=>{remember();fn(s.value);dirty=true;update()};return s}
const opts=vals=>vals.map(v=>[v,v]);
const textVal=n=>String(n??'').replace('.',',');
const defaultRate=()=>({...manualRates,...activeRates});
let activeRates={},records=[],deals=new Map(),d=newDoc(),rates=defaultRate(),sel=1,dirty=false,online=false,busy=false,pending=false,rev=1,base=null,z,history=[],bad=new Set(),drawn=[],section='sheet',broad=false,discard=null,verified='',reason='',extended=false;
function notice(message='',cl='',url=''){
 const e=$('alert');e.hidden=!message;e.className=cl;e.replaceChildren();if(!message)return;
 el(e,'span',message,'spacer');if(url){const a=el(e,'a','Terug naar CC');a.href=url;a.target='_self'}
 btn(e,'Sluiten',()=>notice())
}
function ask(fn){
 if(busy)return;if(!dirty){fn();return}
 notice('Dit werkblad bevat nog niet-opgeslagen wijzigingen.');let area=$('alert');area.lastChild.textContent='Terug';
 let b=btn(area,'Wijzigingen verlaten',()=>{notice();fn()}); area.insertBefore(b,area.children[1])
}
function remember(){
 history.push({rows:structuredClone(d.rows),tail:structuredClone(d.tail),sel,rates:{...rates}});if(history.length>35)history.shift();$('undo').disabled=false
}
function input(p,label,r,key,{number=false,step=4,min=0,max=1e8,limit=200,placeholder='',after,area=false,special}={}){
 let e=el(p,area?'textarea':'input','',''+(number?'calc-inline-input num':'calc-inline-input'));e.autocomplete='off';e.setAttribute('aria-label',label);e.placeholder=placeholder;e.maxLength=limit;
 if(area)e.rows=1;
 const val=()=>special?special():r[key];
 e.value=number?textVal(val()):val()??'';if(number)e.inputMode='decimal';e.title=number?label:e.value;
 let changed=false;
 e.onfocus=()=>{changed=false;if(number)e.select()};
 e.oninput=()=>{
  if(!changed){remember();changed=true}dirty=true;let v=e.value;
  if(number){
   const s=v.trim().replace(',','.'),n=Number(s||0);
   if(s&&!/^-?(?:\d+(?:\.\d*)?|\.\d+)$/.test(s)||n<min||n>max||(s.split('.')[1]?.length||0)>step){bad.add(e);e.setAttribute('aria-invalid','true');update();return}
   bad.delete(e);e.removeAttribute('aria-invalid');v=n
  }else e.title=v;
  if(!special)r[key]=v;after?.(v,e);update()
 };
 e.onblur=()=>{if(number&&!bad.has(e))e.value=textVal(val())};
 return e
}
function meta(){return {Calculatienummer:$('nr').value.trim(),Projectnaam:$('project').value.trim(),Opdrachtgever:$('client').value.trim(),Deal_ID:dealId(),Revisie:rev}}
function dealId(){
 if(cc)return String(cc.deal);
 let value=$('deal').value;if(value!=='link')return value;
 const s=$('dealLink').value.trim();if(validID(s))return s;
 try{const u=new URL(s);const v=u.searchParams.get('id');if(u.pathname==='/office-test/crm/verkoopkansen/fase'&&validID(v))return v}catch{}
 return ''
}
function dealChange(){
 const id=dealId();
 if(!cc&&d?.crmCopy&&d.crmCopy.deal!==id){delete d.crmCopy;$('client').value=''}
 const identity=printIdentity();
 $('client').readOnly=!!identity;
 if(identity)$('client').value=identity.customer.name||'';
 $('external').hidden=$('deal').value!=='link'||broad;$('dealInfo').textContent=id?'Deal-ID '+id+' · Controleer de projectnaam.':'Gebruik een deallink uit BREBO CRM of een deal-ID.'}
function setDeals(id=''){
 let s=$('deal');s.replaceChildren();deals.clear();opt(s,'','Zonder deal');
 for(let r of records)if(validID(r.Deal_ID)&&!deals.has(r.Deal_ID))deals.set(r.Deal_ID,r);
 for(let [key,r] of deals)opt(s,key,(r.Projectnaam||'Deal')+' · '+key);
 if(cc){s.replaceChildren();opt(s,String(cc.deal),cc.title+' · '+cc.deal);s.disabled=true;dealChange();return}
 opt(s,'link','Andere CRM-deal…');
 if(id&&!deals.has(id)){$('dealLink').value=id;s.value='link'}else{s.value=id;$('dealLink').value=''}
 dealChange()
}
$('deal').onchange=()=>{
 if(!cc)$('client').value=''
 const r=deals.get($('deal').value);if(r){$('project').value=r.Projectnaam||'';$('client').value=r.Opdrachtgever||''}
 dirty=true;dealChange();update()
};
for(let id of ['project','nr','client','dealLink'])$(id).oninput=()=>{dirty=true;dealChange();update()};
function updateHeader(){
 $('docLabel').textContent=base?'Revisie van '+base.Calculatienummer:source(d)?'WpCalc 29 · '+d.doc:'Nieuwe calculatie';
 $('docLabel').title=$('docLabel').textContent;$('rev').textContent='R'+rev;
 $('origin').hidden=!cc;$('origin').href=report;
 $('deal').disabled=!!cc||!!base?.Deal_ID;$('dealLink').disabled=$('deal').disabled;
 $('save').textContent=base?'Revisie opslaan':'Concept opslaan';
 $('archive').disabled=busy;
 if(cc){$('docLabel').textContent='CC · '+cc.number+' · '+cc.title;$('docLabel').title=$('docLabel').textContent}

}
function start(data=newDoc(),parent=null,fields={}){
 folded.clear();overviewFolded.clear();
 d=data;delete d.printCustomer;if(cc||!validCopy(d.crmCopy,parent?.Deal_ID||fields.deal))delete d.crmCopy;base=parent;rates=rateCard(d,defaultRate());if(!parent&&!source(d)&&d.rows[1]&&!fields.restore)d.rows[1].t=rates.A;
 $('project').value=parent?.Projectnaam||fields.title||cc?.title||'';$('client').value=cc?(cc.client||''):(parent?.Opdrachtgever||fields.client||'');
 rev=parent?Math.max(1,num(parent.Revisie))+1:1;
 $('nr').value=parent?nextNr(parent.Calculatienummer):source(d)?'WP-'+d.doc+'-'+String(Date.now()).slice(-5):'';
 if(!parent&&cc){rev=cc.next;$('nr').value=nextNr(cc.number)}
 if(parent&&cc){rev=Math.max(cc.next,parent.Revisie+1);$('nr').value=nextNr(cc.number)}
 setDeals(parent?.Deal_ID||fields.deal||'');sel=Math.max(0,d.rows.findIndex(priced));history=[];bad.clear();pending=false;verified='';dirty=(source(d)&&!parent)||!!fields.restore;extended=false;
 $('find').value='';$('lines').replaceChildren();notice();updateHeader();draw();view('sheet');$('grid').scrollTop=0;$('grid').scrollLeft=0;
 if(sel>=5&&drawn[sel])drawn[sel].tr.scrollIntoView({block:'center'});
 if(parent)notice('Revisie '+rev+' staat klaar. De oorspronkelijke calculatie blijft behouden.','ok');
}
function nextNr(n){const name=(n||'CALC').replace(/-R\d+$/i,'').slice(0,51);while(records.some(r=>r.Calculatienummer===name+'-R'+rev))rev++;return name+'-R'+rev}
const cents=new Intl.NumberFormat('nl-NL',{minimumFractionDigits:2,maximumFractionDigits:2}).format;
function update(){
 if(section==='printView')renderPrint();
 z=compute(d);const m=meta(),wp=source(d);
 const invalid=d.rows.findIndex(r=>priced(r)?!r.s.trim()||!(r.k==='Minderwerk'?r.q<0:r.q>0)||r.n<0||units(r).some(x=>x<0)||r.n>0&&!(r.t>0)||!wp&&r.s.length>200||r.f===0:!wp&&!r.s.trim());
 reason=bad.size?'Controleer de gemarkeerde getallen.':invalid>=0?'Vul regel '+(invalid+1)+' volledig in.':!d.rows.some(priced)?'Voeg een kostenregel toe.':!Number.isFinite(z.i)||z.direct<0||z.e<0?'Controleer het totaal.':!m.Calculatienummer?'Vul het calculatienummer in.':!m.Projectnaam?'Vul de projectnaam in.':($('deal').value==='link')&&!validID(m.Deal_ID)?'Kies een CRM-deal.':records.some(r=>r.Calculatienummer===m.Calculatienummer)?'Kies een uniek nummer.':'';
 if(!reason)reason=checkDoc(d);
 const disabled=busy||!online||pending||!!reason||!!base&&!dirty;
 $('archive').disabled=busy||!!bad.size; $('save').disabled=disabled;$('save').title=reason;
 $('undo').disabled=!history.length;
 selectionActions();
 for(let id of ['addLine','addChapter','addGroup','extra','appendBtn'])$(id).disabled=d.rows.length>=250;
 for(let i=0;i<drawn.length;i++){
  const w=drawn[i];if(!w.h)continue;const [hrs,val]=z.seq[i];
  if(w.h.tagName==='INPUT'){if(document.activeElement!==w.h&&!bad.has(w.h))w.h.value=textVal(+hrs.toFixed(4))}else w.h.textContent=fmt(hrs);
  w.v.textContent=cents(val);w.v.title=euro(val);
  if(w.rate&&document.activeElement!==w.rate&&!bad.has(w.rate))w.rate.value=textVal(d.rows[i].t);
  if(w.norm&&document.activeElement!==w.norm&&!bad.has(w.norm))w.norm.value=textVal(d.rows[i].n);
 }
 updateBreakdown();
 const stats=[['Arbeidsuren',fmt(z.h)+' u'],['Directe kosten',euro(z.direct)],['Staartkosten',euro(cash(z.e-z.direct))],['Excl. btw',euro(z.e)],['Btw',euro(z.vat)],['Incl. btw',euro(z.i)]];
 if(!$('stats').children.length)for(const [label] of stats){let a=el($('stats'),'div');el(a,'small',label);el(a,'b')}
 stats.forEach(([,value],i)=>$('stats').children[i].lastChild.textContent=bad.size?'—':value);
 let state=$('state');state.className=bad.size||pending?'bad':'';
 state.textContent=busy?'Bezig…':pending?'Controleer de revisie in CC':!online?'Nog niet verbonden':reason||(!dirty&&verified?'Opgeslagen · '+verified:dirty?'Niet opgeslagen':base?'Concept · ongewijzigd':'Klaar');
 $('hintText').textContent=wp?'WpCalc '+d.doc+' · bron '+euro(d.e)+' excl. · verschil '+euro(z.e-d.e)+' · 21% btw':'Norm in uren per eenheid · Overige prijzen in € per eenheid · Enter naar de volgende regel';
 $('hintText').title=$('hintText').textContent;
}
function selectionActions(){
 const r=d.rows[sel],inactive=!r||drawn[sel]?.tr.hidden;
 $('remove').disabled=inactive||d.rows.length===1||!!tree[sel]?.size||source(d)&&heading(r);
 $('copy').disabled=inactive||heading(r)||d.rows.length>=250;
}
function select(i){
 if(sel===i||Array.from(bad).some(e=>$('detail').contains(e)))return;
 drawn[sel]?.tr.classList.remove('selected');sel=i;drawn[i]?.tr.classList.add('selected');extended=false;details();update()
}
function details(){
 const e=$('detail');e.replaceChildren();const r=d.rows[sel];if(!r)return;
 el(e,'strong','Regel '+(sel+1));const owner=tree[sel]?.parents.at(-1),ref=heading(r)&&r.k!=='Subtotaal'?r:d.rows[owner];
 el(e,'span',(flagOf(r)||r.k)+' · '+(ref?chapterCode(ref):(r.g||'–')+(r.b?'.'+r.b:'')));
 if(costLine(r)||flagOf(r))el(e,'span','','breakdown').id='breakdown';
 if(!source(d)&&['Hoofdstuk','Paragraaf'].includes(r.k)){
  if(!r.system)r.system='free';
  if(!r.classCode)r.classCode=r.g+(r.b?'.'+r.b:'');
  choose(e,'Classificatie',[['free','Eigen code'],['stabu','STABU'],['nlsfb','NL-SfB']],r.system,v=>{r.system=v}).className='classify';
  input(e,'Classificatiecode',r,'classCode',{limit:40,after:v=>{
    const b=drawn[sel].tr.querySelector('.kind');b.textContent=v;
    if(r.k==='Hoofdstuk')$('jump').querySelector('option[value="'+sel+'"]').textContent=v+' · '+r.s;
    filterRules()
  }}).className='headingCode';
  if(r.k==='Paragraaf'&&r.b.split('.').length<8)btn(e,'+ Subparagraaf',()=>add('Subparagraaf'));
 }
 if(!source(d)&&priced(r)){
  btn(e,extended?'Minder velden':'Meer velden',()=>{if(bad.size)return;extended=!extended;details();updateBreakdown()});
  if(extended)for(const [label,k] of [['Factor','f'],['Blok','Blok'],['Type','Bouwtype'],['Merk','Merk'],['NL-SfB','NL_SfB'],['STABU','STABU'],['Vrije code','Vrije_code']]){
   const l=el(e,'label',label);if(k==='f'&&r.f==null)r.f=1;
   input(l,label,r,k,k==='f'?{number:true,step:2,min:.01}:{limit:65})
  }
  if((r.pack||r.waste||r.mult>1)&&!extended)el(e,'span','Verbruik '+(r.mult||1)+' · Handelsmaat '+(r.pack||0)+' · Verlies '+(r.waste||0)+'%');
 }
 el(e,'span','','spacer');
 if(!heading(r)){
  const move=s=>{if(bad.size)return;const j=sel+s;if(!d.rows[j]||heading(d.rows[j])||r.g!==d.rows[j].g||r.b!==d.rows[j].b)return;remember();[d.rows[j],d.rows[sel]]=[r,d.rows[j]];sel=j;dirty=true;draw(sel)};
  for(let s of [-1,1]){const n=d.rows[sel+s],b=btn(e,s>0?'↓':'↑',()=>move(s));b.title=s>0?'Regel omlaag':'Regel omhoog';b.disabled=!n||heading(n)||r.g!==n.g||r.b!==n.b}
 }
}
// Distributed lines retain their own direct costs. The breakdown assigns those
// cents to regular lines in the same paragraph and VAT class for presentation.
function distribution(i){
 const source=d.rows[i],amount=Math.round(cash(z.seq[i][1])*100);
 const targets=[];
 let total=0;
 d.rows.forEach((r,j)=>{
  if(!priced(r)||flagOf(r)||r.g!==source.g||tree[j].parents.at(-1)!==tree[i].parents.at(-1)||
     (r.vat??21)!==(source.vat??21))return;
  const weight=z.seq[j][1];
  if(weight>0){targets.push({j,weight});total+=weight}
 });
 let used=0,base=0;
 return targets.map(({j,weight},n)=>{
  base+=weight;
  const end=n===targets.length-1?amount:Math.sign(amount)*Math.round(Math.abs(amount)*base/total);
  const share=(end-used)/100;
  used=end;
  return {j,share}
 })
}
function distributionTable(){
 const rows=[];
 d.rows.forEach((r,i)=>{
  if(!priced(r)||flagOf(r)!=='Verdisconteren')return;
  const targets=distribution(i),from=(i+1)+' · '+r.s;
  if(!targets.length)rows.push([from,'Nog geen passende regel',euro(z.seq[i][1])]);
  for(const {j,share} of targets)rows.push([from,(j+1)+' · '+d.rows[j].s,euro(share)])
 });
 if(!rows.length)return;
 const t=block('overview','Verdiscontering','Naar verhouding van de directe kosten van gewone regels binnen dezelfde paragraaf en hetzelfde btw-tarief. Alle bedragen zijn al één keer inbegrepen.',['Van regel','Naar regel','Bedrag']);
 rows.forEach(items=>row(t,items))
}
function updateBreakdown(){
 const box=$('breakdown'),r=d.rows[sel];if(!box||!r)return;
 if(!priced(r)){
  box.textContent=r.k==='Verdisconteerd'?'Al verwerkt in de bron · geen extra kosten':'Notitie telt niet mee in uren en kosten';
  return
 }
 const values=source(d)?parts(r,r.q,r.q,true):nativeParts(r).values;
 const info=values.map((n,k)=>n?groups[k]+' '+euro(cash(n)):'').filter(Boolean);
 if(flagOf(r)==='Verdisconteren'){
  const targets=distribution(sel);
  info.push(targets.length?'Verdeling bij Opbouw':'Nog geen passende regel in deze paragraaf')
 }
 box.textContent=info.join('  ·  ');box.title=box.textContent
}
function lineChecks(i,cell){
 const r=d.rows[i],active=flagOf(r),idx=i+1;
 const tips=['Verdelen over gewone regels in dezelfde paragraaf met hetzelfde btw-tarief. Telt één keer mee.',
  'Voorlopig bedrag, inbegrepen in het totaal.','Alleen tekst. Uren en prijzen blijven bewaard en tellen niet mee.'];
 for(const [j,label] of flags.entries()){
  const wrap=el(cell('','flag'),'label','','lineCheck'),check=el(wrap,'input');
  check.type='checkbox';check.checked=active===label;
  check.setAttribute('aria-label',label+' '+idx);
  wrap.title=label+' · '+tips[j];
  if(r.k==='Verdisconteerd'&&source(d)){
   check.disabled=true;
   wrap.title='Al in de bron verwerkt. Deze bedragen worden niet opnieuw opgeteld.';
   continue
  }
  check.onchange=()=>{
   if(bad.size){check.checked=active===label;return}
   remember();sel=i;
   const next=check.checked?label:'';
   if(!costLine(r)){
    r.k=r.q<0?'Minderwerk':'Normaal';
    if(!r.q)r.q=1;
    if(!r.u)r.u='st';
    if(!r.t)r.t=rates[r.code]||0
   }
   if(r.k==='Stelpost')r.k='Normaal';
   if(next)r.flag=next;else delete r.flag;
   dirty=true;draw();
   const target=drawn[i].tr.querySelectorAll('input[type=checkbox]')[j];
   if(!drawn[i].tr.hidden)target?.focus({preventScroll:true})
  }
 }
}


function draw(focusIndex=-1){
 $('lines').replaceChildren();drawn=[];bad.clear();
 tree=outline(d.rows);
 const keys=new Set(tree.filter(n=>n.size).map(n=>n.key));
 for(const saved of [folded,overviewFolded])for(const key of saved)if(!keys.has(key))saved.delete(key);
 if(focusIndex>=0)reveal(focusIndex);
 const wp=source(d),frag=document.createDocumentFragment(),jump=$('jump');jump.replaceChildren();opt(jump,'','Naar hoofdstuk…');
 for(const [i,r] of d.rows.entries()){
  const idx=i+1,pr=priced(r),hd=heading(r),tr=el(frag,'tr','',r.k==='Hoofdstuk'?'chapter':r.k==='Paragraaf'?'group':hd?'subtotal':r.k==='Minderwerk'?'credit':pr?'':'memo'),w={tr};drawn.push(w);
  if(r.k==='Hoofdstuk')opt(jump,i,(r.classCode||r.g)+' · '+r.s);
  tr.classList.toggle('selected',sel===i);tr.onfocusin=tr.onclick=e=>{if(!e.target.closest('.foldRow'))select(i)};
  const cell=(s='',cl='')=>el(tr,'td',s,cl);
  cell(idx).title='Selecteer regel '+idx;
  const name=cell();
  if(!pr){
   name.colSpan=hd?6:flagOf(r)?13:16;const wrap=el(name,'div','','flex');
   const shownKind=r.flag==='Notitie'?'Notitie':r.k;
   const label=hd?(r.k==='Subtotaal'?r.k:r.classCode||r.g+(r.b?'.'+r.b:'')):shownKind;
   if(tree[i].parents.length)wrap.classList.add(['','indent','indent2','indent3','indent4'][Math.min(4,tree[i].parents.length)]);
   if(tree[i].size){
    w.toggle=btn(wrap,label,()=>toggleRow(i),'kind foldRow');w.toggle.type='button';
   }else el(wrap,'span',label,hd&&r.k!=='Subtotaal'?'kind emptyGroup':'kind');
   w.name=input(wrap,(shownKind==='Notitie'?'Tekst notitie':shownKind)+' '+idx,r,'s',{area:!hd,limit:wp||!hd?4000:200,placeholder:shownKind,after:v=>{if(r.k==='Hoofdstuk')jump.querySelector('option[value="'+i+'"]').textContent=(r.classCode||r.g)+' · '+v}});
   if(w.toggle)w.badge=el(wrap,'span',tree[i].size+(tree[i].size===1?' regel':' regels'),'foldCount');
   if(hd){w.h=cell('','out');cell().colSpan=4;w.v=cell('','out');cell().colSpan=4}
   else if(flagOf(r))lineChecks(i,cell);
   continue
  }
  w.name=input(name,'Omschrijving '+idx,r,'s',{limit:wp?1500:200,placeholder:'Werkzaamheid of materiaal'});
  w.q=input(cell(),'Aantal '+idx,r,'q',{number:true,min:r.k==='Minderwerk'?-1e8:0,max:r.k==='Minderwerk'?0:1e8,step:wp?14:4});
  input(cell(),'Eenheid '+idx,r,'u',{limit:20});
  w.norm=input(cell(),'Norm '+idx,r,'n',{number:true,step:wp?12:4,after:v=>{if(v&&!r.t)r.t=rates[r.code]||0}});
  const codes=[...new Set(['',...Object.keys(rates),r.code])];
  w.code=choose(cell(),'Tariefcode '+idx,codes.map(k=>[k,k||'–']),r.code,v=>{r.code=v;if(v)r.t=rates[v]||0});
  w.rate=input(cell(),'Uurtarief '+idx,r,'t',{number:true,step:2,after:v=>{if(v!==rates[r.code]){r.code='';w.code.value=''}}});
  w.h=input(cell(),'Uren '+idx,r,'',{number:true,min:r.k==='Minderwerk'?-1e8:0,max:r.k==='Minderwerk'?0:1e8,step:4,special:()=>+(r.n*r.q*(r.f??1)).toFixed(4),after:v=>{if(r.q)r.n=Number((v/(r.q*(r.f??1))).toFixed(wp?10:4));if(r.n&&!r.t)r.t=rates[r.code]||0}});
  for(const [j,label] of unitNames.entries()){
   const field=input(cell(),label+' '+idx,r,'',{number:true,step:wp?8:4,
    special:()=>{const v=units(r)[j];return v?(cash(v)===v?v.toFixed(2):v):''},after:value=>{
     if(!r.costs){r.costs=units(r);r.p=0}
     r.costs[j]=value
    }});
   field.title=label+' in € per eenheid';field.placeholder='–'
  }
  w.v=cell('','out');
  choose(cell(),'Btw '+idx,[21,9,0].map(x=>[x,x+'%']),r.vat??21,v=>r.vat=+v).disabled=wp;
  if(r.k==='Minderwerk'&&wp)w.h.disabled=w.norm.disabled=true;
  lineChecks(i,cell);
 }
 $('lines').append(frag);jump.hidden=jump.options.length<3;details();update();filterRules();
 if(focusIndex>=0)focusRow(focusIndex)
}
function reveal(i){
 for(const j of [...tree[i].parents,i])folded.delete(tree[j].key)
}
function focusRow(i){
 const w=drawn[i];if(!w)return;
 $('find').value='';reveal(i);filterRules();select(i);
 w.tr.scrollIntoView({block:'nearest'});w.name.focus({preventScroll:true});w.name.select()
}
function foldLabel(button,label,closed){
 button.setAttribute('aria-expanded',String(!closed));
 button.title=label+(closed?' uitklappen':' inklappen');
 button.setAttribute('aria-label',button.title)
}
function canFold(){
 if(!bad.size)return true;
 const e=bad.values().next().value;
 $('find').value='';filterRules();e.focus();return false
}
function toggleRow(i){
 if(!canFold())return;
 const key=tree[i].key;
 if(folded.has(key))folded.delete(key);else folded.add(key);
 filterRules()
}
$('foldAll').onclick=()=>{
 if(!canFold())return;
 for(const n of tree)if(n.size&&!n.parents.length)folded.add(n.key);
 filterRules();$('grid').scrollTop=0
};
$('unfoldAll').onclick=()=>{
 const anchor=drawn.find(w=>!w.tr.hidden&&w.tr.getBoundingClientRect().bottom>$('grid').getBoundingClientRect().top+32);
 folded.clear();filterRules();anchor?.tr.scrollIntoView({block:'start'})
};
function filterRules(){
 const q=$('find').value.trim(),shown=shownRows(d.rows,tree,folded,q);
 let count=0,canClose=false;
 drawn.forEach(({tr,toggle,badge},i)=>{
  tr.hidden=!shown[i];if(shown[i])count++;
  if(!toggle)return;
  const node=tree[i],closed=!q&&folded.has(node.key);
  foldLabel(toggle,toggle.textContent,closed);badge.hidden=!closed;
  toggle.disabled=!!q;
  if(q)toggle.title='Wis de zoekopdracht om in of uit te klappen';
  if(!node.parents.length&&!closed)canClose=true;
 });
 $('count').textContent=count===drawn.length?count:count+' / '+drawn.length;
 $('count').title=count+' van '+drawn.length+' regels zichtbaar';
 $('foldTools').hidden=!tree.some(n=>n.size);
 $('foldAll').disabled=!!q||!canClose;
 $('unfoldAll').disabled=!!q||!folded.size;
 if(!q&&!shown[sel]){
  const parent=tree[sel]?.parents.findLast(i=>shown[i]);
  if(parent!=null)select(parent)
 }
 selectionActions()
}
// Private worksheet catalogue. Only descriptions and codes, never project or pricing data.
function readChapterLibrary(data){
 const library=JSON.parse(data);
 const codes=new Set();
 if(!Array.isArray(library.built)||library.built.length>5000)throw Error();
 for(const entry of library.built){
  if(!Array.isArray(entry)||entry.length!==2)throw Error();
  const [code,label]=entry;
  if(typeof code!=='string'||!/^[0-9]{2}([.][0-9]{2}){2}$/.test(code)||codes.has(code)||typeof label!=='string'||!label.trim()||label.length>200)throw Error();
  codes.add(code)
 }
 const hints=library.hints||{};
 if(typeof hints!=='object'||Array.isArray(hints)||Object.values(hints).some(v=>typeof v!=='string'))throw Error();
 return {built:library.built,hints}
}
;
const chapterTitles={
 nlsfb:'00 Indirecte projectvoorzieningen|01 Inrichting van het werkterrein|02 Materieelvoorzieningen|03 Risico en dekking|04 Projectorganisatie|05 Bedrijfsorganisatie|06 Tijdelijke voorzieningen|07 Sloopkosten|11 Bodemvoorzieningen|13 Vloeren op grondslag|16 Funderingen en keerwanden|17 Fundering op palen|21 Buitenwanden|22 Binnenwanden|23 Vloerconstructies|24 Trappen en hellingbanen|27 Dakconstructies|28 Hoofddraagconstructie|31 Buitenwandopeningen|32 Binnenwandopeningen|33 Openingen in vloeren|34 Leuningen en balustrades|37 Openingen in daken|38 Inbouwpakketten|41 Afwerking van buitenwanden|42 Afwerking van binnenwanden|43 Afwerking van vloeren|44 Afwerking van trappen en hellingen|45 Plafondafwerking|46 Schilderwerk|47 Afwerking van daken|48 Afwerkingspakketten|51 Opwekking van warmte|52 Afvoerinstallaties|53 Watervoorziening|54 Gasvoorziening|55 Opwekking en distributie van koude|56 Warmteverdeling|57 Luchtbehandeling en ventilatie|58 Regeling klimaat en sanitair|61 Centrale elektriciteitsvoorziening|62 Krachtstroom|63 Verlichtingsinstallaties|64 Communicatievoorzieningen|65 Beveiliging|66 Transport in gebouwen|67 Gebouwbeheer en veiligheid|71 Vaste verkeersvoorzieningen|72 Vaste gebruikersvoorzieningen|73 Vaste keukenvoorzieningen|74 Vaste sanitaire voorzieningen|75 Vaste onderhoudsvoorzieningen|76 Vaste opslagvoorzieningen|81 Losse verkeersinventaris|82 Losse gebruikersinventaris|83 Losse keukeninventaris|84 Losse sanitaire inventaris|85 Losse onderhoudsinventaris|86 Losse opslaginventaris|90 Terreinvoorzieningen|99 Diversen en dagelijks onderhoud',
 stabu:'00 Algemene projectgegevens|01 Contractvoorwaarden en voorschriften|05 Voorzieningen op de bouwplaats|06 Documentatie van de aannemer|10 Sloopwerk en stutten|12 Grondverzet|14 Buitenriolering, afwatering en drainage|15 Verharding van terreinen|16 Groenaanleg en beplanting|17 Inrichting van het terrein|20 Paalfunderingen en damwanden|21 Betonconstructies|22 Metselwerk en metselconstructies|23 Prefab steenachtige bouwdelen|24 Timmerwerk in de ruwbouw|25 Constructies van metaal|26 Bouwkundige kanalen|30 Kozijnen, deuren en ramen|31 Bekleding met systemen|32 Trappen, leuningen en balustrades|33 Bedekking van daken|34 Beglazing en glaswerk|35 Kunststeen en natuursteen|36 Vullen en afdichten van voegen|37 Aanvullende isolatie|38 Afscherming van gevels|40 Stucwerk en pleisterwerk|41 Wand- en vloertegels|42 Vloersystemen en dekvloeren|43 Werk in metaal en kunststof|44 Systeemwanden en plafonds|45 Timmerwerk in de afbouw|46 Schilderen en lakken|47 Inrichting binnen|48 Wandbekleding, stoffering en vloerbedekking|50 Hemelwaterafvoer en goten|51 Binnenriolering en afvoer|52 Watervoorziening|53 Sanitaire voorzieningen|54 Installaties voor brandbestrijding|55 Gasvoorziening|56 Vacuüm en perslucht|57 Technische voorzieningen|60 Installaties voor verwarming|61 Luchtbehandeling en ventilatie|62 Koudevoorziening|68 Meet- en regeltechniek|70 Elektrotechniek|75 Beveiliging en communicatie|78 Gebouwbeheersystemen|80 Liften|81 Rolpaden en roltrappen|82 Hef- en hijswerk|83 Transport en distributie van goederen|84 Installaties voor gevelonderhoud'
};
function chapterCode(r){return (r.classCode||r.g+(r.b?'.'+r.b:'')).trim()}
function chapterKey(r){return (r.system||'free')+':'+chapterCode(r).toLowerCase()}
function chapterDialog(){
 if(bad.size||busy||pending){notice('Rond de invoer eerst af.');return}
 const modal=el(document.body,'dialog','','catalogue'),storage='BouwCalc.chapters.office.v1.'+cc.actor;
 const libraryKey=storage+'.library';
 let chapterLibrary={built:[],hints:{}};
 try{const data=localStorage.getItem(libraryKey);if(data)chapterLibrary=readChapterLibrary(data)}catch{}
 modal.setAttribute('aria-label','Hoofdstukindeling');
 const top=el(modal,'header'),title=el(top,'div');
 el(title,'strong','Hoofdstukindeling');el(title,'small','Kies een indeling en voeg alleen toe wat je nodig hebt.');
 btn(top,'Sluiten',()=>modal.close());
 const tabs=el(modal,'div','','catTabs'),buttons={},custom=el(modal,'div','','catCustom');
 const names=el(custom,'select');names.setAttribute('aria-label','Eigen indelingen');
 const name=el(custom,'input');name.placeholder='Naam indeling';name.maxLength=60;name.setAttribute('aria-label','Naam indeling');
 const editor=el(custom,'textarea');editor.rows=5;editor.placeholder='01 Voorbereiding\n> 01.10 Opname\n02 Uitvoering';
 editor.setAttribute('aria-label','Eigen hoofdstukken en paragrafen');
 const hint=el(custom,'small','Eén regel per kop. Begin paragrafen met > en subparagrafen met >>. Gebruik een tab tussen code en titel als je code spaties bevat.');
 const customActions=el(custom,'div','','catActions');
 const tools=el(modal,'div','','catActions');
 const query=el(tools,'input');query.type='search';query.placeholder='Zoek op naam of code…';query.setAttribute('aria-label','Zoek hoofdstukken en bouwdelen');
 const file=el(tools,'input');file.type='file';file.accept='.json';file.hidden=true;
 const libraryButton=btn(tools,'Bouwdelen laden',()=>file.click());
 libraryButton.title='Lokale JSON-bibliotheek voor deze gebruiker in deze browser';
 file.onchange=async()=>{
  const selected=file.files[0];file.value='';if(!selected)return;
  try{
   if(selected.size>1500000)throw Error();
   const library=readChapterLibrary(await selected.text());
   if(!modal.open||system!=='nlsfb')return;
   if(chapterLibrary.built.length&&!confirm('Bouwdelen in deze browser vervangen?'))return;
   localStorage.setItem(libraryKey,JSON.stringify(library));chapterLibrary=library;refresh()
  }catch{status.textContent='Controleer het bibliotheekbestand (JSON, maximaal 1,5 MB) en de browseropslag.'}
 };
 const info=el(modal,'small'),list=el(modal,'div','','catList'),foot=el(modal,'footer'),status=el(foot,'span');
 status.setAttribute('role','status');
 const apply=btn(foot,'Toevoegen',()=>insert(false),'green');
 const target=tree[sel]?.parents.concat(sel).find(i=>d.rows[i].k==='Hoofdstuk');
 const assign=btn(foot,'Huidig hoofdstuk wijzigen',()=>insert(true));
 foot.insertBefore(assign,apply);
 const empty=!source(d)&&!base&&d.rows.length===2&&d.rows[0].s==='Algemeen'&&chapterCode(d.rows[0])==='01'&&
  (d.rows[0].system||'free')==='free'&&d.rows[1].k==='Normaal'&&!d.rows[1].s&&!d.rows[1].n&&!d.rows[1].flag&&
  units(d.rows[1]).every(n=>!n)&&d.rows[1].q===1&&!dirty;
 let system='nlsfb',items=[],shown=[],picked=new Set(),expanded=new Set(),saved=[],changed=false;
 const existing=new Map(d.rows.filter(r=>['Hoofdstuk','Paragraaf'].includes(r.k)).map(r=>[chapterKey(r),r]));
 if(empty)existing.clear();
 const idx=(v)=>system+':'+v.code.toLowerCase();
 function ownList(){
  const nodes=[],path=[],seen=new Set();
  for(const [i,raw] of editor.value.split(/\r?\n/).entries()){
   const text=raw.trim();if(!text)continue;
   const level=text.match(/^>*/)[0].length,body=text.slice(level).trim(),sep=body.includes('\t')?body.indexOf('\t'):body.search(/\s/);
   const code=body.slice(0,sep).trim(),title=body.slice(sep+1).trim();
   if(level>8||level>path.length||sep<1||!title||title.length>200||!/^[\p{L}\p{N}][\p{L}\p{N} ._\/-]{0,39}$/u.test(code)||seen.has(code.toLowerCase()))
    throw Error('Controleer regel '+(i+1)+' op code, dubbele code, titel en niveau.');
   seen.add(code.toLowerCase());
   const row={code,title,level,parent:path[level-1]};
   path.length=level;path.push(row);nodes.push(row)
  }
  return nodes
 }
 function sourceRows(){
  if(system==='free')return ownList();
  const result=[];
  for(const part of chapterTitles[system].split('|')){
   const code=part.slice(0,2),parent={code,title:part.slice(3),level:0};
   result.push(parent);
   if(system==='nlsfb'){
    parent.keywords=Object.entries(chapterLibrary.hints).filter(([k])=>k.startsWith(code+'.')).map(([k,v])=>k+' '+v).join(' ');
    for(const [id,title] of chapterLibrary.built)if(id.startsWith(code+'.'))result.push({code:id,title,level:1,parent})
   }
  }
  return result
 }
 function selection(){
  const set=new Set();
  for(const r of picked)for(let p=r;p;p=p.parent)if(!existing.has(idx(p)))set.add(p);
  return items.filter(r=>set.has(r))
 }
 function sync(){
  const chosen=selection(),count=chosen.length,room=250-d.rows.length+2*Number(empty);
  apply.disabled=!count||count>room;
  assign.hidden=target===undefined||empty;
  assign.disabled=count!==1||chosen[0].level!==0;
  assign.textContent='Vervang kop '+(target===undefined?'':chapterCode(d.rows[target]));
  assign.title='Wijzig alleen de geselecteerde hoofdstukkop. Onderliggende regels blijven staan.';
  apply.textContent=count?'Voeg '+count+' toe':'Toevoegen';
  status.textContent=count>room?'Te veel regels. Nog '+room+' plaatsen vrij.':count+' gekozen · '+room+' plaatsen vrij'+(empty?' · vervangt de standaardkop':'');
  list.querySelectorAll('input').forEach(e=>{e.checked=e.disabled||setHas(chosen,e.value)})
 }
 function setHas(rows,code){return rows.some(r=>r.code===code)}
 function chooseOne(r,on){
  if(on)picked.add(r);
  else for(const child of [...picked])for(let t=child;t;t=t.parent)if(t===r)picked.delete(child);
  sync()
 }
 function paint(){
  list.replaceChildren();shown=[];
  const search=query.value.trim().toLowerCase(),terms=search.split(/\s+/);
  const match=r=>{const s=(r.code+' '+r.code.replaceAll('.','')+' '+r.title+' '+(r.keywords||'')).toLowerCase();return terms.every(q=>s.includes(q))};
  const found=new Set();
  if(search)for(const r of items)if(match(r))for(let t=r;t;t=t.parent)found.add(t);
  const parents=new Set(items.map(x=>x.parent));
  for(const r of items){
   if(search?!found.has(r):r.level&&system!=='free'&&!expanded.has(r.parent.code))continue;
   const row=el(list,'div','','catRow'+(r.level?' catSub':''));
   const label=el(row,'label'),box=el(label,'input');box.type='checkbox';box.value=r.code;
   box.disabled=existing.has(idx(r));box.onchange=()=>chooseOne(r,box.checked);
   el(label,'b',(r.level>1?'↳ '.repeat(r.level-1):'')+r.code);el(label,'span',r.title);
   if(!box.disabled&&(!search||match(r)))shown.push(r);
   if(box.disabled)el(row,'small','Aanwezig');
   if(system==='nlsfb'&&['06','07','46','99'].includes(r.code))el(row,'small','Extra');
   if(!search&&system==='nlsfb'&&parents.has(r))btn(row,expanded.has(r.code)?'Inklappen':'Bouwdelen ('+items.filter(t=>t.parent===r).length+')',()=>{
    const y=list.scrollTop;if(expanded.has(r.code))expanded.delete(r.code);else expanded.add(r.code);paint();list.scrollTop=y
   });
  }
  if(!list.children.length)el(list,'p',items.length?'Geen treffers. Probeer een andere code of omschrijving.':'Voer hierboven je eigen indeling in.');
  const count=items.filter(r=>!r.level).length;
  info.textContent=system==='nlsfb'?count+' hoofdstukken incl. aanvullingen · '+chapterLibrary.built.length.toLocaleString('nl-NL')+' bouwdeelcodes · lokaal in deze browser':system==='stabu'?count+' hoofdstukken · STABU2, maart 2022 · verkorte werktitels':count+' hoofdstukken · alleen in deze browser';
  sync()
 }
 function refresh(){
  picked.clear();expanded.clear();query.value='';
  try{items=sourceRows();paint();list.scrollTop=0;return true}
  catch(e){items=[];paint();status.textContent=e.message;return false}
 }
 function loadNames(pos=-1){
  names.replaceChildren();opt(names,'-1','Nieuwe indeling');saved.forEach((v,i)=>opt(names,String(i),v.name));names.value=String(pos);names.dataset.previous=names.value
 }
 function library(){
  const a=JSON.parse(localStorage.getItem(storage)||'[]');
  if(!Array.isArray(a)||!a.every(x=>typeof x.name==='string'&&typeof x.text==='string'))throw Error();
  return a
 }
 try{saved=library()}catch{hint.textContent+=' Opgeslagen lijsten niet leesbaar.'}
 loadNames();
 names.onchange=()=>{
  if(changed&&!confirm('Niet-bewaarde tekst in de editor vervangen?')){names.value=names.dataset.previous||'-1';return}
  names.dataset.previous=names.value;
  const entry=saved[+names.value];editor.value=entry?.text||'';name.value=entry?.name||'';changed=false;refresh()
 };
 editor.oninput=()=>{changed=true;refresh()};name.oninput=()=>changed=true;
 btn(customActions,'Uit dit werkblad',()=>{
  if(editor.value&& !confirm('Vervang de tekst in de editor door de huidige hoofdstukken en paragrafen?'))return;
  editor.value=d.rows.filter(r=>r.k==='Hoofdstuk'||r.k==='Paragraaf').map(r=>
   (r.k==='Paragraaf'?'>'.repeat(r.b.split('.').length)+' ':'')+chapterCode(r)+'\t'+(r.s||'Zonder titel').replace(/\s+/g,' ')).join('\n');
  changed=true;refresh()
 });
 btn(customActions,'Indeling bewaren',()=>{
  if(!items.length)return;
  if(!name.value.trim()){status.textContent='Geef de indeling een naam.';name.focus();return}
  try{
   const a=library(),v={name:name.value.trim(),text:editor.value},i=a.findIndex(x=>x.name.toLowerCase()===v.name.toLowerCase());
   if(i>=0&&!confirm('Indeling '+a[i].name+' vervangen?'))return;
   const pos=i<0?a.length:i;a[pos]=v;localStorage.setItem(storage,JSON.stringify(a));saved=a;loadNames(pos);changed=false;status.textContent='Indeling bewaard in deze browser.'
  }catch{status.textContent='Opslaan mislukt. Controleer de browseropslag.'}
 });
 const all=btn(tools,'Alle hoofdstukken',()=>{for(const r of shown)if(system==='free'||!r.level)picked.add(r);sync()});
 btn(tools,'Selectie wissen',()=>{picked.clear();sync()});
 query.oninput=()=>{paint();list.scrollTop=0};
 function setMode(key){
  system=key;libraryButton.hidden=key!=='nlsfb';all.textContent=key==='free'?'Hele indeling':'Alle hoofdstukken';custom.hidden=key!=='free';
  for(const [k,b] of Object.entries(buttons))b.setAttribute('aria-pressed',String(k===key));
  refresh()
 }
 for(const [key,label] of [['nlsfb','NL-SfB'],['stabu','STABU'],['free','Eigen']])buttons[key]=btn(tabs,label,()=>setMode(key));
 function insert(replace){
  const selected=selection();if(!selected.length)return;
  const rows=structuredClone(d.rows),original=rows.slice(),links=new Map(),seq=new Set(rows.map(r=>r.g));
  let id=Math.max(0,...rows.map(r=>r.id))+1,first;
  if(replace){
   if(selected.length!==1||selected[0].level||target===undefined)return;
   first=rows[target];Object.assign(first,{classCode:selected[0].code,s:selected[0].title,system})
  }else{
   if(empty){rows.length=0;seq.clear()}
   for(const node of items){
    if(existing.has(idx(node))){links.set(node,original[d.rows.indexOf(existing.get(idx(node)))]);continue}
    if(!selected.includes(node))continue;
    let g=node.code,b='',pos=rows.length;
    if(node.parent){
     const parent=links.get(node.parent);
     if(!parent||parent.k!==(node.level===1?'Hoofdstuk':'Paragraaf')){status.textContent='Controleer het bovenliggende hoofdstuk van '+node.code;return}
     g=parent.g;
     let j=1;do{b=(parent.b?parent.b+'.':'')+j++}while(rows.some(r=>r.g===g&&r.b===b));
     pos=rows.indexOf(parent)+1;
     while(pos<rows.length&&rows[pos].g===g&&rows[pos].k!=='Subtotaal'&&(!parent.b||rows[pos].b===parent.b||rows[pos].b.startsWith(parent.b+'.')))pos++;
    }else{
     let j=1;if(!/^\d\d$/.test(g)||seq.has(g))do{g=String(j++).padStart(2,'0')}while(seq.has(g));
     seq.add(g);
     
    }
    const r={...line(id++,g,b,node.level?'Paragraaf':'Hoofdstuk'),s:node.title,system,classCode:node.code};
    rows.splice(pos,0,r);links.set(node,r);first??=r
   }
  }
  if(!first||rows.length>250||busy||bad.size)return;
  const error=checkDoc({...d,rows});
  if(error){status.textContent=error;return}
  remember();d.rows=rows;sel=rows.indexOf(first);dirty=true;$('find').value='';modal.close();draw(sel);focusRow(sel)
 }
 modal.onclose=()=>modal.remove();
 setMode('nlsfb');modal.showModal();query.focus()
}
$('chapterBook').onclick=chapterDialog;


function add(k,duplicate=false,append=false){
 if(bad.size||d.rows.length>=250)return;
 if(source(d)&&['Subparagraaf','Meerwerk'].includes(k)){notice('Deze uitbreiding is alleen beschikbaar op een handmatig werkblad.');return}
 if(k==='Subparagraaf'&&(!d.rows[sel]?.b||d.rows[sel].b.split('.').length>=8)){
  notice('Selecteer een paragraaf met minder dan acht niveaus.');return
 }
 remember();let i=append?d.rows.length-1:sel,r=d.rows[i],g=r?.g||'01',b=r?.b??'1',pos=i+1;
 if(k==='Hoofdstuk'){g=String(Math.max(0,...d.rows.map(x=>+x.g||0))+1).padStart(2,'0');b='';pos=d.rows.length}
 else if(k==='Subparagraaf'){
  const prefix=b+'.';
  b=prefix+String(Math.max(0,...d.rows.filter(x=>x.g===g&&x.b.startsWith(prefix)).map(x=>Number(x.b.slice(prefix.length).split('.')[0])||0))+1);
  while(pos<d.rows.length&&d.rows[pos].g===g&&(d.rows[pos].b===r.b||d.rows[pos].b.startsWith(prefix)))pos++;
  k='Paragraaf'
 }
 else if(k==='Paragraaf'){b=String(Math.max(0,...d.rows.filter(x=>x.g===g).map(x=>parseInt(x.b,10)||0))+1);while(pos<d.rows.length&&d.rows[pos].g===g&&d.rows[pos].k!=='Subtotaal')pos++}
 else if(r?.k==='Subtotaal'){pos=i;b=d.rows[i-1]?.b||'1'}
 let id=Math.max(0,...d.rows.map(x=>+x.id||0))+1;
 const x=duplicate?{...structuredClone(r),id}:line(id,g,b,k);
 if(duplicate){delete x.ccLine}
 if(!duplicate&&(k==='Hoofdstuk'||k==='Paragraaf')){
  x.system='free';x.classCode=g+(b?'.'+b:'');
  const used=new Set(d.rows.filter(heading).map(chapterKey));
  const parent=k==='Paragraaf'&&d.rows.slice(0,pos).reverse().find(h=>h.g===g&&(h.k==='Hoofdstuk'||(h.k==='Paragraaf'&&b.startsWith(h.b+'.'))));
  if(parent){
   const prefix=chapterCode(parent);
   x.system=parent.system||'free';
   if((x.system==='free'&&prefix.length>33)||prefix.split('.').length>3){x.system='free'}
   else x.classCode=prefix+'.'+b.split('.').at(-1)
  }
  let j=0;const key=x.classCode.split('.').slice(0,-1).join('.');
  while(used.has(chapterKey(x)))x.classCode=(key?key+'.':'')+String(++j).padStart(2,'0')
 }if(!duplicate){x.code=rates.A?'A':Object.keys(rates)[0]||'';if(priced(x))x.t=rates[x.code]||0}
 d.rows.splice(pos,0,x);sel=pos;dirty=true;$('find').value='';draw(pos);update()
}
$('addLine').onclick=()=>add('Normaal');$('appendBtn').onclick=()=>add('Normaal',false,true);
$('addChapter').onclick=()=>add('Hoofdstuk');$('addGroup').onclick=()=>add('Paragraaf');
$('extra').onchange=e=>{if(e.target.value)add(e.target.value);e.target.value=''};
$('copy').onclick=()=>add(d.rows[sel].k,true);
$('remove').onclick=()=>{if(bad.size)return;remember();d.rows.splice(sel,1);sel=Math.min(sel,d.rows.length-1);dirty=true;draw()};
$('undo').onclick=()=>{let u=history.pop();if(!u)return;Object.assign(d,{rows:u.rows,tail:u.tail});sel=u.sel;rates=u.rates;dirty=true;draw()};
$('jump').onchange=e=>{if(e.target.value){focusRow(+e.target.value);e.target.value=''}};
$('find').oninput=filterRules;
$('grid').onkeydown=ev=>{
 if(ev.key!=='Enter'||ev.target.tagName!=='INPUT'||ev.target.type==='checkbox'||ev.isComposing)return;ev.preventDefault();const step=ev.shiftKey?-1:1;
 const label=ev.target.getAttribute('aria-label')?.replace(/ \d+$/,'');
 for(let i=sel+step;i>=0&&i<drawn.length;i+=step){const row=drawn[i].tr;if(row.hidden)continue;let e=Array.from(row.querySelectorAll('input:not(:disabled)')).find(a=>a.getAttribute('aria-label')?.replace(/ \d+$/,'')===label);if(e){e.focus();e.select();return}}
 if(step>0&&sel===d.rows.length-1&&d.rows[sel]?.s)add('Normaal')
};

function block(id,title,info,columns){
 const wrap=el($(id),'div','','block');el(wrap,'h2',title);if(info)el(wrap,'p',info);
 const t=el(wrap,'table'),tr=el(el(t,'thead'),'tr');columns.forEach(x=>el(tr,'th',x));return el(t,'tbody')
}
function row(t,items,cl=''){const tr=el(t,'tr','',cl);return items.map(x=>el(tr,'td',x))}
function ratePanel(){
 $('rates').replaceChildren();const wp=source(d);
 const t=block('rates','Arbeidstarieven',wp?'De bronprijzen blijven gelden tot je ze hier wijzigt.':'Een wijziging geldt voor alle regels met deze code in dit concept. De tariefkaart in CC blijft gelijk.',['Code','Herkomst','Tarief per uur (€)']);
 for(const [code,amt] of Object.entries(rates)){
  const a=row(t,['Tarief '+code,wp&&d.rows.some(r=>r.code===code&&r.n)?'WpCalc':activeRates[code]===amt?'CC':'Werkblad','']);
  input(a[2],'Tarief '+code,rates,code,{number:true,min:.01,step:2,after:v=>{for(let r of d.rows)if(r.code===code&&priced(r))r.t=v}})
 }
 const b=block('rates','Opslagen',wp?'Grondslag per post uit WpCalc.':'BouwCalc rekent elke volgende opslag over het voorgaande subtotaal.',['Post','Grondslag','Percentage (%)']);
 d.tail.forEach((s,i)=>{const a=row(b,[s.s,wp&&s.type===1?s.keys.map(j=>groups[j]).join(', '):i?'Vorig subtotaal':'Directe kosten','']);input(a[2],'Opslag '+(i+1),s,'p',{number:true,step:wp?8:2,max:100,special:()=>+(s.p*100).toFixed(8),after:v=>s.p=v/100})})
}
function tailPanel(){
 $('tail').replaceChildren();const wp=source(d);
 const t=block('tail','Staartblad',wp?'De bron gebruikt ongeronde bedragen tot en met het eindtotaal.':'Bedragen per kostenpost, met de opslagen in de volgorde van het staartblad.',['Kostenpost','Grondslag','Opslag','Bedrag']);
 groups.forEach((s,i)=>{if(i!==4||z.sums[i])row(t,[s,'','',euro(z.sums[i])])});
 row(t,['Directe kosten','','',euro(z.direct)],'strong');
 for(const [flag,label] of [['Stelpost','Waarvan stelposten'],['Verdisconteren','Waarvan te verdisconteren']]){
  const amount=d.rows.reduce((a,r,i)=>a+(priced(r)&&flagOf(r)===flag?z.seq[i][1]:0),0);
  if(amount)row(t,[label,'','',euro(cash(amount))])
 }
 z.tail.forEach(x=>row(t,[x.s,euro(x.base),fmt(x.p*100,6)+'%',euro(cash(x.amount))]));
 const diff=cash(z.e-z.direct-z.tail.reduce((a,x)=>a+cash(x.amount),0));
 if(diff)row(t,['Afronding','','',euro(diff)]);
 row(t,['Verkoopprijs excl. btw','','',euro(z.e)],'strong');
 if(wp)row(t,['Btw 21%','','',euro(z.vat)]);
 else for(let v of [0,9,21])if(z.net[v]){let n=z.net[v]*(z.direct?z.e/z.direct:1);row(t,['Btw '+v+'%',euro(n),'',euro(cash(n*v/100))])}
 row(t,['Totaal incl. btw','','',euro(z.i)],'strong')
}
function usedSections(doc,cfg){
 const used=new Set(),nodes=outline(doc.rows);
 doc.rows.forEach((r,i)=>{
  if(heading(r))return;
  if(!priced(r)&&(!r.s.trim()||!(flagOf(r)==='Notitie'?cfg.notes:cfg.text)))return;
  for(const p of nodes[i].parents)used.add(p)
 });
 return used
}
function sectionName(r){
 const code=r.classCode||r.g+(r.b?'.'+r.b:''),label=r.s.trimStart();
 return code&&[code+'. ',code+' '].some(prefix=>label.startsWith(prefix))?label:code+'  '+label
}
let skipUnused=false;
function overview(){
 $('overview').replaceChildren();const t=block('overview','Hoofdstukken en paragrafen','Klik op een omschrijving om naar de bijbehorende regels te gaan.',['Omschrijving','Uren','Arbeid','Materiaal','Materieel','Onderaann.','Overig','Directe kosten']);
 const budget=openBudget(d,z),used=usedSections(d,{notes:true,text:true});
 const split=v=>v.map(n=>n?euro(n/100):'–');
 const table=t.parentElement;table.classList.add('chapterSummary');
 const bar=el(table.parentElement,'div','','chapterBar');table.before(bar);
 const label=el(bar,'label'),toggleEmpty=el(label,'input');toggleEmpty.type='checkbox';toggleEmpty.checked=skipUnused;
 el(label,'span','Lege koppen verbergen');toggleEmpty.onchange=()=>{skipUnused=toggleEmpty.checked;overview()};
 const count=d.rows.filter((r,i)=>r.k==='Hoofdstuk'&&used.has(i)).length;
 el(bar,'span',count+' van '+d.rows.filter(r=>r.k==='Hoofdstuk').length+' hoofdstukken in gebruik');
 btn(bar,'Hoofdstaat afdrukken',()=>{if(layoutDirty&&!confirm('Niet-bewaarde wijzigingen in het afdruksjabloon verlaten?'))return;view('printView');setLayout(4)});
 
 const sections=new Map();
 d.rows.forEach((r,i)=>{if(!['Hoofdstuk','Paragraaf'].includes(r.k))return;if(skipUnused&&!used.has(i))return;
 const a=row(t,['',fmt(z.seq[i][0]),...split(budget.values[i]),euro(budget.sum(budget.values[i])/100)],r.k==='Hoofdstuk'?'strong':'');
 if(r.k==='Hoofdstuk')sections.set(i,{cell:a[0],children:[]});
 else sections.get(tree[i].parents[0])?.children.push(a[0].parentNode);
 const title=sectionName(r);
 a[0].classList.add('chapterDepth'+tree[i].parents.length);
 btn(a[0],title,()=>{view('sheet');focusRow(i)},r.k==='Hoofdstuk'?'groupLink':'groupLink subLink')});
 for(const [i,{cell,children}] of sections){
  if(!children.length)continue;
  const key=tree[i].key;
  const toggle=btn(cell,'',()=>{
   if(overviewFolded.has(key))overviewFolded.delete(key);else overviewFolded.add(key);
   syncGroup()
  },'foldRow');
  cell.prepend(toggle);
  function syncGroup(){
   const closed=overviewFolded.has(key);
   foldLabel(toggle,'Hoofdstuk '+chapterCode(d.rows[i]),closed);
   for(const tr of children)tr.hidden=closed
  }
  syncGroup()
 }
 if(budget.rounding)row(t,['Afronding','','','','','','',euro(budget.rounding/100)]);
 row(t,['Totaal',fmt(z.h),...split(budget.total),euro(z.direct)],'strong');
 distributionTable()
}
function view(id){
 if(bad.size){notice('Corrigeer eerst de rood gemarkeerde waarden.','err');return}
 for(const s of ['sheet','rates','tail','overview','list','printView'])$(s).hidden=id!==s;
 section=id;document.querySelectorAll('[data-panel]').forEach(x=>{x.classList.toggle('on',x.dataset.panel===id);x.setAttribute('aria-pressed',String(x.dataset.panel===id));x.setAttribute('aria-selected',String(x.dataset.panel===id))});
 $('open').classList.toggle('green',id==='list');$('stats').hidden=id==='list';$('save').hidden=id==='list';
 if(id==='printView')renderPrint();if(id==='rates')ratePanel();if(id==='tail')tailPanel();if(id==='overview')overview();if(id==='list')options();
 $('meta').hidden=broad||id==='list';$('external').hidden=broad||id==='list'||$('deal').value!=='link';$('collapse').hidden=id==='list'
}
for(let b of document.querySelectorAll('[data-panel]'))b.onclick=()=>view(b.dataset.panel);
$('collapse').onclick=()=>{broad=!broad;$('collapse').textContent=broad?'Projectvelden ↓':'Meer ruimte ↑';view(section)};
$('new').onclick=()=>ask(()=>{broad=false;$('collapse').textContent='Meer ruimte ↑';start();$('nr').focus()});
$('close').onclick=()=>view('sheet');
function options(){
 const f=$('filter').value.toLowerCase().trim(),box=$('options');box.replaceChildren();let matches=records.filter(r=>[r.Calculatienummer,r.Projectnaam,r.Opdrachtgever,r.Deal_ID].join(' ').toLowerCase().includes(f));
 if(!matches.length){el(box,'p',online?'Geen calculaties gevonden.':'CC wordt geladen.');return}
 const t=el(box,'table'),tr=el(el(t,'thead'),'tr');
 for(let s of ['Nummer','Project en opdrachtgever','Status','Uren','Excl. btw','Actie'])el(tr,'th',s);
 const body=el(t,'tbody');
 for(let r of matches){
  const a=row(body,['',r.Projectnaam||'—',r.Status,fmt(num(r.Arbeidsuren)),euro(num(r.Verkoopprijs)),'']);
  const url=report;
  btn(a[0],r.Calculatienummer,()=>ask(()=>loadDoc(r.ID)),'groupLink');
  el(a[0],'small','R'+(r.Revisie||1)+' · '+(r.Calc_herkomst||'CC'));el(a[1],'small',r.Opdrachtgever||'');
  if(r.Status==='Concept'&&!r.Offertenummer&&!r.Ketenstatus)btn(a[5],'Openen',()=>ask(()=>loadDoc(r.ID)));
  else{let b=el(a[5],'a','Inzien ↗');b.href=url;b.target='_top'}
 }
}
function busyState(on){busy=on;$('root').inert=on;update()}
async function loadDoc(id){
 busyState(true);notice('Calculatie en regels ophalen…','ok');
 try{
  const {c,packet}=await getDoc(id);start(packet,c)
 }catch(e){notice(e.message,'err',report)}
 finally{busyState(false)}
}
$('filter').oninput=options;
async function sync(initial=false){
 try{
   await connect();online=true;
   const [heads,tariffs]=await Promise.all([list(),rateList().catch(()=>({}))]);
   records=heads;activeRates=tariffs;const current=$('deal').value;
   if(current!=='link')setDeals(current);
   if(initial&&!dirty){rates=defaultRate();if(!base&&!source(d)&&d.rows[1])d.rows[1].t=rates.A}
   if(section==='list')options();
 }catch(e){notice('CC · '+e.message,'err',report)}finally{update()}
}
$('open').onclick=()=>{if(section==='list'){view('sheet');return}$('filter').value='';view('list');sync()};
$('reload').onclick=()=>{notice();sync()};
async function importFile(f){
 if(!f||busy)return;
 if(!/\.calc$/i.test(f.name)||f.size>16777216||!f.size){notice('Kies één WpCalc 29-bestand van maximaal 16 MB.','err');return}
 const previous=meta();busyState(true);notice('WpCalc controleren…','ok');
 try{
  const {read,original,pack}=CCWpCalc;let b=await f.arrayBuffer(),info={},a=read(b,info),tables=original(b);
  a.wp=await pack(tables,f.name);a.tariefkaart=Object.create(null);
  let t=tables.find(x=>x.name==='tarieven'),ix=k=>t.fields.findIndex(col=>col[0]===k);
  for(let r of t.rows)if(r[ix('uurtarief')]&&r[ix('tarief')]>0&&/^[A-Z0-9_-]{1,16}$/i.test(r[ix('tariefgroep')]))a.tariefkaart[r[ix('tariefgroep')]]=r[ix('tarief')];
  start(a,null,{...info,deal:previous.Deal_ID});
  if(previous.Deal_ID){$('project').value=previous.Projectnaam;$('client').value=previous.Opdrachtgever}
  if(cc){$('project').value=cc.title;$('client').value=cc.client}const precise=a.rows.some(r=>priced(r)&&(cash(r.q)!==r.q||cash(r.n)!==r.n));
  notice('WpCalc '+a.doc+' · '+a.rows.length+' regels en '+fmt(a.h)+' uur gecontroleerd. '+(precise?'Hoeveelheid en norm worden op vier decimalen getoond. ':'')+'Controleer project en CRM-deal voor opslag.',precise?'':'ok')
 }catch(e){notice('Import gestopt. '+(/^(Kies|Te veel|Onbekend|Meerdere|Afwijkende|Geen regels|Totaal|Kosten|Verschil|De verkoop)/.test(e.message)?e.message:'Dit bestand is geen ondersteund WpCalc 29-bestand.'),'err')}
 finally{busyState(false)}
}
$('file').onchange=()=>{const f=$('file').files[0];$('file').value='';if(f)ask(()=>importFile(f))};
document.addEventListener('dragover',e=>{e.preventDefault();$('drop').hidden=false});
document.addEventListener('dragleave',e=>{if(!e.relatedTarget)$('drop').hidden=true});
document.addEventListener('drop',e=>{e.preventDefault();$('drop').hidden=true;const f=e.dataTransfer.files;if(f.length===1)ask(()=>importFile(f[0]));else notice('Sleep één .calc-bestand naar het werkblad.')});
$('save').onclick=async()=>{
 if(!online||pending||busy||reason||$('save').disabled)return;
 const m=meta(),z0=compute(d);busyState(true);
 try{
  const c=await saveDoc(d,z0,m,rates);
  pending=false;dirty=false;records.unshift(c);verified=c.Calculatienummer;base=c;rev=m.Revisie+1;$('nr').value=nextNr(verified);updateHeader();
  notice(verified+' opgeslagen en gecontroleerd · '+d.rows.length+' regels · '+fmt(z0.h)+' uur · '+euro(z0.e)+' excl. btw. '+(cc?'Werkbladrevisie in CC. Offerte en bronregels zijn ongewijzigd.':'Op deze computer. Bewaar ook een bestand voor een andere browser.'),'ok',report)
 }catch(e){notice(e.message,'err')}
 finally{busyState(false)}
};
window.addEventListener('beforeunload',event=>{if(dirty||busy){event.preventDefault();event.returnValue=true}});

$('archive').onclick=()=>{
 if(busy||bad.size)return;
 const m=meta(),packet=workbook(d,m,rates);
 if(cc)packet.crmCopy={...printIdentity(),issuer:cc.issuer?.name?cc.issuer:{}};
 const blob=new Blob([JSON.stringify(packet)],{type:'application/json'});
 const a=el(document.body,'a');a.download=(m.Calculatienummer||'BouwCalc').replace(/[^a-zA-Z0-9._-]/g,'-')+'.cccalc';
 a.href=URL.createObjectURL(blob);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(a.href),30000)
};
$('restore').onchange=()=>{
 const f=$('restore').files[0];$('restore').value='';if(!f)return;
 ask(async()=>{
  busyState(true);
  try{
   if(f.size>1500000||!f.name.toLowerCase().endsWith('.cccalc'))throw Error('Kies een .cccalc-bestand van maximaal 1,5 MB.');
   const v=verify(JSON.parse(await f.text()),true);
   if(cc&&v.c.Deal_ID&&v.c.Deal_ID!==String(cc.deal))throw Error('Het bestand hoort bij een andere deal.');
   if(!cc&&validCopy(v.crmCopy,v.c.Deal_ID))v.packet.crmCopy=v.crmCopy;
   start(v.packet,null,{restore:true,title:v.c.Projectnaam,client:v.c.Opdrachtgever,deal:v.c.Deal_ID});
   if(!cc){rev=v.c.Revisie;$('nr').value=nextNr(v.c.Calculatienummer)}
   rates={...rates,...v.packet.tariefkaart};dirty=true;updateHeader();update();notice('Bestand ingelezen. Controleer het werkblad voor opslag.','ok')
  }catch(e){notice('Openen mislukt. '+e.message,'err')}finally{busyState(false)}
 })
};
// Layouts contain formatting choices only. Document data always comes from the active sheet.
const layoutFields=[
 ['client','Opdrachtgever'],['qty','Aantal en eenheid'],['norm','Norm en uurtarief'],['time','Arbeidsuren'],
 ['parts','Kosten per soort'],['price','Directe kosten'],['notes','Interne notities'],['text','Tekstregels'],
 ['skipEmpty','Lege koppen verbergen'],['fees','Staartkosten'],['vat','Btw en eindbedrag']
];
const basicLayout={paper:'auto',title:'Calculatie',foot:'',mode:'lines',client:true,qty:true,norm:true,time:true,
 skipEmpty:false,parts:true,price:true,notes:false,text:true,fees:true,vat:true};
const presets=[
 {name:'Volledige calculatie',...basicLayout},
 {name:'Samenvatting',...basicLayout,title:'Samenvatting',mode:'chapters',qty:false,norm:false,parts:false},
 {name:'Werkbon zonder prijzen',...basicLayout,title:'Werkbon',norm:false,price:false,parts:false,fees:false,vat:false},
 {name:'Open begroting',...basicLayout,title:'Open begroting',mode:'open',paper:'a3'},
 {name:'Hoofdstaat',...basicLayout,title:'Hoofdstaat',mode:'sections',paper:'a4',qty:false,norm:false,text:false,skipEmpty:false}
];
const layoutKey='BouwCalc.print.v1.'+(cc?'office':'local');
const printArea=$('printSheet'),controls=$('printControls'),layoutSelect=$('layoutSelect'),printStatus=$('printStatus');
const fields={};
// Templates never own a CRM identity. The offline copy belongs to one deal.
const addressKeys={street:255,zip:32,city:128};
function logoOK(s){
 return typeof s==='string'&&(!s||(s.length<=100023&&/^data:image\/(?:png;base64,iVBORw0KGgo|jpeg;base64,\/9j\/)[A-Za-z0-9+/]+=*$/.test(s)))
}
function printIdentity(){
 if(cc)return {deal:String(cc.deal),issuer:cc.issuer,customer:{...cc.address,name:cc.client,logo:cc.clientLogo}};
 return d.crmCopy?.deal===dealId()&&dealId()?d.crmCopy:null
}
function validCopy(x,id){
 if(!id||!x||x.deal!==id)return false;
 return [x.issuer,x.customer].every(p=>p&&typeof p==='object'&&!Array.isArray(p)&&
  Object.entries(p).every(([k,v])=>k==='logo'?logoOK(v):typeof v==='string'&&
   (k==='name'?v.length<=255:Object.hasOwn(addressKeys,k)&&v.length<=addressKeys[k])))
}
function customerOK(p){
 return p&&typeof p==='object'&&!Array.isArray(p)&&Object.keys(p).every(k=>
  k==='logo'?logoOK(p.logo):Object.hasOwn(addressKeys,k)&&typeof p[k]==='string'&&p[k].length<=addressKeys[k])
}
function drawParties(cfg,m){
 const copy=printIdentity(),issuer=copy?.issuer||{},customer=copy?.customer||{};
 const wrap=el(printArea,'div','','printParties');
 for(const [label,name,info,logo] of [['Organisatie',issuer.name,issuer,issuer.logo],['Opdrachtgever',copy?customer.name:m.Opdrachtgever,customer,customer.logo]]){
  if(label==='Opdrachtgever'&&!cfg.client)continue;
  const town=[info.zip,info.city].filter(Boolean).join('  ');
  if(!name&&!info.street&&!town&&!logo)continue;
  const card=el(wrap,'div','','printParty');
  if(logo&&logoOK(logo)){const img=el(card,'img');img.alt='Logo '+label;img.src=logo}
  const text=el(card,'div');el(text,'small',label);
  if(name)el(text,'strong',name);if(info.street)el(text,'div',info.street);if(town)el(text,'div',town)
 }
}


let layouts=[],chosen=0,layoutDirty=false;
function validLayout(x){
 return x&&logoOK(x.logo??'')&&Object.keys(addressKeys).every(k=>typeof (x[k]??'')==='string'&&(x[k]??'').length<=addressKeys[k])&&[undefined,'auto','a3','a4'].includes(x.paper)&&['lines','open','sections','chapters'].includes(x.mode)&&['name','title','foot'].every(k=>typeof x[k]==='string'&&x[k].length<=240)
  &&layoutFields.every(([key])=>typeof x[key]==='boolean')
}
function readLayouts(){
 const list=JSON.parse(localStorage.getItem(layoutKey)||'[]');
 if(Array.isArray(list))for(const item of list)if(item&&item.skipEmpty===undefined)item.skipEmpty=false;
 if(!Array.isArray(list)||!list.every(validLayout))throw Error();
 return list.map(({brand,street,zip,city,logo,...layout})=>layout)
}
function layoutValues(){
 const data={};
 for(const [key,f] of Object.entries(fields))data[key]=f.type==='checkbox'?f.checked:f.value.trim();
 return data
}
function setLayout(index){
 const all=presets.concat(layouts);
 chosen=index;layoutSelect.replaceChildren();
 all.forEach((v,i)=>opt(layoutSelect,i,v.name));layoutSelect.value=String(index);
 for(const [key,f] of Object.entries(fields)){
  if(f.type==='checkbox')f.checked=all[index][key];
  else f.value=key==='name'&&index<presets.length?'':(all[index][key]??basicLayout[key])
 }
 $('layoutUpdate').disabled=index<presets.length;
 layoutDirty=false;printStatus.textContent='';renderPrint()
}
function saveLayout(copy){
 const value=layoutValues(),n=chosen-presets.length;
 if(!value.name){printStatus.textContent='Geef je sjabloon een naam.';fields.name.focus();return}
 if(!copy&&n<0)return;
 if(presets.concat(layouts).some((x,i)=>(copy||i!==chosen)&&x.name.toLowerCase()===value.name.toLowerCase())){
  printStatus.textContent='Kies een andere naam voor de kopie.';return
 }
 try{
  if(JSON.stringify(readLayouts())!==JSON.stringify(layouts)){
   printStatus.textContent='Sjablonen zijn elders gewijzigd. Bewaar je calculatie en vernieuw de pagina.';return
  }
  const next=layouts.slice(),pos=copy?next.length:n;
  next[pos]=value;
  localStorage.setItem(layoutKey,JSON.stringify(next));layouts=next;
  setLayout(presets.length+pos);printStatus.textContent='Sjabloon bewaard in deze browser.'
 }catch{printStatus.textContent='Sjabloon opslaan is niet mogelijk in deze browser.'}
}
function setupPrint(){
 for(const [key,label,max] of [['name','Naam van je sjabloon',60],['title','Titel',90],['foot','Voettekst',240]]){
  const l=el(controls,'label',label);const field=fields[key]=el(l,'input');field.maxLength=max;
  if(key==='name')field.placeholder='Bijv. Onderhoud per blok'
 }
 const paper=fields.paper=el(el(controls,'label','Papierformaat'),'select');
 for(const [v,s] of [['auto','Printer volgen · PDF op A4'],['a3','A3 liggend'],['a4','A4 liggend']])opt(paper,v,s);
 const mode=fields.mode=el(el(controls,'label','Regelniveau'),'select');
 for(const [v,s] of [['lines','Alle regels'],['open','Open begroting'],['sections','Hoofdstukken en paragrafen'],['chapters','Alleen hoofdstukken']])opt(mode,v,s);
 el(controls,'p',cc?'Afzender uit CRM · opdrachtgever via de deal. Bij export gaan de adresgegevens en logo’s mee.':'Bij een CC-export volgen de adresgegevens en logo’s uit de gekoppelde deal op het moment van export.');
 const list=el(controls,'fieldset');el(list,'legend','Op de uitdraai');
 for(const [key,label] of layoutFields){
  const l=el(list,'label'),f=fields[key]=el(l,'input');f.type='checkbox';el(l,'span',label)
 }
 controls.oninput=()=>{layoutDirty=true;printStatus.textContent='Aangepast · nog niet bewaard';renderPrint()};
 layoutSelect.onchange=()=>{
  if(layoutDirty&&!confirm('Wijzigingen aan dit sjabloon laten vervallen?')){layoutSelect.value=String(chosen);return}
  setLayout(+layoutSelect.value)
 };
 $('layoutCopy').onclick=()=>saveLayout(true);
 $('layoutUpdate').onclick=()=>saveLayout(false);
 $('directPdf').onclick=async()=>{
  const btn=$('directPdf'),cfg=layoutValues(),size=cfg.paper==='a3'?'A3':'A4';
  btn.disabled=true;
  try{
   renderPrint();
   const bytes=await worksheetPdf(printArea.cloneNode(true),size);
   const url=URL.createObjectURL(new Blob([bytes],{type:'application/pdf'}));
   const a=el(document.body,'a');a.href=url;a.download=(cfg.title||'Calculatie').replace(/[^a-zA-Z0-9_-]+/g,'-')+'-'+size+'.pdf';
   a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),30000);
   printStatus.textContent='PDF gemaakt · '+size+' liggend'
  }catch(e){printStatus.textContent='PDF maken mislukt. Controleer de tekst en logo’s of kies Afdrukken.'}
  finally{btn.disabled=false}
 };
 $('printNow').onclick=async()=>{
  const button=$('printNow');button.disabled=true;
  try{
   const images=Array.from(printArea.querySelectorAll('img'));
   await Promise.all(images.map(img=>img.decode()));
   if(section==='printView'&&images.every(img=>img.isConnected))window.print()
  }catch{printStatus.textContent='Een logo kon niet geladen worden. Controleer de CRM-relatie.'}
  finally{button.disabled=false}
 };
 try{layouts=readLayouts()}catch{printStatus.textContent='Alleen standaardsjablonen beschikbaar.'}
 setLayout(0)
}
// Sum the visible cents, leaving source precision and the commercial calculation intact.
function openBudget(doc,tot){
 const wp=source(doc),nodes=outline(doc.rows),groups=new Map(),allowances=[];
 const zero=()=>[0,0,0,0,0];
 const add=(target,v)=>v.forEach((amount,k)=>target[k]+=amount);
 const sum=v=>v.reduce((a,b)=>a+b,0);
 const total=zero(),values=doc.rows.map(zero);
 const centsOf=n=>Math.round(cash(n)*100);
 const key=r=>JSON.stringify([r.g,r.k==='Paragraaf'?r.b:null]);
 doc.rows.forEach((r,i)=>{
  if(!priced(r))return;
  const [labor,material,equipment,sub,allowance,other]=wp?parts(r,r.q,r.q,true):nativeParts(r).values;
  const v=[labor,material+allowance,equipment,sub,other].map(centsOf);
  values[i]=v;add(total,v);
  if(wp){
   for(const id of [key(r),key({...r,k:'Paragraaf'})]){
    if(!groups.has(id))groups.set(id,zero());
    add(groups.get(id),v)
   }
  }else for(const parent of nodes[i].parents)add(values[parent],v);
  if(flagOf(r)==='Stelpost'||r.c===4)allowances.push({name:r.s,amount:sum(v)})
 });
 doc.rows.forEach((r,i)=>{
  if(!heading(r))return;
  if(wp)values[i]=groups.get(key(r))||zero();
  else if(r.k==='Subtotaal')values[i]=values[nodes[i].parents.at(-1)]||zero()
 });
 return {values,total,sum,allowances,rounding:centsOf(tot.direct)-sum(total)}
}
function renderPrint(){
 const cfg=layoutValues(),m=meta(),tot=compute(d);
 document.documentElement.dataset.sheetPaper=cfg.paper;
 const open=cfg.mode==='open',detail=open||cfg.mode==='lines',costs=cfg.parts;
 const used=cfg.skipEmpty?usedSections(d,detail?cfg:{...cfg,text:true}):null;
 const budget=open||costs?openBudget(d,tot):null;
 for(const key of ['qty','norm','notes','text'])fields[key].disabled=!detail;
 printArea.replaceChildren();
 const mast=el(printArea,'div','','printMast');
 el(mast,'b',cfg.title||'Calculatie');el(mast,'span',new Date().toLocaleDateString('nl-NL'));
 drawParties(cfg,m);
 el(printArea,'h3',m.Projectnaam);
 el(printArea,'p',[m.Calculatienummer,'R'+m.Revisie].filter(Boolean).join('   ·   '));
 if(open&&costs)el(printArea,'p','Bedragen in euro’s. Onder elk bedrag staat de prijs per eenheid. Bij arbeid is dit de norm × het uurtarief.','budgetHint');
 const table=el(printArea,'table'),head=el(el(table,'thead'),'tr'),body=el(table,'tbody');
 const labels=['Omschrijving'];
 if(detail&&cfg.qty)labels.push('Aantal','Eenh.');
 if(detail&&cfg.norm)labels.push('Norm','€/uur');
 if(cfg.time)labels.push('Uren');
 if(costs)labels.push('Arbeid','Materiaal','Materieel','Onderaann.','Overig');
 if(cfg.price)labels.push('Direct €');
 table.classList.toggle('manyColumns',labels.length>=8);
 for(const key of labels)el(head,'th',key);
 const money=n=>cents(cash(n));
 const line=(name,values,cl='')=>{
  const tr=el(body,'tr','',cl);
  el(tr,'td',name).colSpan=labels.length-values.length;
  for(const x of values)el(tr,'td',x);
  return tr
 };
 const summary=(name,h,v,cl,split)=>{
  const cells=[];
  if(cfg.time)cells.push(fmt(h));
  if(costs)cells.push(...(split?split.map(n=>money(n/100)):['','','','','']));
  if(cfg.price)cells.push(money(v));
  return line(name,cells,cl)
 };
 const wp=source(d);
 d.rows.forEach((r,i)=>{
  const [hours,value]=tot.seq[i];
  if(heading(r)){
   if(used&&!used.has(r.k==='Subtotaal'?tree[i].parents.at(-1):i))return;
   if(r.k==='Subtotaal'&&!detail||r.k==='Paragraaf'&&cfg.mode==='chapters')return;

   const split=budget?.values[i];
   const headRow=summary(r.k==='Subtotaal'?r.s:sectionName(r),hours,budget?budget.sum(split)/100:value,r.k==='Hoofdstuk'?'printChapter':'printGroup',split);if(r.k==='Paragraaf')headRow.cells[0].classList.add('chapterDepth'+tree[i].parents.length);return
  }
  if(!detail)return;
  if(!priced(r)){
   const note=flagOf(r)==='Notitie';
   if(note?cfg.notes:cfg.text)line((note?'Notitie · ':r.k==='Verdisconteerd'?'Verdisconteerd · ':'')+r.s,[],'printText');
   return
  }
  const a=[];
  if(cfg.qty)a.push(fmt(r.q),r.u);
  if(cfg.norm)a.push(fmt(r.n),money(r.t));
  if(cfg.time)a.push(fmt(hours));
  if(costs)for(const n of budget.values[i])a.push(n?money(n/100):'–');
  if(cfg.price)a.push(money(budget?budget.sum(budget.values[i])/100:value));
  const tag=flagOf(r)||(r.k==='Normaal'?'':r.k);
  const tr=line((tag?tag+' · ':'')+r.s+(r.f&&r.f!==1?' (× '+fmt(r.f)+')':''),a)
  if(open&&costs){
   const offset=tr.cells.length-5-Number(cfg.price);
   [r.n*r.t,...units(r)].forEach((n,j)=>{
    if(n)el(tr.cells[offset+j],'small','à '+fmt(n,6),'budgetUnit')
   });
   if(!wp&&(r.mult!==undefined&&r.mult!==1||r.waste||r.pack)){
    el(tr.cells[0],'small','Materiaal × '+fmt(r.mult??1)+' · verlies '+fmt(r.waste||0)+'%'+(r.pack?' · verpakking '+fmt(r.pack):''),'budgetUnit')
   }
  }
 });
 if(budget&&cfg.price&&budget.rounding)line('Afronding van de getoonde regelbedragen',[money(budget.rounding/100)],'printText');
 if(cfg.time||cfg.price||costs)summary('Totaal',tot.h,tot.direct,'printTotal',budget?.total);
 if(cfg.fees||cfg.vat){
  const totals=el(printArea,'div','','printTotals');
  const pair=(label,value,cl='')=>{const p=el(totals,'div','',cl);el(p,'span',label);el(p,'b',euro(cash(value)))};
  if(cfg.fees){
   pair('Directe kosten',tot.direct);
   tot.tail.forEach(x=>{if(x.p)pair(x.s+'  '+fmt(100*x.p,open?8:4)+'%'+(open?' over '+euro(cash(x.base)):''),x.amount)});
   const diff=cash(tot.e-tot.direct-tot.tail.reduce((a,x)=>a+cash(x.amount),0));if(diff)pair('Afronding',diff)
  }
  pair('Exclusief btw',tot.e,'printSum');
  if(cfg.vat){
   if(wp)pair('Btw 21%',tot.vat);
   else for(const rate of [9,21])if(tot.net[rate])pair('Btw '+rate+'%',tot.net[rate]*(tot.direct?tot.e/tot.direct:1)*rate/100);
   pair('Inclusief btw',tot.i,'printSum')
  }
 }
 if(open&&cfg.price&&budget.allowances.length){
  const list=el(printArea,'table','','allowanceList'),row=el(el(list,'thead'),'tr');
  el(row,'th','Stelposten · al opgenomen in de directe kosten');el(row,'th','Bedrag excl. opslagen en btw');
  const body=el(list,'tbody');
  for(const entry of budget.allowances){
   const tr=el(body,'tr');el(tr,'td',entry.name);el(tr,'td',euro(entry.amount/100))
  }
  const last=el(body,'tr','','printTotal');el(last,'td','Totaal stelposten');
  el(last,'td',euro(budget.sum(budget.allowances.map(x=>x.amount))/100))
 }
 if(cfg.foot)el(printArea,'p',cfg.foot,'printFoot')
}
setupPrint();


start();
async function boot(){
 const status=el($('views'),'span',cc?'CC · Werkblad':'Lokale proef','ccMode');
 $('views').insertBefore(status,$('origin'));
 await sync(true);
 if(!online||dirty||busy||base||section!=='sheet')return;
 if(cc){
  if(records.length)await loadDoc(records[0].ID);
  else if(cc.existing){
   if(cc.native){start(cc.native,null,{title:cc.title,client:cc.client,restore:true});notice('Kopie van de CC-regels. Een werkbladrevisie laat de bron intact.','ok')}
   else notice('Dit concept gebruikt speciale CC-regels. Open de bron in CC. Een nieuw werkblad blijft apart beschikbaar.','',report)
  }
  if(cc.stale)notice('De CC-bron is gewijzigd. Controleer de oorspronkelijke calculatie voor verdere verwerking.','',report)
 }else if(!records.length){
  $('nr').value='CC-001';$('project').value='Proefcalculatie';
  Object.assign(d.rows[0],{s:'Kozijnen',system:'free',classCode:'01'});
  Object.assign(d.rows[1],{s:'Kozijn herstellen',q:10,n:.25,t:47.50,p:21.20});
  draw();update()
 }
}
boot();
})();
