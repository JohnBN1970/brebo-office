(() => {
'use strict';
const labels = {text:'Tekst',photo:'Foto',annotation:'Annotatie',table:'Tabel',chart:'Grafiek',risk_matrix:'Risicomatrix',cost_estimate:'Kostenraming',page_break:'Pagina-einde'};
function init(root) {
 const draft = JSON.parse(root.dataset.draft);
 const chapters = draft.chapters;
 let selected = chapters[0]?.id, dragged = null, toolDrag = null, photoDrag = null;
 const addBlock = (chapter,type,position=chapter.blocks.length,data={}) => {const block={id:id(),type,data};chapter.blocks.splice(position,0,block);changed();render();root.querySelector('[data-block-id="'+block.id+'"] textarea, [data-block-id="'+block.id+'"] input')?.focus();};
 const q = s => root.querySelector(s);
 const node = (tag, text) => {const e=document.createElement(tag); if(text!==undefined)e.textContent=text; return e;};
 const button = (label, action) => {const b=node('button',label);b.type='button';b.addEventListener('click',action);return b;};
 const id = () => crypto.randomUUID();
 const controls=node('div');controls.className='report-workbench-controls';
 const toggle=(label,cls)=>{const b=button(label,()=>{const active=root.classList.toggle(cls);b.setAttribute('aria-pressed',String(active));});b.setAttribute('aria-pressed','false');return b;};
 const zoom=node('select');zoom.setAttribute('aria-label','Zoom werkblad');
 for(const value of [75,90,100,110,125]){const o=node('option',value+'%');o.value=String(value);zoom.append(o);}
 zoom.value='100';zoom.addEventListener('change',()=>root.style.setProperty('--report-zoom',String(Number(zoom.value)/100)));
 controls.append(toggle('Hoofdstukken','report-hide-chapters'),toggle('Instrumenten','report-hide-tools'),zoom);
 root.querySelector('[data-report-status]').after(controls);
 const changed = () => {root.dataset.draft=JSON.stringify(draft);q('[data-report-status]').textContent='Concept — niet opgeslagen';root.dispatchEvent(new CustomEvent('report:draft-change',{bubbles:true,detail:JSON.parse(root.dataset.draft)}));};
 function move(from, blockId, to, position) {
   const index=from.blocks.findIndex(b=>b.id===blockId);
   if(index<0)return;
   const [block]=from.blocks.splice(index,1);
   to.blocks.splice(Math.max(0,Math.min(position,to.blocks.length)),0,block);
   changed();render();
 }

 function instrumentPreview(block){
  const preview=node('div');
  preview.className='report-instrument-preview';
  const data=block.data;
  const number=v=>{
   if(String(v??'').trim()==='')return NaN;
   return Number(String(v).replace(',','.'));
  };
  if(block.type==='table'){
   const table=node('table');
   for(const line of String(data.rows||'').split('\n').filter(Boolean)){
    const row=node('tr');
    for(const value of line.split(';')){
     row.append(node('td',value.trim()));
    }
    table.append(row);
   }
   preview.append(table);
  }
  if(block.type==='chart'){
   const values=String(data.values||'').split(/[;\n]/)
    .map(number).filter(v=>Number.isFinite(v)&&v>=0);
   const max=Math.max(1,...values);
   values.forEach((value,i)=>{
    const row=node('div');
    row.className='report-chart-row';
    row.append(node('span',String(i+1)));
    const bar=node('div');
    bar.className='report-chart-bar';
    bar.style.width=(100*value/max)+'%';
    row.append(bar,node('span',String(value)));
    preview.append(row);
   });
  }
  if(block.type==='risk_matrix'){
   const probability=number(data.probability);
   const impact=number(data.impact);
   if(Number.isInteger(probability)&&probability>=1&&probability<=5
      &&Number.isInteger(impact)&&impact>=1&&impact<=5){
    const score=probability*impact;
    preview.append(node('strong','Risicoscore: '+score+' / 25'));
    preview.dataset.risk=score>=15?'high':score>=6?'medium':'low';
   }
  }
  if(block.type==='cost_estimate'){
   const quantity=number(data.quantity);
   const price=number(data.unit_price);
   if(Number.isFinite(quantity)&&Number.isFinite(price)
      &&quantity>=0&&price>=0&&Number.isFinite(quantity*price)){
    preview.append(node('strong',
     new Intl.NumberFormat('nl-NL',{
      style:'currency',currency:'EUR'
     }).format(quantity*price)));
   }
  }

  if(block.type==='photo'||block.type==='annotation'){
   const documentId=String(data.document_id||'').trim();
   const url=new URL(window.location.href);

   if(url.searchParams.get('context')!=='project'){
    preview.append(node('p','Foto-instrument beschikbaar in projectdossiers.'));
   }else if(/^[1-9][0-9]{0,15}$/.test(documentId)){
    url.searchParams.set('view','photo');
    url.searchParams.set('document',documentId);

    const frame=node('div');
    frame.className='report-photo-frame';
    frame.style.maxWidth=({small:'50%',medium:'75%',large:'100%'})[data.size]||'100%';

    const image=node('img');
    image.alt='Projectfoto '+documentId;
    image.draggable=false;
    const crop=data.crop||{left:0,top:0,right:100,bottom:100};
    frame.style.overflow='hidden';
    frame.style.position='relative';
    image.addEventListener('load',()=>{
     const naturalWidth=image.naturalWidth, naturalHeight=image.naturalHeight;
     if(!naturalWidth||!naturalHeight)return;
     const fractionX=(crop.right-crop.left)/100, fractionY=(crop.bottom-crop.top)/100;
     frame.style.aspectRatio=String(naturalWidth*fractionX)+' / '+String(naturalHeight*fractionY);
     image.style.position='absolute';
     image.style.maxWidth='none';
     image.style.width=(100/fractionX)+'%';
     image.style.height=(100/fractionY)+'%';
     image.style.left=(-crop.left/(crop.right-crop.left)*100)+'%';
     image.style.top=(-crop.top/(crop.bottom-crop.top)*100)+'%';
    });
    image.referrerPolicy='no-referrer';

    const marker=node('span');
    marker.className='report-photo-marker';
    marker.textContent='1';
    marker.hidden=true;

    const drawMarker=()=>{
     const x=number(data.x);
     const y=number(data.y);
     const valid=block.type==='annotation'
       &&Number.isFinite(x)&&Number.isFinite(y)
       &&x>=0&&x<=100&&y>=0&&y<=100;

     marker.hidden=!valid;

     if(valid){
      marker.style.left=((x-crop.left)/(crop.right-crop.left)*100)+'%';
      marker.style.top=((y-crop.top)/(crop.bottom-crop.top)*100)+'%';
      marker.hidden=x<crop.left||x>crop.right||y<crop.top||y>crop.bottom;
     }
    };

    image.addEventListener('load',drawMarker);

    image.addEventListener('error',()=>{
     frame.replaceChildren(
      node('p','Foto niet beschikbaar of geen toegangsrecht.')
     );
    });

    if(block.type==='annotation'){
     image.style.cursor='crosshair';

     frame.addEventListener('click',event=>{
      const rect=frame.getBoundingClientRect();

      if(rect.width<=0||rect.height<=0)return;

      const clamp=v=>Math.max(0,Math.min(100,v));

      data.x=String(Math.round(
       clamp(crop.left+(event.clientX-rect.left)/rect.width*(crop.right-crop.left))*100
      )/100);

      data.y=String(Math.round(
       clamp(crop.top+(event.clientY-rect.top)/rect.height*(crop.bottom-crop.top))*100
      )/100);

      changed();
      render();
     });

     preview.append(node('p','Klik op de foto om de markering te plaatsen.'));
    }

    frame.append(image,marker);
    preview.append(frame);

    image.src=url.toString();
   }else{
    preview.append(node('p','Selecteer een geldig document-ID.'));
   }
  }

  return preview;
 }
 function renderPhotos(tools){
  const base=new URL(root.dataset.saveUrl||window.location.href,window.location.href);
  if(base.searchParams.get('context')!=='project')return;
  const panel=node('section');panel.className='report-photo-library';
  panel.append(node('h2','Projectfoto’s'));
  const status=node('p');status.setAttribute('role','status');
  const grid=node('div');grid.className='report-photo-grid';
  const search=node('input');search.placeholder='Zoek foto';search.setAttribute('aria-label','Zoek projectfoto');
  let photos=[];
  const insert=(photo,type)=>{const chapter=chapters.find(c=>c.id===selected);if(!chapter)return;chapter.blocks.push({id:id(),type,data:{document_id:String(photo.id)}});changed();render();};
  const show=()=>{grid.replaceChildren();for(const photo of photos.filter(p=>String(p.original_filename).toLowerCase().includes(search.value.toLowerCase()))){
   const tile=node('div');tile.className='report-photo-tile';tile.draggable=true;tile.addEventListener('dragstart',e=>{photoDrag=photo;e.dataTransfer.setData('text/plain',String(photo.id));e.dataTransfer.effectAllowed='copy';});tile.addEventListener('dragend',()=>{photoDrag=null;});
   const image=node('img');image.loading='lazy';image.alt=String(photo.original_filename);
   const url=new URL(base);url.searchParams.set('view','photo');url.searchParams.set('document',String(photo.id));image.src=url.toString();
   tile.append(image,node('p',String(photo.original_filename)),button('Toevoegen',()=>insert(photo,'photo')),button('Markeren',()=>insert(photo,'annotation')));grid.append(tile);
  }};
  search.addEventListener('input',show);
  const load=async()=>{status.textContent='Foto’s laden…';try{const url=new URL(base);url.searchParams.set('view','photo-list');const response=await fetch(url,{credentials:'same-origin'});if(!response.ok)throw Error('Fotobibliotheek niet beschikbaar.');const result=await response.json();if(!Array.isArray(result.photos))throw Error('Ongeldige fotolijst.');photos=result.photos;show();status.textContent=photos.length+' foto’s';}catch(error){status.textContent=error.message;}};
  const upload=node('input');upload.type='file';upload.accept='image/jpeg,image/png';upload.setAttribute('aria-label','Projectfoto uploaden');
  upload.addEventListener('change',async()=>{if(!upload.files[0])return;upload.disabled=true;try{const body=new FormData();body.append('photo',upload.files[0]);const url=new URL(base);url.searchParams.set('view','photo-upload');const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'X-CSRF-Token':root.dataset.csrf},body});if(!response.ok)throw Error('Upload geweigerd of mislukt.');await load();}catch(error){status.textContent=error.message;}finally{upload.disabled=false;upload.value='';}});
  panel.append(button('Open fotobibliotheek',load),upload,search,status,grid);tools.append(panel);
 }
 function renderAi(tools){
  if(root.dataset.aiEnabled!=='1')return;
  const panel=node('section');panel.className='report-ai-panel';
  panel.append(node('h2','AI-assistent'));
  const action=node('select');action.setAttribute('aria-label','AI-opdracht');
  for(const [value,label] of Object.entries({write:'Concepttekst schrijven',improve:'Tekst verbeteren',review:'Hoofdstuk controleren',summary:'Samenvatting maken',advice:'Conceptadvies'})){
   const option=node('option',label);option.value=value;action.append(option);
  }
  const instruction=node('textarea');instruction.placeholder='Aanvullende instructie';instruction.maxLength=2000;
  const status=node('p');status.setAttribute('role','status');
  const output=node('textarea');output.hidden=true;output.setAttribute('aria-label','Bewerkbaar AI-voorstel');
  const sources=node('div');
  let snapshot=null,chapterId=null;
  const accept=button('Voorstel invoegen',()=>{
   const chapter=chapters.find(c=>c.id===chapterId);
   if(!chapter||JSON.stringify(draft)!==snapshot){status.textContent='Rapport gewijzigd. Vraag een nieuw voorstel aan.';return;}
   if(!output.value.trim())return;
   chapter.blocks.push({id:id(),type:'text',data:{text:output.value}});
   changed();render();
  });accept.hidden=true;
  const request=button('Vraag AI',async()=>{
   if(root.dataset.aiSaved!=='1'){status.textContent='Wacht tot het rapport is opgeslagen.';return;}
   request.disabled=true;accept.hidden=true;output.hidden=true;sources.replaceChildren();
   snapshot=JSON.stringify(draft);chapterId=selected;
   status.textContent='AI-voorstel wordt voorbereid…';
   try{
    const url=new URL(root.dataset.saveUrl,window.location.href);url.searchParams.set('view','ai-proposal');
    const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':root.dataset.csrf},body:JSON.stringify({chapterId,action:action.value,instruction:instruction.value,revision:Number(root.dataset.revision)})});
    if(!response.ok)throw new Error('AI niet beschikbaar of rapport nog niet opgeslagen.');
    const result=await response.json();
    if(result.humanReviewRequired!==true||result.chapterId!==chapterId||typeof result.text!=='string')throw new Error('Ongeldig AI-voorstel.');
    if(JSON.stringify(draft)!==snapshot||selected!==chapterId)throw new Error('Rapport gewijzigd. Vraag een nieuw voorstel aan.');
    output.value=result.text;output.hidden=false;accept.hidden=false;
    for(const source of result.knowledgeSources||[])sources.append(node('p',String(source.source||'')+' — revisie '+String(source.revision||'')));
    status.textContent='Conceptvoorstel — controleer feiten en bronnen.';
   }catch(error){status.textContent=error.message;}finally{request.disabled=false;}
  });
  panel.append(action,instruction,request,status,output,sources,accept);tools.append(panel);
 }
 function render(){
  const nav=q('[data-report-chapters]'), pages=q('[data-report-pages]'), tools=q('[data-report-tools]');
  nav.replaceChildren();pages.replaceChildren();tools.replaceChildren();
  const meta=node('section');
  meta.className='report-metadata';
  const titleLabel=node('label','Rapportnaam ');
  const titleInput=node('input');
  titleInput.setAttribute('data-report-title-input','');
  titleInput.maxLength=200;
  titleInput.value=draft.title||'';
  titleInput.placeholder='Naam rapportage';
  titleInput.addEventListener('change',()=>{
   const value=titleInput.value.trim();
   if(!value){titleInput.value=draft.title||'';return;}
   draft.title=value;
   changed();
  });
  titleLabel.append(titleInput);
  meta.append(titleLabel);
  meta.append(node('p','Rapportagetype: '+(draft.report_type||'free')));
  pages.append(meta);

  for(const chapter of chapters){
   const link=button(chapter.title,()=>{selected=chapter.id;render();});
   link.setAttribute('aria-pressed',String(selected===chapter.id));nav.append(link);
   link.addEventListener('dragover',e=>{if(dragged||toolDrag||photoDrag)e.preventDefault();});
   link.addEventListener('drop',e=>{e.preventDefault();selected=chapter.id;if(photoDrag){const photo=photoDrag;photoDrag=null;addBlock(chapter,'photo',chapter.blocks.length,{document_id:String(photo.id)});return;}if(toolDrag){const type=toolDrag;toolDrag=null;addBlock(chapter,type);}else if(dragged){const d=dragged;dragged=null;move(d.chapter,d.id,chapter,chapter.blocks.length);}});
   if(chapter.id!==selected)continue;
   const pager=node('div');pager.className='report-pager';
   const ci=chapters.indexOf(chapter);
   const prev=button('← Vorige',()=>{selected=chapters[ci-1].id;render();});prev.disabled=ci===0;
   const next=button('Volgende →',()=>{selected=chapters[ci+1].id;render();});next.disabled=ci===chapters.length-1;
   pager.append(prev,node('span','Hoofdstuk '+(ci+1)+' van '+chapters.length),next);pages.append(pager);
   const page=node('article');page.style.cssText='background:white;color:#24354a;max-width:210mm;min-height:297mm;padding:8%;box-sizing:border-box;margin-bottom:1rem;border:1px solid #ddd';
   const heading=node('input');heading.className='report-chapter-heading';heading.value=chapter.title;heading.maxLength=200;heading.setAttribute('aria-label','Hoofdstuktitel');
   heading.addEventListener('change',()=>{const value=heading.value.trim();if(!value){heading.value=chapter.title;return;}chapter.title=value;changed();render();});
   const chapterActions=node('div');chapterActions.className='report-chapter-actions';
   const shift=delta=>{chapters.splice(ci,1);chapters.splice(ci+delta,0,chapter);changed();render();};
   const earlier=button('Hoofdstuk omhoog',()=>shift(-1));earlier.disabled=ci===0;
   const later=button('Hoofdstuk omlaag',()=>shift(1));later.disabled=ci===chapters.length-1;
   const remove=button('Hoofdstuk verwijderen',()=>{if(chapters.length>1&&confirm('Hoofdstuk inclusief inhoud verwijderen?')){chapters.splice(ci,1);selected=chapters[Math.min(ci,chapters.length-1)].id;changed();render();}});remove.disabled=chapters.length<=1;
   chapterActions.append(earlier,later,remove);pager.after(chapterActions);page.append(heading);
   if(!chapter.blocks.length){const empty=button('+ Begin met schrijven',()=>addBlock(chapter,'text'));empty.className='report-empty-action';page.append(empty);}
   page.addEventListener('dragover',e=>{if(dragged||toolDrag||photoDrag)e.preventDefault();});
   page.addEventListener('drop',e=>{if(photoDrag){e.preventDefault();const photo=photoDrag;photoDrag=null;addBlock(chapter,'photo',chapter.blocks.length,{document_id:String(photo.id)});return;}if(toolDrag){e.preventDefault();const type=toolDrag;toolDrag=null;addBlock(chapter,type);return;}if(!dragged)return;e.preventDefault();const d=dragged;dragged=null;move(d.chapter,d.id,chapter,chapter.blocks.length);});
   chapter.blocks.forEach((block,index)=>{
    const box=node('section');box.dataset.blockId=block.id;box.append(node('h3',labels[block.type]||block.type));
    const handle=button('Verplaatsen',()=>{});handle.draggable=true;handle.setAttribute('aria-label','Sleep blok naar gewenste positie');
    handle.addEventListener('dragstart',e=>{dragged={chapter,id:block.id};e.dataTransfer.setData('text/plain',block.id);e.dataTransfer.effectAllowed='move';});
    handle.addEventListener('dragend',()=>{dragged=null;});
    box.addEventListener('dragover',e=>{if(dragged||toolDrag||photoDrag)e.preventDefault();});
    box.addEventListener('drop',e=>{if(photoDrag){e.preventDefault();e.stopPropagation();const photo=photoDrag;photoDrag=null;addBlock(chapter,'photo',index,{document_id:String(photo.id)});return;}if(toolDrag){e.preventDefault();e.stopPropagation();const type=toolDrag;toolDrag=null;addBlock(chapter,type,index);return;}if(!dragged)return;e.preventDefault();e.stopPropagation();const d=dragged;dragged=null;const offset=d.chapter===chapter&&chapter.blocks.findIndex(b=>b.id===d.id)<index?1:0;move(d.chapter,d.id,chapter,index-offset);});
    box.append(handle);
    if(block.type==='text'){
     const input=node('textarea');input.value=block.data.text||'';input.setAttribute('aria-label','Rapporttekst');input.style.width='100%';input.placeholder='Schrijf hier je rapporttekst…';input.rows=Math.max(4,input.value.split('\n').length+1);
     const formatting=node('div');formatting.className='report-text-formatting';
     const style=node('select');style.setAttribute('aria-label','Tekststijl');
     for(const [value,label] of Object.entries({normal:'Normale tekst',heading:'Tussenkop'})){const option=node('option',label);option.value=value;style.append(option);}
     style.value=block.data.style||'normal';
     const apply=()=>{input.style.fontWeight=block.data.style==='heading'||block.data.bold===true?'700':'400';input.style.fontStyle=block.data.italic===true?'italic':'normal';input.style.textDecoration=block.data.underline===true?'underline':'none';input.style.fontSize=block.data.style==='heading'?'20px':'inherit';};
     style.addEventListener('change',()=>{block.data.style=style.value;apply();changed();});formatting.append(style);
     for(const [key,label] of Object.entries({bold:'Vet',italic:'Cursief',underline:'Onderstrepen'})){const toggle=button(label,()=>{block.data[key]=block.data[key]!==true;toggle.setAttribute('aria-pressed',String(block.data[key]));apply();changed();});toggle.setAttribute('aria-pressed',String(block.data[key]===true));formatting.append(toggle);}
     box.append(formatting);apply();
     const fit=()=>{input.style.height='auto';input.style.height=Math.max(100,input.scrollHeight+2)+'px';};
     input.addEventListener('input',()=>{block.data.text=input.value;fit();changed();});box.append(input);requestAnimationFrame(fit);
    }else if(block.type==='page_break'){box.append(node('hr'));}
    else{
     const fields={photo:['document_id','caption'],annotation:['document_id','description','x','y'],table:['title','rows'],chart:['title','values'],risk_matrix:['description','probability','impact'],cost_estimate:['description','quantity','unit','unit_price']};
     const names={document_id:'Document-ID',caption:'Bijschrift',description:'Omschrijving',x:'X (%)',y:'Y (%)',title:'Titel',rows:'Tabelregels',values:'Grafiekwaarden',probability:'Kans (1–5)',impact:'Impact (1–5)',quantity:'Hoeveelheid',unit:'Eenheid',unit_price:'Eenheidsprijs'};
     for(const key of fields[block.type]||[]){
      const label=node('label',names[key]+' ');
      const input=node(['rows','values','description'].includes(key)?'textarea':'input');
      input.value=block.data[key]??'';
      input.addEventListener('input',()=>{block.data[key]=input.value;changed();const preview=box.querySelector('.report-instrument-preview');if(preview)preview.replaceWith(instrumentPreview(block));});
      label.append(input);box.append(label,node('br'));
     }
    }
    if(['photo','annotation'].includes(block.type)){
     const size=node('select');size.setAttribute('aria-label','Fotoformaat');
     for(const [value,label] of Object.entries({small:'Klein',medium:'Middel',large:'Groot'})){const option=node('option',label);option.value=value;size.append(option);}
     size.value=block.data.size||'large';size.addEventListener('change',()=>{block.data.size=size.value;changed();const preview=box.querySelector('.report-instrument-preview');if(preview)preview.replaceWith(instrumentPreview(block));});box.append(size);
     const crop=block.data.crop||{left:0,top:0,right:100,bottom:100};
     const cropControls=node('fieldset');cropControls.append(node('legend','Uitsnede (%)'));
     for(const [key,label] of Object.entries({left:'Links',top:'Boven',right:'Rechts',bottom:'Onder'})){
      const field=node('label',label+' ');const input=node('input');input.type='number';input.min='0';input.max='100';input.step='1';input.value=String(crop[key]);
      input.addEventListener('change',()=>{const next={...crop,[key]:Number(input.value)};if(Object.values(next).some(v=>!Number.isInteger(v)||v<0||v>100)||next.left>=next.right||next.top>=next.bottom){input.value=String(crop[key]);return;}Object.assign(crop,next);block.data.crop={...crop};changed();const preview=box.querySelector('.report-instrument-preview');if(preview)preview.replaceWith(instrumentPreview(block));});
      field.append(input);cropControls.append(field);
     }
     cropControls.append(button('Uitsnede herstellen',()=>{delete block.data.crop;changed();render();}));box.append(cropControls);
    }
    box.append(instrumentPreview(block));
    const up=button('Omhoog',()=>move(chapter,block.id,chapter,index-1));up.disabled=index===0;
    const down=button('Omlaag',()=>move(chapter,block.id,chapter,index+1));down.disabled=index===chapter.blocks.length-1;
    const destination=node('select');destination.setAttribute('aria-label','Verplaats naar hoofdstuk');const placeholder=node('option','Naar hoofdstuk…');placeholder.value='';destination.append(placeholder);
    for(const target of chapters.filter(c=>c!==chapter)){const option=node('option',target.title);option.value=target.id;destination.append(option);}
    destination.disabled=chapters.length<2;destination.addEventListener('change',()=>{const target=chapters.find(c=>c.id===destination.value);if(target){selected=target.id;move(chapter,block.id,target,target.blocks.length);}});
    box.append(up,down,destination,button('Verwijderen',()=>{if(confirm('Blok verwijderen?')){chapter.blocks.splice(index,1);changed();render();}}));
    page.append(box);
   });pages.append(page);
  }
  for(const [type,label] of Object.entries(labels)){
   const b=button(label,()=>{const chapter=chapters.find(c=>c.id===selected);if(!chapter)return;addBlock(chapter,type);});
   b.disabled=!selected;b.draggable=!!selected;b.addEventListener('dragstart',e=>{toolDrag=type;e.dataTransfer.setData('text/plain',type);e.dataTransfer.effectAllowed='copy';});b.addEventListener('dragend',()=>{toolDrag=null;});tools.append(b);
  }
  renderPhotos(tools);
  renderAi(tools);
 }
 q('[data-report-add-chapter]').addEventListener('click',()=>{const title=prompt('Naam hoofdstuk')?.trim();if(!title)return;selected=id();chapters.push({id:selected,title,blocks:[]});changed();render();});
 render();
}
function boot(){document.querySelectorAll('[data-report-studio]').forEach(init);}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
})();
