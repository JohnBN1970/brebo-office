(() => {
  'use strict';
  const geometry = ['x','y','z','width','depth','height'];
  const sizes = ['width','depth','height'];
  const axes = ['x','y','z'];
  const keys = ['opening.width.top','opening.width.middle','opening.width.bottom','opening.height.left','opening.height.middle','opening.height.right'];
  const mm = (v, positive = false) => Number.isInteger(v) && v >= (positive ? 1 : 0) && v <= 10000000;
  const measurement = value => {
    if (!Array.isArray(value) || value.length > 6) throw Error('Ongeldige Measure-observaties.');
    const seen = new Set();
    const result = value.map(v => {
      if (!v || !keys.includes(v.key) || seen.has(v.key) || v.provenance !== 'measured'
          || !['manual','manual_tape','manual_laser'].includes(v.method) || v.value?.unit !== 'mm'
          || !Number.isFinite(v.value.value) || v.value.value <= 0 || v.value.value > 10000000) throw Error('Ongeldige Measure-bron.');
      for (const [k,max] of [['confidence',1],['uncertaintyMm',10000000]]) if (v[k] != null && (!Number.isFinite(v[k]) || v[k]<0 || v[k]>max)) throw Error('Ongeldige meetkwaliteit.');
      seen.add(v.key);
      return {key:v.key,provenance:v.provenance,method:v.method,value:{value:v.value.value,unit:'mm'},confidence:v.confidence??null,uncertaintyMm:v.uncertaintyMm??null};
    });
    if (!seen.has('opening.width.middle') || !seen.has('opening.height.middle')) throw Error('Middenbreedte en middenhoogte ontbreken.');
    return result;
  };
  const normalize = (m,elements) => {
    if (!m || m.unit !== 'mm' || !m.envelope || !sizes.every(k=>mm(m.envelope[k],true)) || !Array.isArray(m.positions) || m.positions.length > 500) throw Error('Vul de gebouwmaten in.');
    const seen = new Set();
    const envelope = Object.fromEntries(sizes.map(k=>[k,m.envelope[k]]));
    const positions = m.positions.map(p => {
      if (!p || typeof p.position !== 'string' || !/^[A-Za-z0-9_-]{1,64}$/.test(p.position) || seen.has(p.position.toLowerCase())) throw Error('Positiecode ontbreekt of is dubbel.');
      seen.add(p.position.toLowerCase());
      const element=elements.get(p.element_id);
      if (!Number.isInteger(p.element_id) || p.element_id<1 || !element || !Number.isInteger(element.revision) || element.revision<1 || !Number.isInteger(p.element_revision) || element.revision !== p.element_revision) throw Error('Bouwdeel of bronrevisie gewijzigd; selecteer het actuele bouwdeel.');
      if (!geometry.every(k=>mm(p[k],sizes.includes(k))) || !axes.every((a,i)=>p[a]+p[sizes[i]]<=envelope[sizes[i]])) throw Error('Positie valt buiten de gebouwomhulling of heeft ongeldige maten.');
      const source=p.placement_source??'manual', label=p.source_label??'';
      if(!['manual','drawing_trace'].includes(source)||typeof label!=='string'||new TextEncoder().encode(label).length>160||(source==='drawing_trace'&&!label.trim()))throw Error('Bronverwijzing ontbreekt of is ongeldig.');
      return {position:p.position,element_id:p.element_id,element_revision:p.element_revision,...Object.fromEntries(geometry.map(k=>[k,p[k]])),measure:p.measure==null?null:measurement(p.measure),placement_source:source,source_label:label};
    });
    return {unit:'mm',envelope,positions};
  };
  // Validate the changed position independently. Other stale positions stay visible
  // and repairable, but full-model normalization is still required for export/save.
  const applyPosition = (model,next,selected,elements) => {
    const checked=normalize({...model,positions:[next]},elements).positions[0];
    const index=model.positions.findIndex(p=>p.position===selected);
    const positions=model.positions.slice();
    if (positions.some((p,i)=>i!==index&&p.position.toLowerCase()===checked.position.toLowerCase())) throw Error('Positiecode ontbreekt of is dubbel.');
    if (index>=0) positions[index]=checked;
    else {
      if (positions.length>=500) throw Error('Maximaal 500 posities per concept.');
      positions.push(checked);
    }
    return {...model,positions};
  };
  // Orthographic camera: uniform scale keeps all model dimensions proportional.
  const projection = (xyz,center,yaw,pitch,scale,w,h) => {
    const [x,y,z] = xyz.map((v,i)=>v-center[i]);
    const xx = Math.cos(yaw)*x-Math.sin(yaw)*y;
    const yy = Math.sin(yaw)*x+Math.cos(yaw)*y;
    return [w/2+xx*scale,h/2+(yy*Math.sin(pitch)-z*Math.cos(pitch))*scale];
  };
  const traceOpening = (calibration,a,b,env) => {
    const [left,top,right,bottom]=calibration;
    const [x1,y1]=a,[x2,y2]=b;
    if (!(right>left&&bottom>top&&x2>x1&&y2>y1&&x1>=left&&x2<=right&&y1>=top&&y2<=bottom))throw Error('Kies linksboven en rechtsonder binnen de kalibratie.');
    const x=Math.round((x1-left)/(right-left)*env.width), xEnd=Math.round((x2-left)/(right-left)*env.width);
    const z=Math.round((bottom-y2)/(bottom-top)*env.height), zEnd=Math.round((bottom-y1)/(bottom-top)*env.height);
    if(xEnd<=x||zEnd<=z)throw Error('Opening is te klein.');
    return {x,y:0,z,width:xEnd-x,height:zEnd-z};
  };
  const corners = (p) => Array.from({length:8},(_,i)=>[p.x+((i&1)?p.width:0),p.y+((i&2)?p.depth:0),p.z+((i&4)?p.height:0)]);
  const edges = Array.from({length:8},(_,i)=>[1,2,4].filter(b=>!(i&b)).map(b=>[i,i|b])).flat();
  if (typeof module !== 'undefined') module.exports={normalize,applyPosition,measurement,projection,corners,edges,traceOpening};
  if (typeof document === 'undefined') return;
  const root = document.querySelector('[data-building-model]');
  if (!root) return;
  const el = key => root.querySelector('[data-'+key+']');
  const modelElements = new Map(JSON.parse(root.dataset.elements).map(e=>[e.id,e]));
  let model = JSON.parse(root.dataset.model), selected = null, measure = null, placementSource='manual';
  let calibration=null, traceMode=null, traceFirst=null, referenceLabel='';
  let yaw = -.65, pitch = .55, zoom = 1, drag = null;
  const notice = message => {el('model-notice').textContent=message;};
  const canvas = el('model-canvas'), ctx = canvas.getContext('2d');
  const readInputs = (selector,fields) => Object.fromEntries(fields.map(k=>[k,root.querySelector('['+selector+'="'+k+'"]').valueAsNumber]));
  const setInputs = (selector,fields,obj) => fields.forEach(k=>{root.querySelector('['+selector+'="'+k+'"]').value=obj?.[k]??'';});
  function draw() {
    ctx.clearRect(0,0,canvas.width,canvas.height);
    if (!model.envelope) {ctx.fillStyle=getComputedStyle(root).color;ctx.font='20px system-ui';ctx.textAlign='center';ctx.fillText('Nog geen gebouwomhulling',canvas.width/2,canvas.height/2);return;}
    const env = model.envelope, center = sizes.map(k=>env[k]/2);
    const scale = Math.min(canvas.width,canvas.height)*.78/Math.hypot(...sizes.map(k=>env[k]))*zoom;
    const project = v=>projection(v,center,yaw,pitch,scale,canvas.width,canvas.height);
    const box = (p,color,width) => {
      const c = corners(p).map(project);
      ctx.strokeStyle=color;ctx.lineWidth=width;ctx.beginPath();
      for (const [a,b] of edges) {ctx.moveTo(...c[a]);ctx.lineTo(...c[b]);}ctx.stroke();
    };
    box({x:0,y:0,z:0,...env},getComputedStyle(root).color,1.3);
    for (const p of model.positions) {
      const stale = modelElements.get(p.element_id)?.revision!==p.element_revision;
      const color = stale?'#bd7219':p.position===selected?'#c3297b':'#2385c9';
      box(p,color,p.position===selected?3:2);
      const at = project([p.x+p.width/2,p.y+p.depth/2,p.z+p.height/2]);
      ctx.fillStyle=color;ctx.font='bold 14px system-ui';ctx.textAlign='center';ctx.fillText(p.position, ...at);
    }
  }
  function choose(p) {
    selected = p?.position??null;
    if (root.dataset.manage==='1') {
      el('position').value=p?.position??'';
      el('element').value=p?.element_id??'';
      setInputs('data-geometry',geometry,p);
      placementSource=p?.placement_source??'manual';el('source-label').value=p?.source_label??'';
      measure=p?.measure??null;
      el('measure').value=measure?JSON.stringify(measure,null,2):'';
      el('measure-status').textContent=measure?'Meetvoorstel gekoppeld; niet gevalideerd.':'';
    }
    refresh();
  }
  function refresh() {
    draw();
    const list=el('position-list');list.replaceChildren();
    for (const p of model.positions) {
      const e=modelElements.get(p.element_id), item=document.createElement('p'), b=document.createElement('button');
      b.type='button';b.textContent=p.position+' · '+(e?.code??'Bouwdeel niet beschikbaar');b.setAttribute('aria-pressed',String(selected===p.position));
      b.addEventListener('click',()=>choose(p));item.append(b,document.createTextNode(' — '+p.width+' × '+p.depth+' × '+p.height+' mm; XYZ '+[p.x,p.y,p.z].join(' / ')+(e?.revision!==p.element_revision?' · bron gewijzigd':'')+(p.measure?' · Measure-concept':'') ));
      if (root.dataset.manage==='1') {
        const remove=document.createElement('button');remove.type='button';remove.textContent='Verwijder';remove.addEventListener('click',()=>{model.positions=model.positions.filter(q=>q.position!==p.position);choose(null);notice('Positie verwijderd uit concept.');});item.append(' ',remove);
      }
      list.append(item);
    }
    if (!model.positions.length) list.textContent='Nog geen bouwdeelposities.';
    if (el('save-button')) {try {normalize(model,modelElements);el('save-button').disabled=false;}catch{el('save-button').disabled=true;}}
  }
  root.querySelectorAll('[data-view]').forEach(b=>b.addEventListener('click',()=>{
    [yaw,pitch]=({iso:[-.65,.55],front:[0,0],side:[Math.PI/2,0],top:[0,Math.PI/2]})[b.dataset.view];if(b.hasAttribute('data-reset'))zoom=1;draw();
  }));
  root.querySelectorAll('[data-zoom]').forEach(b=>b.addEventListener('click',()=>{zoom=Math.max(.2,Math.min(5,zoom*Math.pow(1.25,Number(b.dataset.zoom))));draw();}));
  canvas.addEventListener('pointerdown',e=>{drag=[e.clientX,e.clientY];canvas.setPointerCapture(e.pointerId);});
  canvas.addEventListener('pointermove',e=>{if (!drag)return;yaw+=(e.clientX-drag[0])*.009;pitch=Math.max(-Math.PI/2,Math.min(Math.PI/2,pitch+(e.clientY-drag[1])*.009));drag=[e.clientX,e.clientY];draw();});
  for (const event of ['pointerup','pointercancel','lostpointercapture']) canvas.addEventListener(event,()=>{drag=null;});
  if (root.dataset.manage==='1') {
    setInputs('data-envelope',sizes,model.envelope);
    const attempt=fn=>()=>{try{fn();}catch(e){notice(e.message||'Concept niet gewijzigd.');}};
    el('envelope-apply').addEventListener('click',attempt(()=>{model=normalize({...model,envelope:readInputs('data-envelope',sizes)},modelElements);calibration=null;traceMode=null;refresh();notice('Omhulling aangepast.');}));
    el('position-apply').addEventListener('click',attempt(()=>{
      const id=Number(el('element').value), next={position:el('position').value.trim(),element_id:id,element_revision:modelElements.get(id)?.revision,...readInputs('data-geometry',geometry),measure,placement_source:placementSource,source_label:el('source-label').value.trim()};
      model=applyPosition(model,next,selected,modelElements);
      choose(model.positions.find(p=>p.position===next.position));
      try {
        normalize(model,modelElements);
        notice('Positie aangepast in concept.');
      } catch {
        notice('Positie aangepast. Controleer ook de overige verouderde posities vóór opslag.');
      }
    }));
    el('position-new').addEventListener('click',()=>choose(null));
    el('element').addEventListener('change',()=>{measure=null;el('measure').value='';el('measure-status').textContent='';});
    el('measure-apply').addEventListener('click',attempt(()=>{
      if (!modelElements.has(Number(el('element').value))) throw Error('Selecteer eerst één bouwdeel.');
      const raw=JSON.parse(el('measure').value), candidate=measurement(Array.isArray(raw)?raw:raw.observations);
      for(const size of ['width','height']) root.querySelector('[data-geometry="'+size+'"]').value=Math.round(candidate.find(v=>v.key==='opening.'+size+'.middle').value.value);
      measure=candidate;el('measure-status').textContent='Meetvoorstel geladen; controleer maten en bepaal XYZ handmatig.';
    }));
    el('measure-clear').addEventListener('click',()=>{measure=null;el('measure').value='';el('measure-status').textContent='';});
    el('model-export').addEventListener('click',attempt(()=>{
      const normalized=normalize(model,modelElements);
      const blob=new Blob([JSON.stringify({building_id:Number(new URLSearchParams(location.search).get('id')),model:normalized},null,2)],{type:'application/json'});
      const url=URL.createObjectURL(blob), a=document.createElement('a');a.href=url;a.download='gebouwmodel-concept.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);
    }));
    el('model-import').addEventListener('change',async()=>{
      try{const file=el('model-import').files[0];if (!file||file.size>1000000)throw Error('Ongeldig of te groot conceptbestand.');
        const incoming=JSON.parse(await file.text());
        if(incoming.building_id!==Number(new URLSearchParams(location.search).get('id')))throw Error('Concept hoort bij een ander gebouw.');
        model=normalize(incoming.model,modelElements);setInputs('data-envelope',sizes,model.envelope);choose(null);notice('Concept geïmporteerd; controleer en sla op.');
      }catch(e){notice(e.message);}finally{el('model-import').value='';}
    });
    el('reference-file').addEventListener('change',()=>{
      const f=el('reference-file').files[0], image=el('reference-image');
      calibration=null;traceMode=null;traceFirst=null;referenceLabel='';
      if(!f||!['image/png','image/jpeg','image/webp'].includes(f.type)||f.size>10000000){image.hidden=true;image.removeAttribute('src');notice('Kies een JPG, PNG of WebP van maximaal 10 MB.');return;}
      const reader=new FileReader();reader.onload=()=>{image.src=reader.result;image.hidden=false;referenceLabel=f.name.slice(0,100);el('trace-status').textContent='Kalibreer de voorgevel.';};reader.readAsDataURL(f);
    });
    const traceStatus=message=>{el('trace-status').textContent=message;};
    el('trace-calibrate').addEventListener('click',attempt(()=>{
      if(!model.envelope||el('reference-image').hidden)throw Error('Vul de gebouwmaten in en kies een afbeelding.');
      traceMode='calibrate';traceFirst=null;calibration=null;traceStatus('Klik linksboven op de voorgevel.');
    }));
    el('trace-opening').addEventListener('click',attempt(()=>{
      if(!calibration||!model.envelope)throw Error('Kalibreer eerst de voorgevel.');
      if(!modelElements.has(Number(el('element').value)))throw Error('Selecteer eerst één bouwdeel.');
      traceMode='opening';traceFirst=null;traceStatus('Klik linksboven op de opening.');
    }));
    el('reference-image').addEventListener('click',event=>{
      if(!traceMode)return;
      const r=el('reference-image').getBoundingClientRect();
      if(!r.width||!r.height)return;
      const point=[(event.clientX-r.left)/r.width,(event.clientY-r.top)/r.height];
      if(!traceFirst){traceFirst=point;traceStatus('Klik rechtsonder.');return;}
      try{
        if(traceMode==='calibrate'){
          if(point[0]<=traceFirst[0]||point[1]<=traceFirst[1])throw Error('Kalibratie moet van linksboven naar rechtsonder lopen.');
          calibration=[...traceFirst,...point];traceStatus('Kalibratie ingesteld. Markeer een opening.');
        }else{
          const coords=traceOpening(calibration,traceFirst,point,model.envelope);
          for(const [key,value] of Object.entries(coords))root.querySelector('[data-geometry="'+key+'"]').value=value;
          placementSource='drawing_trace';el('source-label').value=referenceLabel;
          measure=null;el('measure').value='';el('measure-status').textContent='';
          traceStatus('Conceptpositie bepaald. Controleer maten en vul de diepte in.');
        }
      }catch(e){traceStatus(e.message);}finally{traceMode=null;traceFirst=null;}
    });
    el('model-save')?.addEventListener('submit',e=>{try{el('model-json').value=JSON.stringify(normalize(model,modelElements));}catch(err){e.preventDefault();notice(err.message);}});
  }
  refresh();
})();
