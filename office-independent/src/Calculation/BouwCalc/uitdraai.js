'use strict';
async function worksheetPdf(root,size){
 const {PDFDocument,StandardFonts,rgb,PageSizes}=window.PDFLib;
 const pdf=await PDFDocument.create(),regular=await pdf.embedFont(StandardFonts.Helvetica),bold=await pdf.embedFont(StandardFonts.HelveticaBold);
 const [H,W]=PageSizes[size],M=32,B=W-M*2,limit=H-42,F=size==='A3'?10:8;
 const ink=rgb(.08,.18,.24),muted=rgb(.29,.38,.43),green=rgb(.01,.39,.35),white=rgb(1,1,1),tint=rgb(.87,.94,.93),pale=rgb(.95,.97,.98);
 let page,y;
 // Helvetica uses WinAnsi. Preserve operators and expose unrepresentable glyphs by code point.
 const available=new Set(regular.getCharacterSet());
 const symbols={'≥':'>=','≤':'<=','≠':'!=','≈':'~','−':'-','∅':'Ø','⌀':'Ø','㎡':'m²','㎥':'m³','→':'->','↔':'<->','⁴':'^4','₂':'_2','λ':'lambda','Δ':'delta','Ω':'ohm'};
 function clean(value){
  const text=String(value??'').normalize('NFC').replace(/\s+/g,' ').trim();
  return Array.from(text,ch=>{
   const cp=ch.codePointAt(0);
   return available.has(cp)?ch:symbols[ch]??('[U+'+cp.toString(16).toUpperCase().padStart(4,'0')+']')
  }).join('')
 }
 const content=sel=>clean(root.querySelector(sel)?.textContent);
 const title=content('.printMast b'),project=content('h3'),ref=content(':scope > p'),date=content('.printMast span');
 pdf.setTitle([title,project].filter(Boolean).join(' - '));pdf.setCreator('CompanyControl BouwCalc');
 const len=(v,f=F,font=regular)=>font.widthOfTextAtSize(v,f);
 function draw(v,x,t,f=F,font=regular,color=ink,right=false){
  if(v)page.drawText(v,{x:right?x-len(v,f,font):x,y:H-t-f,font,size:f,color})
 }
 function rect(x,t,w,h,color){page.drawRectangle({x,y:H-t-h,width:w,height:h,color})}
 function wrap(s,w,f=F,font=regular){
  const out=[];let line='';
  for(let word of clean(s).split(' ')){
   if(line&&len(line+' '+word,f,font)>w){out.push(line);line=''}
   while(len(word,f,font)>w){let k=1;while(k<word.length&&len(word.slice(0,k+1),f,font)<=w)k++;out.push(word.slice(0,k));word=word.slice(k)}
   line+=(line?' ':'')+word
  }
  return [...out,line]
 }
 function paragraph(s,w,f=F,font=regular,col=ink,x=M){
  for(const l of wrap(s,w,f,font)){if(y+f+3>limit)newPage();draw(l,x,y,f,font,col);y+=f+3}
 }
 function newPage(){
  page=pdf.addPage([W,H]);y=22;
  draw([date,ref].filter(Boolean).join('   /   '),W-M,y+3,8,regular,muted,true);
  paragraph(title,B-235,15,bold,green);y+=3;
  if(project)paragraph(project,B,11,bold);
  y+=5;rect(M,y,B,1.3,green);y+=9
 }
 newPage();
 const start=y;let bottom=y;
 for(const [i,card] of [...root.querySelectorAll('.printParty')].entries()){
  y=start;let x=M+i*B/2,w=B/2-10;
  const img=card.querySelector('img');
  if(img){const logo=await (/^data:image\/png/.test(img.src)?pdf.embedPng(img.src):pdf.embedJpg(img.src)),dim=logo.scaleToFit(68,42);page.drawImage(logo,{x,y:H-y-dim.height,...dim});x+=76;w-=76;bottom=Math.max(bottom,y+dim.height)}
  for(const c of card.querySelector('div').children){
   if(c.children.length)continue;
   paragraph(c.textContent,w,8,c.tagName==='STRONG'?bold:regular,c.tagName==='SMALL'?green:ink,x)
  }
  bottom=Math.max(bottom,y)
 }
 y=bottom+(bottom>start?9:0);
 if(content('.budgetHint')){paragraph(content('.budgetHint'),B,F-1,regular,muted);y+=6}
 function table(t){
  const head=[...t.tHead.rows[0].cells].map(c=>clean(c.textContent)),n=head.length;
  const rows=[...t.tBodies[0].rows].map(r=>({cl:r.className,cells:[...r.cells].map(c=>({span:c.colSpan,v:clean([...c.childNodes].filter(v=>v.nodeType===3).map(v=>v.textContent).join(' ')),sub:clean(c.querySelector('small')?.textContent)}))}));
  let f=F,widths;
  for(;;){
   widths=head.map((v,j)=>j?len(v,f,bold)+10:0);
   for(const r of rows)r.cells.slice(1).forEach((c,j)=>{const k=r.cells[0].span+j;widths[k]=Math.max(widths[k],len(c.v,f,bold)+9,len(c.sub,f-1,regular)+9)});
   widths[0]=B-widths.reduce((a,b)=>a+b,0);
   if(widths[0]>B*.26||f<=6)break;f-=.25
  }
  if(widths[0]<80)throw Error('width');
  if(n>1&&widths[0]>B*.5&&n>6){const extra=(widths[0]-B*.5)/(n-1);widths=widths.map((w,j)=>j?w+extra:B*.5)}
  function header(){
   rect(M,y,B,f+10,green);let x=M;
   head.forEach((v,j)=>{x+=widths[j];draw(v,j?x-4:M+4,y+4,f,bold,white,!!j)});y+=f+10
  }
  for(const r of rows){
   r.strong=/printChapter|printTotal/.test(r.cl);r.group=r.cl==='printGroup';
   const first=r.cells[0],w=widths.slice(0,first.span).reduce((a,b)=>a+b,0);
   r.font=r.strong||r.group?bold:regular;r.indent=r.group?11:4;
   r.lines=wrap(first.v,w-r.indent-5,f,r.font);
   r.extra=first.sub?wrap(first.sub,w-10,f-1):[];
   r.h=Math.max(r.lines.length+r.extra.length,r.cells.slice(1).some(c=>c.sub)?2:1)*(f+2)+5
  }
  if(y+f+10+(rows[0]?.h||0)+(rows[1]?.h||0)>limit)newPage();
  header();
  for(const [i,r] of rows.entries()){
   let keep=r.h;
   for(let j=i;j<rows.length-1&&(/printChapter|printGroup/.test(rows[j].cl)||j===rows.length-2||rows[j].cells[0].v.startsWith('Afronding'));j++)keep+=rows[j+1].h;
   if(rows[i+1]?.cells[0].v.startsWith('Subtotaal'))keep=Math.max(keep,r.h+rows[i+1].h)
   if(r.group&&!r.cells[0].v.startsWith('Subtotaal')){
    let block=r.h;
    for(const child of rows.slice(i+1)){
     if(child.group||child.strong){if(child.cells[0].v.startsWith('Subtotaal'))block+=child.h;break}
     block+=child.h
    }
    if(block<H*.35&&!rows[i-1]?.cl.includes('printChapter'))keep=Math.max(keep,block)
   }
   if(y+Math.min(keep,limit-100)>limit){
    newPage();
    if(r.cl!=='printChapter'&&r.cl!=='printTotal'){
     const prev=rows.slice(0,i).reverse(),chapter=prev.find(x=>x.cl==='printChapter');
     if(chapter){
      const section=prev.find(x=>x.group||x.cl==='printChapter');
      const context=[chapter.cells[0].v,!r.group&&section?.group&&!section.cells[0].v.startsWith('Subtotaal')?section.cells[0].v:''].filter(Boolean).join('   /   ');
      paragraph(context+'   ·   vervolg',B,f,bold,green);y+=4
     }
    }
    header()
   }
   if(y+r.h>limit)throw Error('row');
   if(r.strong||r.group||i%2)rect(M,y,B,r.h,r.strong?tint:r.group?pale:rgb(.98,.985,.99));
   r.lines.forEach((v,j)=>draw(v,M+r.indent,y+2+j*(f+2),f,r.font));
   r.extra.forEach((v,j)=>draw(v,M+4,y+2+(j+r.lines.length)*(f+2),f-1,regular,muted));
   let x=W-M;
   for(let j=r.cells.length-1;j>0;j--){
    const c=r.cells[j];draw(c.v,x-4,y+2,f,r.font,ink,true);draw(c.sub,x-4,y+4+f,f-1,regular,muted,true);x-=widths[n-r.cells.length+j]
   }
   y+=r.h;rect(M,y-.4,B,.4,tint)
  }
  y+=10
 }
 table(root.querySelector('table'));
 const pairs=[...root.querySelectorAll('.printTotals > div')],tw=B*.54;
 const amounts=pairs.map(p=>({lines:wrap(p.firstChild.textContent,tw-130,F,bold),v:clean(p.lastChild.textContent),hi:p.classList.contains('printSum')}));
 const height=a=>a.lines.length*(F+2)+5;
 if(y+amounts.reduce((a,p)=>a+height(p),0)>limit)newPage();
 for(const [i,p] of amounts.entries()){
  const h=height(p);if(y+h>limit)newPage();
  const last=i===amounts.length-1&&p.hi;
  if(p.hi)rect(W-M-tw,y,tw,h,last?green:tint);
  p.lines.forEach((v,j)=>draw(v,W-M-tw+5,y+2+j*(F+2),F,p.hi?bold:regular,last?white:ink));
  draw(p.v,W-M-5,y+2,F,bold,last?white:ink,true);y+=h
 }
 if(root.querySelector('.allowanceList')){y+=10;table(root.querySelector('.allowanceList'))}
 if(content('.printFoot')){y+=8;paragraph(content('.printFoot'),B,F,regular,muted)}
 const pages=pdf.getPages();pages.forEach((p,i)=>{page=p;rect(M,H-30,B,.6,tint);draw('CompanyControl   /   BouwCalc',M,H-24,8,bold,green);draw(size+'   /   '+(i+1)+' van '+pages.length,W-M,H-24,8,regular,muted,true)});
 return pdf.save()
}
