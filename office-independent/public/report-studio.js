(() => {
'use strict';
const labels = {text:'Tekst',photo:'Foto',annotation:'Annotatie',table:'Tabel',chart:'Grafiek',risk_matrix:'Risicomatrix',cost_estimate:'Kostenraming',page_break:'Pagina-einde'};
function init(root) {
 const draft = JSON.parse(root.dataset.draft);
 const chapters = draft.chapters;
 let selected = chapters[0]?.id, dragged = null;
 const q = s => root.querySelector(s);
 const node = (tag, text) => {const e=document.createElement(tag); if(text!==undefined)e.textContent=text; return e;};
 const button = (label, action) => {const b=node('button',label);b.type='button';b.addEventListener('click',action);return b;};
 const id = () => crypto.randomUUID();
 const changed = () => {root.dataset.draft=JSON.stringify(draft);q('[data-report-status]').textContent='Concept — niet opgeslagen';root.dispatchEvent(new CustomEvent('report:draft-change',{bubbles:true,detail:JSON.parse(root.dataset.draft)}));};
 function move(from, blockId, to, position) {
   const index=from.blocks.findIndex(b=>b.id===blockId);
   if(index<0)return;
   const [block]=from.blocks.splice(index,1);
   to.blocks.splice(Math.max(0,Math.min(position,to.blocks.length)),0,block);
   changed();render();
 }
 function render(){
  const nav=q('[data-report-chapters]'), pages=q('[data-report-pages]'), tools=q('[data-report-tools]');
  nav.replaceChildren();pages.replaceChildren();tools.replaceChildren();
  for(const chapter of chapters){
   const link=button(chapter.title,()=>{selected=chapter.id;render();pages.querySelectorAll('article')[chapters.indexOf(chapter)]?.scrollIntoView({block:'start'});});
   link.setAttribute('aria-pressed',String(selected===chapter.id));nav.append(link);
   const page=node('article');page.style.cssText='background:white;color:#24354a;max-width:210mm;min-height:297mm;padding:8%;box-sizing:border-box;margin-bottom:1rem;border:1px solid #ddd';
   page.append(node('h2',chapter.title));
   page.addEventListener('dragover',e=>{if(dragged)e.preventDefault();});
   page.addEventListener('drop',e=>{if(!dragged)return;e.preventDefault();const d=dragged;dragged=null;move(d.chapter,d.id,chapter,chapter.blocks.length);});
   chapter.blocks.forEach((block,index)=>{
    const box=node('section');box.append(node('h3',labels[block.type]||block.type));
    const handle=button('Verplaatsen',()=>{});handle.draggable=true;handle.setAttribute('aria-label','Sleep blok naar gewenste positie');
    handle.addEventListener('dragstart',e=>{dragged={chapter,id:block.id};e.dataTransfer.setData('text/plain',block.id);e.dataTransfer.effectAllowed='move';});
    handle.addEventListener('dragend',()=>{dragged=null;});
    box.addEventListener('dragover',e=>{if(dragged)e.preventDefault();});
    box.addEventListener('drop',e=>{if(!dragged)return;e.preventDefault();e.stopPropagation();const d=dragged;dragged=null;const offset=d.chapter===chapter&&chapter.blocks.findIndex(b=>b.id===d.id)<index?1:0;move(d.chapter,d.id,chapter,index-offset);});
    box.append(handle);
    if(block.type==='text'){
     const input=node('textarea');input.value=block.data.text||'';input.setAttribute('aria-label','Rapporttekst');input.style.width='100%';
     input.addEventListener('input',()=>{block.data.text=input.value;changed();});box.append(input);
    }else if(block.type==='page_break'){box.append(node('hr'));}
    else{
     const fields={photo:['document_id','caption'],annotation:['document_id','description','x','y'],table:['title','rows'],chart:['title','values'],risk_matrix:['description','probability','impact'],cost_estimate:['description','quantity','unit','unit_price']};
     const names={document_id:'Document-ID',caption:'Bijschrift',description:'Omschrijving',x:'X (%)',y:'Y (%)',title:'Titel',rows:'Tabelregels',values:'Grafiekwaarden',probability:'Kans (1–5)',impact:'Impact (1–5)',quantity:'Hoeveelheid',unit:'Eenheid',unit_price:'Eenheidsprijs'};
     for(const key of fields[block.type]||[]){
      const label=node('label',names[key]+' ');
      const input=node(['rows','values','description'].includes(key)?'textarea':'input');
      input.value=block.data[key]??'';
      input.addEventListener('input',()=>{block.data[key]=input.value;changed();});
      label.append(input);box.append(label,node('br'));
     }
    }
    const up=button('Omhoog',()=>move(chapter,block.id,chapter,index-1));up.disabled=index===0;
    const down=button('Omlaag',()=>move(chapter,block.id,chapter,index+1));down.disabled=index===chapter.blocks.length-1;
    box.append(up,down,button('Verwijderen',()=>{if(confirm('Blok verwijderen?')){chapter.blocks.splice(index,1);changed();render();}}));
    page.append(box);
   });pages.append(page);
  }
  for(const [type,label] of Object.entries(labels)){
   const b=button(label,()=>{const chapter=chapters.find(c=>c.id===selected);if(!chapter)return;chapter.blocks.push({id:id(),type,data:{}});changed();render();});
   b.disabled=!selected;tools.append(b);
  }
 }
 q('[data-report-add-chapter]').addEventListener('click',()=>{const title=prompt('Naam hoofdstuk')?.trim();if(!title)return;selected=id();chapters.push({id:selected,title,blocks:[]});changed();render();});
 render();
}
function boot(){document.querySelectorAll('[data-report-studio]').forEach(init);}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
})();
