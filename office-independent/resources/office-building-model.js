(() => {
  'use strict';
  const geometry = ['x','y','z','width','depth','height'];
  const sizes = ['width','depth','height'];
  const axes = ['x','y','z'];
  const faces = Object.freeze({front:'Voorgevel',back:'Achtergevel',left:'Linkergevel',right:'Rechtergevel'});
  const validFace=face=>typeof face==='string'&&Object.hasOwn(faces,face);
  const sideFace=face=>face==='left'||face==='right';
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
  // Evidence records pixels, not images; the known dimension is entered in mm.
  const envelopeView = raw => {
    const {face,source_label,image_width_px:w,image_height_px:h,reference_axis:axis,reference_mm:known,reference,bounds}=raw??{};
    const validPoints=points=>Array.isArray(points)&&points.length===4&&points.every((v,i)=>Number.isInteger(v)&&v>=0&&v<=(i%2?h:w));
    if(!validFace(face)||typeof source_label!=='string'||!source_label.trim()||new TextEncoder().encode(source_label).length>160
      ||!Number.isInteger(w)||!Number.isInteger(h)||w<40||h<40||w*h>30000000||!['horizontal','vertical'].includes(axis)||!mm(known,true)
      ||!validPoints(reference)||!validPoints(bounds))throw Error('Ongeldige bron voor de gebouwmaat.');
    const [x1,y1,x2,y2]=bounds, span=x2-x1, height=y2-y1;
    const dx=Math.abs(reference[2]-reference[0]),dy=Math.abs(reference[3]-reference[1]);
    const length=axis==='horizontal'?dx:dy, deviation=axis==='horizontal'?dy:dx;
    if(span<20||height<20||length<20||length*10<(axis==='horizontal'?span:height)||deviation>Math.max(2,Math.round(length*.02)))
      throw Error('Markeer de volledige gevel en een voldoende lange rechte horizontale of verticale maatlijn.');
    const spanMm=Math.round(known*span/length),heightMm=Math.round(known*height/length);
    if(!mm(spanMm,true)||!mm(heightMm,true))throw Error('Afgeleide gebouwmaat buiten het bereik.');
    return {evidence:{face,source_label,image_width_px:w,image_height_px:h,reference_axis:axis,reference_mm:known,reference:[...reference],bounds:[...bounds]},span:spanMm,height:heightMm};
  };
  const envelopeProposal = (widthView,depthView) => {
    const a=envelopeView(widthView),b=envelopeView(depthView);
    if(sideFace(a.evidence.face)||!sideFace(b.evidence.face))throw Error('Gebruik één voor- of achtergevel en één zijgevel.');
    const tolerance=Math.max(50,Math.round(Math.min(a.height,b.height)*.02));
    if(Math.abs(a.height-b.height)>tolerance)throw Error('De afgeleide hoogten verschillen te veel: '+a.height+' / '+b.height+' mm (maximaal '+tolerance+' mm verschil).');
    return {envelope:{width:a.span,depth:b.span,height:Math.round((a.height+b.height)/2)},source:{method:'orthogonal_image_reference',width_view:a.evidence,depth_view:b.evidence},heights:[a.height,b.height],tolerance};
  };
  // Separate glass-vak geometry from product specifications and engineering approval.
  const paneFields=['u','v','width','height'];
  const paneCode=v=>typeof v==='string'&&/^[A-Za-z0-9_-]{1,64}$/.test(v);
  const paneGeometry=(pane,parent,env)=>{
    if(!parent||!validFace(pane.face)||!visibleInView(parent,env,pane.face)
      ||!paneFields.every(k=>mm(pane[k],k==='width'||k==='height'))
      ||pane.u+pane.width>(sideFace(pane.face)?parent.depth:parent.width)||pane.v+pane.height>parent.height)
      throw Error('Glasvak moet volledig binnen het gekozen buitenvlak van het gekoppelde bouwdeel liggen.');
    const {face,u,v,width,height}=pane,z=parent.z+v;
    if(face==='front')return {x:parent.x+u,y:0,z,width,depth:0,height};
    if(face==='back')return {x:parent.x+parent.width-u-width,y:env.depth,z,width,depth:0,height};
    if(face==='right')return {x:env.width,y:parent.y+u,z,width:0,depth:width,height};
    return {x:0,y:parent.y+parent.depth-u-width,z,width:0,depth:width,height};
  };
  const normalizePanes=(raw,positions,env)=>{
    if(!Array.isArray(raw)||raw.length>300)throw Error('Ongeldige glasvakken (maximaal 300).');
    const parents=new Map(positions.map(p=>[p.position,p])),seen=new Set(positions.map(p=>p.position.toLowerCase())),result=[];
    for(const pane of raw){
      if(!pane||!paneCode(pane.code)||seen.has(pane.code.toLowerCase())||!paneCode(pane.parent))throw Error('Unieke glasvakcode en gekoppelde bouwdeelpositie vereist.');
      const parent=parents.get(pane.parent);
      paneGeometry(pane,parent,env);
      if(result.some(q=>q.parent===pane.parent&&(q.face!==pane.face||(pane.u<q.u+q.width&&pane.u+pane.width>q.u&&pane.v<q.v+q.height&&pane.v+pane.height>q.v))))
        throw Error('Glasvakken binnen hetzelfde kozijn moeten op één gevel liggen en mogen niet overlappen.');
      seen.add(pane.code.toLowerCase());
      result.push({code:pane.code,parent:pane.parent,face:pane.face,...Object.fromEntries(paneFields.map(k=>[k,pane[k]]))});
    }
    return result;
  };
  const glassContext=(m,elements,building,revision,code)=>{
    if(!Number.isSafeInteger(building)||building<1||!Number.isSafeInteger(revision)||revision<1)throw Error('Sla de gebouwmodelrevisie eerst op.');
    const checked=normalize(m,elements),pane=checked.glass_panes?.find(p=>p.code===code),parent=checked.positions.find(p=>p.position===pane?.parent);
    if(!pane||!parent)throw Error('Glasvak ontbreekt.');
    return {schema:'brebo.building_model.glass_context.v1',building_id:building,model_revision:revision,unit:'mm',
      envelope:checked.envelope,parent:{position:parent.position,element_id:parent.element_id,element_revision:parent.element_revision,...Object.fromEntries(geometry.map(k=>[k,parent[k]]))},
      pane,geometry:paneGeometry(pane,parent,checked.envelope),status:'concept_geometry_only',
      measurement_verified:false,engineering_status:'requires_expert_review'};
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
      if(!['manual','drawing_trace','image_proposal'].includes(source)||typeof label!=='string'||new TextEncoder().encode(label).length>160||(source!=='manual'&&!label.trim()))throw Error('Bronverwijzing ontbreekt of is ongeldig.');
      const face=Object.hasOwn(p,'source_face')?p.source_face:undefined;
      if(Object.hasOwn(p,'source_face')&&(!validFace(face)||!label.trim()))throw Error('Ongeldige brongevel.');
      return {position:p.position,element_id:p.element_id,element_revision:p.element_revision,...Object.fromEntries(geometry.map(k=>[k,p[k]])),measure:p.measure==null?null:measurement(p.measure),placement_source:source,source_label:label,...(face===undefined?{}:{source_face:face})};
    });
    let source={};
    if(Object.hasOwn(m,'envelope_source')){
      if(m.envelope_source?.method!=='orthogonal_image_reference')throw Error('Ongeldige bron van de omhulling.');
      const proposal=envelopeProposal(m.envelope_source.width_view,m.envelope_source.depth_view);
      if(!sizes.every(k=>envelope[k]===proposal.envelope[k]))throw Error('De gebouwmaten komen niet overeen met de beeldbronnen.');
      source={envelope_source:proposal.source};
    }
    const panes=Object.hasOwn(m,'glass_panes')?{glass_panes:normalizePanes(m.glass_panes,positions,envelope)}:{};
    return {unit:'mm',envelope,positions,...source,...panes};
  };
  // Validate the changed position independently. Other stale positions stay visible
  // and repairable, but full-model normalization is still required for export/save.
  const applyPosition = (model,next,selected,elements) => {
    const single={...model,positions:[next]};delete single.glass_panes;
    const checked=normalize(single,elements).positions[0];
    const index=model.positions.findIndex(p=>p.position===selected);
    const positions=model.positions.slice();
    if (positions.some((p,i)=>i!==index&&p.position.toLowerCase()===checked.position.toLowerCase())) throw Error('Positiecode ontbreekt of is dubbel.');
    if (index>=0) positions[index]=checked;
    else {
      if (positions.length>=500) throw Error('Maximaal 500 posities per concept.');
      positions.push(checked);
    }
    if(Object.hasOwn(model,'glass_panes'))normalizePanes(model.glass_panes,positions,model.envelope);
    return {...model,positions};
  };
  // Orthographic camera: uniform scale keeps all model dimensions proportional.
  const projection = (xyz,center,yaw,pitch,scale,w,h) => {
    const [x,y,z] = xyz.map((v,i)=>v-center[i]);
    const xx = Math.cos(yaw)*x-Math.sin(yaw)*y;
    const yy = Math.sin(yaw)*x+Math.cos(yaw)*y;
    return [w/2+xx*scale,h/2+(yy*Math.sin(pitch)-z*Math.cos(pitch))*scale];
  };
  // A fixed orthographic view exposes exactly two axes. The hidden axis and
  // the measured dimensions never change when placing the centre graphically.
  const fixedViews=Object.freeze({
    front:{axis:'y',size:'depth',end:false,yaw:0,pitch:0,label:'Voorgevel'},
    right:{axis:'x',size:'width',end:true,yaw:-Math.PI/2,pitch:0,label:'Rechtergevel'},
    back:{axis:'y',size:'depth',end:true,yaw:Math.PI,pitch:0,label:'Achtergevel'},
    left:{axis:'x',size:'width',end:false,yaw:Math.PI/2,pitch:0,label:'Linkergevel'},
    top:{axis:'z',size:'height',end:true,yaw:0,pitch:Math.PI/2,label:'Bovenaanzicht'}
  });
  const fixedView=view=>{const key=view==='side'?'left':view;return Object.hasOwn(fixedViews,key)?fixedViews[key]:null;};
  const hiddenAxis = view => fixedView(view)?.axis;
  // A fixed elevation is an exterior surface of the rectangular envelope,
  // not a projection through the volume. Actual geometry is authoritative;
  // source_face is provenance and can differ after a manual move.
  const visibleInView=(position,env,view)=>{
    const face=fixedView(view);
    if(!face)return true;
    return face.end?position[face.axis]+position[face.size]===env[face.size]:position[face.axis]===0;
  };
  const validPlacementInput=(position,view)=>Boolean(hiddenAxis(view))&&sizes.every(k=>mm(position[k],true))&&mm(position[hiddenAxis(view)]);
  const placeInView = (position,env,view,point,scale,w,h) => {
    if (!hiddenAxis(view))throw Error('Kies een vast gevel- of bovenaanzicht om een positie te plaatsen.');
    if (!env || !sizes.every(k=>mm(env[k],true)) || !validPlacementInput(position,view)
        || !Array.isArray(point) || point.length!==2 || !point.every(Number.isFinite)
        || !Number.isFinite(scale) || scale<=0 || !Number.isFinite(w) || w<=0 || !Number.isFinite(h) || h<=0)
      throw Error('Vul de maten en de overige coördinaat in.');
    const dx=(point[0]-w/2)/scale, dy=(point[1]-h/2)/scale;
    const next={...position};
    if(view==='front'){
      next.x=Math.round(env.width/2+dx-position.width/2);
      next.z=Math.round(env.height/2-dy-position.height/2);
    }else if(view==='back'){
      next.x=Math.round(env.width/2-dx-position.width/2);
      next.z=Math.round(env.height/2-dy-position.height/2);
    }else if(view==='side'||view==='left'||view==='right'){
      next.y=Math.round(env.depth/2+(view==='right'?dx:-dx)-position.depth/2);
      next.z=Math.round(env.height/2-dy-position.height/2);
    }else if(view==='top'){
      next.x=Math.round(env.width/2+dx-position.width/2);
      next.y=Math.round(env.depth/2+dy-position.depth/2);
    }else throw Error('Kies een vast gevel- of bovenaanzicht om een positie te plaatsen.');
    if(!axes.every((a,i)=>mm(next[a])&&next[a]+next[sizes[i]]<=env[sizes[i]]))
      throw Error('De volledige positie moet binnen de gebouwomhulling blijven.');
    return next;
  };
  // Only an explicitly supplied observation payload, not a trusted capture.
  // Accept the existing camelCase payload as well as Measure API snake_case.
  const measureProposal = raw => {
    const observations=Array.isArray(raw)?raw:raw?.observations;
    if(!Array.isArray(observations)||observations.length>6)throw Error('Ongeldige Measure-observaties.');
    return measurement(observations.map(v=>{
      if(!v||typeof v!=='object')throw Error('Ongeldige Measure-bron.');
      if(Object.hasOwn(v,'uncertaintyMm')&&Object.hasOwn(v,'uncertainty_mm')&&v.uncertaintyMm!==v.uncertainty_mm)
        throw Error('Tegenstrijdige meetonzekerheid.');
      return {...v,uncertaintyMm:v.uncertaintyMm??v.uncertainty_mm??null};
    }));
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
  // Looking square-on from outside: front goes +X, right +Y, back -X,
  // left -Y. Horizontal span follows the chosen wall, not always X.
  const facadeProjection=(calibration,a,b,env,face)=>{
    if(!validFace(face)||!env||!sizes.every(k=>mm(env[k],true)))throw Error('Kies een gevel en gecontroleerde gebouwmaten.');
    const span=sideFace(face)?env.depth:env.width;
    const p=traceOpening(calibration,a,b,{width:span,height:env.height});
    const reversed=face==='back'||face==='left';
    return {along:reversed?span-p.x-p.width:p.x,z:p.z,span:p.width,height:p.height};
  };
  const facadeGeometry=(p,env,face,thickness)=>{
    if(!validFace(face)||!env||!sizes.every(k=>mm(env[k],true))||!mm(thickness,true)||thickness>(sideFace(face)?env.width:env.depth))
      throw Error('Vul de gecontroleerde bouwdeeldikte binnen de gebouwomhulling in.');
    if(!p||!mm(p.along)||!mm(p.z)||!mm(p.span,true)||!mm(p.height,true)||p.along+p.span>(sideFace(face)?env.depth:env.width)||p.z+p.height>env.height)
      throw Error('Opening valt buiten de gekozen gevel.');
    if(face==='front'||face==='back')
      return {x:p.along,y:face==='front'?0:env.depth-thickness,z:p.z,width:p.span,depth:thickness,height:p.height};
    return {x:face==='left'?0:env.width-thickness,y:p.along,z:p.z,width:thickness,depth:p.span,height:p.height};
  };
  const facadeDetection=(box,env,face)=>facadeProjection([0,0,1,1],[box.left,box.top],[box.right,box.bottom],env,face);
  // Detect bounded, closed axis-aligned contrast frames in a calibrated crop.
  // This is a geometric suggestion, not semantic recognition or a measured size.
  const detectOpenings = (rgba,w,h) => {
    if(!Number.isInteger(w)||!Number.isInteger(h)||w<40||h<40||w>900||h>900||rgba?.length!==4*w*h)
      throw Error('Ongeldige of te kleine afbeeldingsuitsnede.');
    const minSide=Math.max(10,Math.round(Math.min(w,h)*.022));
    const gray=new Uint8Array(w*h), horizontal=new Uint8Array(w*h), vertical=new Uint8Array(w*h);
    for(let i=0;i<gray.length;i++){
      const j=4*i, a=rgba[j+3]/255;
      gray[i]=Math.round((.299*rgba[j]+.587*rgba[j+1]+.114*rgba[j+2])*a+255*(1-a));
    }
    for(let y=1;y<h-1;y++)for(let x=1;x<w-1;x++){
      const i=y*w+x;
      horizontal[i]=Math.abs(gray[i-w]-gray[i+w])>=28?1:0;
      vertical[i]=Math.abs(gray[i-1]-gray[i+1])>=28?1:0;
    }
    const lines=[];
    for(let y=2;y<h-2;y++){
      let start=-1,last=-1, hits=0;
      const finish=()=>{
        if(start>=0&&last-start>=minSide&&hits/(last-start+1)>=.78)
          lines.push({y,a:start,b:last});
        start=-1;last=-1;hits=0;
      };
      for(let x=2;x<w-2;x++){
        if(horizontal[y*w+x]){
          if(start<0)start=x;
          last=x;hits++;
        }else if(start>=0&&x-last>2)finish();
      }
      finish();
    }
    // Refuse ambiguous/noisy images instead of silently cutting off the scan.
    if(lines.length>650)throw Error('Te veel losse lijnen; kies een rustig, recht gevelbeeld of markeer handmatig.');
    const nearPrefix=new Uint16Array((h+1)*w);
    for(let y=0;y<h;y++)for(let x=0;x<w;x++){
      let found=0;
      for(let xx=Math.max(0,x-3);xx<=Math.min(w-1,x+3);xx++)
        if(vertical[y*w+xx]){found=1;break;}
      nearPrefix[(y+1)*w+x]=nearPrefix[y*w+x]+found;
    }
    const support=(x,y1,y2)=>(nearPrefix[y2*w+x]-nearPrefix[(y1+1)*w+x])/(y2-y1-1);
    const boxes=[];
    for(let i=0;i<lines.length;i++)for(let j=i+1;j<lines.length;j++){
      const a=lines[i],b=lines[j],height=b.y-a.y;
      if(height<minSide)continue;
      const tolerance=Math.max(3,Math.round(Math.min(a.b-a.a,b.b-b.a)*.075));
      if(Math.abs(a.a-b.a)>tolerance||Math.abs(a.b-b.b)>tolerance)continue;
      const left=Math.round((a.a+b.a)/2),right=Math.round((a.b+b.b)/2),width=right-left;
      if(width<minSide||width/height>10||height/width>10)continue;
      if(left<=3||right>=w-4||a.y<=3||b.y>=h-4||width*height>.78*w*h)continue;
      if(support(left,a.y,b.y)<.78||support(right,a.y,b.y)<.78)continue;
      boxes.push({left,top:a.y,right,bottom:b.y,area:width*height});
      if(boxes.length>2500)throw Error('Te veel overlappende kaders; kies een kleinere uitsnede.');
    }
    const overlap=(a,b)=>Math.max(0,Math.min(a.right,b.right)-Math.max(a.left,b.left))*Math.max(0,Math.min(a.bottom,b.bottom)-Math.max(a.top,b.top));
    const linesByRow=Array.from({length:h},()=>[]);
    for(const line of lines)linesByRow[line.y].push(line);
    // Average support alone can bridge the space between vertically aligned frames.
    // Reject a long side interruption, or a short break on both sides bracketed
    // by aligned horizontal edges. A continuous frame with a muntin still wins.
    const bridgesFrames=box=>{
      const {left,right,top,bottom}=box;
      const tolerance=Math.max(3,Math.round((right-left)*.075));
      const hasEdge=(x,y)=>nearPrefix[(y+1)*w+x]>nearPrefix[y*w+x];
      const alignedLine=(from,to)=>{
        for(let y=Math.max(top,from);y<=Math.min(bottom,to);y++)
          if(linesByRow[y].some(l=>Math.abs(l.a-left)<=tolerance&&Math.abs(l.b-right)<=tolerance))return true;
        return false;
      };
      let leftGap=0,rightGap=0;
      for(let y=top+1;y<bottom;y++){
        const l=hasEdge(left,y),r=hasEdge(right,y);
        leftGap=l?0:leftGap+1;rightGap=r?0:rightGap+1;
        if(leftGap>4||rightGap>4)return true;
        if(!l&&!r&&alignedLine(y-4,y-1)&&alignedLine(y+1,y+4))return true;
      }
      return false;
    };
    const distinct=[];
    for(const box of boxes.filter(box=>!bridgesFrames(box)).sort((a,b)=>b.area-a.area)){
      // Remove paired inside/outside edges and nested muntin rectangles.
      if(distinct.some(other=>overlap(box,other)/box.area>.88||overlap(box,other)/(box.area+other.area-overlap(box,other))>.68))continue;
      distinct.push(box);
      if(distinct.length>80)throw Error('Meer dan 80 herkenningsvoorstellen; kies een kleinere uitsnede.');
    }
    return distinct.sort((a,b)=>a.top-b.top||a.left-b.left).map(({left,top,right,bottom},i)=>({
      number:i+1,left:left/w,top:top/h,right:right/w,bottom:bottom/h
    }));
  };
  const detectedGeometry=(box,env)=>traceOpening([0,0,1,1],[box.left,box.top],[box.right,box.bottom],env);
  const addDetectedPositions=(model,boxes,elementId,depth,prefix,label,elements,face='front')=>{
    if(!Array.isArray(boxes)||!boxes.length||boxes.length>80||!model.envelope||!mm(depth,true)
        ||typeof prefix!=='string'||!/^[A-Za-z0-9_-]{1,60}$/.test(prefix)||!elements.has(elementId)||!validFace(face))
      throw Error('Kies voorstellen, een bouwdeel, een codeprefix, een gevel en de gecontroleerde bouwdeeldikte.');
    if(model.positions.length+boxes.length>500)throw Error('Maximaal 500 posities per concept.');
    let result=model;
    const numbers=new Set();
    for(const box of boxes){
      if(!Number.isInteger(box.number)||box.number<1||box.number>80||numbers.has(box.number))
        throw Error('Dubbel of ongeldig voorstelnummer.');
      numbers.add(box.number);
      const env=model.envelope, geom=facadeGeometry(facadeDetection(box,env,face),env,face,depth);
      const next={position:prefix+'-'+String(box.number).padStart(3,'0'),element_id:elementId,
        element_revision:elements.get(elementId).revision,...geom,measure:null,placement_source:'image_proposal',source_label:label,source_face:face};
      const duplicate=result.positions.some(p=>{
        if(p.element_id!==elementId)return false;
        if(geometry.every(k=>p[k]===next[k]))return true;
        if(p.source_face&&p.source_face!==face)return false;
        const sameWall=face==='front'?p.y===0:face==='back'?p.y+p.depth===env.depth:face==='left'?p.x===0:p.x+p.width===env.width;
        if(!sameWall)return false;
        const along=sideFace(face)?'y':'x', extent=sideFace(face)?'depth':'width';
        const area=Math.max(0,Math.min(p[along]+p[extent],next[along]+next[extent])-Math.max(p[along],next[along]))*
          Math.max(0,Math.min(p.z+p.height,next.z+next.height)-Math.max(p.z,next.z));
        return area/(p[extent]*p.height+next[extent]*next.height-area)>.86;
      });
      if(duplicate)throw Error('Een vrijwel gelijke positie voor dit bouwdeel bestaat al; controleer de registratie.');
      result=applyPosition(result,next,null,elements);
    }
    return result;
  };
  const corners = (p) => Array.from({length:8},(_,i)=>[p.x+((i&1)?p.width:0),p.y+((i&2)?p.depth:0),p.z+((i&4)?p.height:0)]);
  const edges = Array.from({length:8},(_,i)=>[1,2,4].filter(b=>!(i&b)).map(b=>[i,i|b])).flat();
  if (typeof module !== 'undefined') module.exports={normalize,applyPosition,measurement,projection,corners,edges,traceOpening,placeInView,measureProposal,detectOpenings,detectedGeometry,addDetectedPositions,facadeProjection,facadeGeometry,facadeDetection,envelopeView,envelopeProposal,visibleInView,normalizePanes,paneGeometry,glassContext};
  if (typeof document === 'undefined') return;
  const root = document.querySelector('[data-building-model]');
  if (!root) return;
  const el = key => root.querySelector('[data-'+key+']');
  const modelElements = new Map(JSON.parse(root.dataset.elements).map(e=>[e.id,e]));
  const savedModel=JSON.parse(root.dataset.model);
  let model = JSON.parse(root.dataset.model), selected = null, measure = null, placementSource='manual', sourceFace=undefined, measureReadSequence=0;
  let calibration=null, calibratedFace=null, traceMode=null, traceFirst=null, referenceLabel='', referenceSequence=0, detections=[];
  let yaw = -.65, pitch = .55, zoom = 1, drag = null, view='iso', placing=false;
  const notice = message => {el('model-notice').textContent=message;};
  const canvas = el('model-canvas'), ctx = canvas.getContext('2d');
  const readInputs = (selector,fields) => Object.fromEntries(fields.map(k=>[k,root.querySelector('['+selector+'="'+k+'"]').valueAsNumber]));
  const setInputs = (selector,fields,obj) => fields.forEach(k=>{root.querySelector('['+selector+'="'+k+'"]').value=obj?.[k]??'';});
  const cameraScale = env => Math.min(canvas.width,canvas.height)*.78/Math.hypot(...sizes.map(k=>env[k]))*zoom;
  const armPlacement = on => {
    placing=on;
    if(el('place-graphic'))el('place-graphic').setAttribute('aria-pressed',String(on));
  };
  function draw() {
    ctx.clearRect(0,0,canvas.width,canvas.height);
    const fixed=fixedView(view),status=el('view-status'),theme=getComputedStyle(root);
    for(const button of root.querySelectorAll('[data-view]')){
      if(!button.hasAttribute('data-reset'))button.setAttribute('aria-pressed',String(button.dataset.view===view));
    }
    canvas.setAttribute('aria-label',fixed?fixed.label+' van het gebouw':'Draaibaar draadmodel van het gebouw');
    if (!model.envelope) {if(status)status.textContent='';ctx.fillStyle=theme.color;ctx.font='20px system-ui';ctx.textAlign='center';ctx.fillText('Nog geen gebouwomhulling',canvas.width/2,canvas.height/2);return;}
    const env = model.envelope, center = sizes.map(k=>env[k]/2);
    const scale = cameraScale(env);
    const project = v=>projection(v,center,yaw,pitch,scale,canvas.width,canvas.height);
    const box = (p,color,width) => {
      const c = corners(p).map(project);
      ctx.strokeStyle=color;ctx.lineWidth=width;ctx.beginPath();
      for (const [a,b] of edges) {ctx.moveTo(...c[a]);ctx.lineTo(...c[b]);}ctx.stroke();
    };
    const outer={x:0,y:0,z:0,...env};
    const positions=fixed?model.positions.filter(p=>visibleInView(p,env,view)):model.positions;
    if(status)status.textContent=fixed?fixed.label+' — '+positions.length+' van '+model.positions.length+' posities zichtbaar op dit buitenvlak. Overige posities blijven zichtbaar in 3D.':'';
    const rectangle=p=>{
      const c=corners(p).map(project),xs=c.map(v=>v[0]),ys=c.map(v=>v[1]);
      return [Math.min(...xs),Math.min(...ys),Math.max(...xs)-Math.min(...xs),Math.max(...ys)-Math.min(...ys)];
    };
    if(fixed){
      const bounds=rectangle(outer);
      ctx.fillStyle=theme.getPropertyValue('--office-raised').trim()||'#f7f9fc';
      ctx.fillRect(...bounds);
      ctx.strokeStyle=theme.color;ctx.lineWidth=1.3;ctx.strokeRect(...bounds);
    }else box(outer,theme.color,1.3);
    for (const p of positions) {
      const stale = modelElements.get(p.element_id)?.revision!==p.element_revision;
      const color = stale?'#bd7219':p.position===selected?'#c3297b':'#2385c9';
      if(fixed){
        ctx.strokeStyle=color;ctx.lineWidth=p.position===selected?3:2;ctx.strokeRect(...rectangle(p));
      }else box(p,color,p.position===selected?3:2);
      const at = project([p.x+p.width/2,p.y+p.depth/2,p.z+p.height/2]);
      ctx.fillStyle=color;ctx.font='bold 14px system-ui';ctx.textAlign='center';ctx.fillText(p.position, ...at);
    }
    for(const pane of model.glass_panes??[]){
      if(fixed&&(view==='side'?'left':view)!==pane.face)continue;
      const parent=model.positions.find(p=>p.position===pane.parent);
      let g;try{g=paneGeometry(pane,parent,env);}catch{continue;}
      const color=theme.getPropertyValue('--office-purple').trim()||'#7955cf';
      if(fixed){ctx.strokeStyle=color;ctx.lineWidth=2;ctx.strokeRect(...rectangle(g));}else box(g,color,2);
      const at=project([g.x+g.width/2,g.y+g.depth/2,g.z+g.height/2]);
      ctx.fillStyle=color;ctx.font='12px system-ui';ctx.textAlign='center';ctx.fillText(pane.code,...at);
    }
  }
  function choose(p) {
    armPlacement(false);
    measureReadSequence++;
    selected = p?.position??null;
    if (root.dataset.manage==='1') {
      el('position').value=p?.position??'';
      el('element').value=p?.element_id??'';
      setInputs('data-geometry',geometry,p);
      placementSource=p?.placement_source??'manual';sourceFace=p?.source_face;el('source-label').value=p?.source_label??'';
      measure=p?.measure??null;
      el('measure').value=measure?JSON.stringify(measure,null,2):'';
      el('measure-status').textContent=measure?'Meetvoorstel gekoppeld; niet gevalideerd.':'';
    }
    refresh();
  }
  function refresh() {
    draw();
    const sourceSummary=el('envelope-source-summary');
    if(sourceSummary){
      const source=model.envelope_source;
      sourceSummary.textContent=source?'Omhulling uit twee gemarkeerde beeldreferenties (concept): '+faces[source.width_view.face]+' — '+source.width_view.source_label+'; '+faces[source.depth_view.face]+' — '+source.depth_view.source_label+'.':'';
    }
    const list=el('position-list');list.replaceChildren();
    for (const p of model.positions) {
      const e=modelElements.get(p.element_id), item=document.createElement('p'), b=document.createElement('button');
      b.type='button';b.textContent=p.position+' · '+(e?.code??'Bouwdeel niet beschikbaar');b.setAttribute('aria-pressed',String(selected===p.position));
      b.addEventListener('click',()=>choose(p));item.append(b,document.createTextNode(' — '+p.width+' × '+p.depth+' × '+p.height+' mm; XYZ '+[p.x,p.y,p.z].join(' / ')+(e?.revision!==p.element_revision?' · bron gewijzigd':'')+(p.measure?' · Measure-concept':'')+(p.placement_source==='image_proposal'?' · Beeldvoorstel':'')+(validFace(p.source_face)?' · '+faces[p.source_face]:'') ));
      if (root.dataset.manage==='1') {
        const remove=document.createElement('button');remove.type='button';remove.textContent='Verwijder';remove.addEventListener('click',()=>{if(model.glass_panes?.some(q=>q.parent===p.position)){notice('Verwijder eerst de gekoppelde glasvakken.');return;}model.positions=model.positions.filter(q=>q.position!==p.position);choose(null);notice('Positie verwijderd uit concept.');});item.append(' ',remove);
      }
      list.append(item);
    }
    if (!model.positions.length) list.textContent='Nog geen bouwdeelposities.';
    refreshPanes();
    if (el('save-button')) {try {normalize(model,modelElements);el('save-button').disabled=false;}catch{el('save-button').disabled=true;}}
  }
  function refreshPanes(){
    const list=el('pane-list');if(!list)return;
    const context=el('pane-context-json');if(context)context.value='';
    if(el('pane-parent'))el('pane-parent').textContent=selected?'Gekozen bouwdeelpositie: '+selected:'Selecteer eerst een bouwdeelpositie.';
    list.replaceChildren();
    for(const pane of model.glass_panes??[]){
      const row=document.createElement('p'),pick=document.createElement('button');
      pick.type='button';pick.textContent=pane.code+' · '+pane.parent+' · '+faces[pane.face];
      pick.addEventListener('click',()=>{
        choose(model.positions.find(p=>p.position===pane.parent));
        if(root.dataset.manage==='1'){
          if(el('pane-details'))el('pane-details').open=true;
          el('pane-code').value=pane.code;el('pane-face').value=pane.face;setInputs('data-pane-field',paneFields,pane);
        }
      });
      row.append(pick,document.createTextNode(' — '+pane.width+' × '+pane.height+' mm · technische beoordeling vereist'));
      if(root.dataset.manage==='1'){
        const remove=document.createElement('button');remove.type='button';remove.textContent='Verwijder glasvak';
        remove.addEventListener('click',()=>{model={...model,glass_panes:model.glass_panes.filter(q=>q.code!==pane.code)};refresh();notice('Glasvak verwijderd uit concept.');});
        const transfer=document.createElement('button');transfer.type='button';transfer.textContent='Glascontext tonen';
        transfer.addEventListener('click',()=>{
          try{
            if(JSON.stringify(normalize(savedModel,modelElements))!==JSON.stringify(normalize(model,modelElements)))throw Error('Bewaar eerst de gewijzigde conceptrevisie en herlaad.');
            context.value=JSON.stringify(glassContext(model,modelElements,Number(root.dataset.building),Number(root.dataset.revision),pane.code),null,2);
            if(el('pane-details'))el('pane-details').open=true;
            notice('Uitsluitend conceptgeometrie voor gecontroleerde overdracht aan de glasmodule; geen meet- of technische vrijgave.');
          }catch(e){if(context)context.value='';notice(e.message);}
        });
        row.append(' ',remove,' ',transfer);
      }
      list.append(row);
    }
    if(!model.glass_panes?.length)list.textContent='Nog geen glasvakken geregistreerd.';
  }
  root.querySelectorAll('[data-view]').forEach(b=>b.addEventListener('click',()=>{
    armPlacement(false);view=b.dataset.view;
    const fixed=fixedView(view);[yaw,pitch]=fixed?[fixed.yaw,fixed.pitch]:[-.65,.55];if(b.hasAttribute('data-reset'))zoom=1;draw();
  }));
  root.querySelectorAll('[data-zoom]').forEach(b=>b.addEventListener('click',()=>{zoom=Math.max(.2,Math.min(5,zoom*Math.pow(1.25,Number(b.dataset.zoom))));draw();}));
  canvas.addEventListener('pointerdown',e=>{
    if(!e.isPrimary||e.button!==0||drag)return;
    drag={id:e.pointerId,x:e.clientX,y:e.clientY,startX:e.clientX,startY:e.clientY,placing,moved:false};
    canvas.setPointerCapture(e.pointerId);
  });
  canvas.addEventListener('pointermove',e=>{
    if(!drag||drag.id!==e.pointerId)return;
    if(Math.hypot(e.clientX-drag.startX,e.clientY-drag.startY)>6)drag.moved=true;
    if(drag.placing||!drag.moved)return;
    view='free';armPlacement(false);
    yaw+=(e.clientX-drag.x)*.009;pitch=Math.max(-Math.PI/2,Math.min(Math.PI/2,pitch+(e.clientY-drag.y)*.009));drag.x=e.clientX;drag.y=e.clientY;draw();
  });
  canvas.addEventListener('pointerup',e=>{
    if(!drag||drag.id!==e.pointerId)return;
    const wasPlacing=drag.placing;
    const click=wasPlacing&&!drag.moved&&Math.hypot(e.clientX-drag.startX,e.clientY-drag.startY)<=6;
    drag=null;
    if(wasPlacing&&!click){armPlacement(false);notice('Grafisch plaatsen geannuleerd. Kies opnieuw.');}
    if(!click||!placing||root.dataset.manage!=='1')return;
    armPlacement(false);
    try{
      const rect=canvas.getBoundingClientRect();
      if(!rect.width||!rect.height)throw Error('Aanzicht niet zichtbaar.');
      const point=[(e.clientX-rect.left)*canvas.width/rect.width,(e.clientY-rect.top)*canvas.height/rect.height];
      if(point[0]<0||point[0]>canvas.width||point[1]<0||point[1]>canvas.height)throw Error('Klik binnen het aanzicht.');
      const next=placeInView(readPosition(),model.envelope,view,point,cameraScale(model.envelope),canvas.width,canvas.height);
      // This is a new human placement, not an unchanged drawing trace.
      commitPosition({...next,placement_source:'manual'});
    }catch(err){notice(err.message);}
  });
  for (const event of ['pointercancel','lostpointercapture']) canvas.addEventListener(event,e=>{
    if(drag?.id===e.pointerId){drag=null;armPlacement(false);}
  });
  function readPosition() {
    const id=Number(el('element').value);
    const label=el('source-label').value.trim();
    return {position:el('position').value.trim(),element_id:id,element_revision:modelElements.get(id)?.revision,...readInputs('data-geometry',geometry),measure,placement_source:placementSource,source_label:label,...(sourceFace===undefined||placementSource==='manual'&&!label?{}:{source_face:sourceFace})};
  }
  function commitPosition(next) {
    model=applyPosition(model,next,selected,modelElements);
    choose(model.positions.find(p=>p.position===next.position));
    try {
      normalize(model,modelElements);
      notice('Positie aangepast in concept.'+(visibleInView(next,model.envelope,view)?'':' Deze positie ligt achter het gekozen buitenvlak; bekijk deze in 3D.'));
    } catch {
      notice('Positie aangepast. Controleer ook de overige verouderde posities vóór opslag.');
    }
  }
  if (root.dataset.manage==='1') {
    setInputs('data-envelope',sizes,model.envelope);
    const attempt=fn=>()=>{try{fn();}catch(e){notice(e.message||'Concept niet gewijzigd.');}};
    const checkedDetections=new Set();
    const clearDetection=()=>{
      detections=[];checkedDetections.clear();
      el('detection-panel').hidden=true;el('detection-list').replaceChildren();el('detection-status').textContent='';
      const preview=el('detection-preview');preview.width=1;preview.height=1;
    };
    let dimensionCapture=null,envelopeViews={};
    const showProposal=()=>{
      const list=Object.values(envelopeViews).map(v=>{const a=envelopeView(v);return faces[v.face]+' ('+v.source_label+'): '+a.span+' × '+a.height+' mm';});
      const output=el('envelope-proposal-status'),button=el('envelope-proposal-apply');
      button.disabled=true;
      let message=list.join(' · ');
      if(envelopeViews.width&&envelopeViews.depth){
        try{
          const candidate=envelopeProposal(envelopeViews.width,envelopeViews.depth);
          message+=' · Voorstel: '+sizes.map(k=>candidate.envelope[k]).join(' × ')+' mm (X × Y × Z; hoogte gemiddeld).';
          button.disabled=false;
        }catch(e){message+=' · '+e.message;}
      }else message+=(message?' · ':'')+'Markeer een voor-/achtergevel én een zijgevel.';
      output.textContent=message;
    };
    const resetCalibration=()=>{
      calibration=null;calibratedFace=null;traceMode=null;traceFirst=null;clearDetection();
      if(dimensionCapture){dimensionCapture=null;el('envelope-view-status').textContent='Markering geannuleerd; start opnieuw.';}
    };
    const clearEnvelopeViews=()=>{envelopeViews={};showProposal();el('envelope-view-status').textContent='';};
    const sameEnvelope=(a,b)=>a&&b&&sizes.every(k=>a[k]===b[k]);
    const referenceFace=()=>el('reference-face').value;
    el('reference-face').addEventListener('change',()=>{
      resetCalibration();el('trace-status').textContent='Gevel gewijzigd. Kalibreer opnieuw vóór herkennen of markeren.';
    });
    el('envelope-apply').addEventListener('click',attempt(()=>{
      const next={...model,envelope:readInputs('data-envelope',sizes)};
      if(!sameEnvelope(model.envelope,next.envelope))delete next.envelope_source;
      const checked=normalize(next,modelElements);
      armPlacement(false);model=checked;resetCalibration();clearEnvelopeViews();refresh();notice('Omhulling aangepast.');
    }));
    el('envelope-capture').addEventListener('click',attempt(()=>{
      resetCalibration();
      const image=el('reference-image'),face=referenceFace(),axis=el('envelope-reference-axis').value,known=el('envelope-reference-mm').valueAsNumber;
      const w=image.naturalWidth,h=image.naturalHeight;
      if(image.hidden||!image.complete||!referenceLabel||!validFace(face)||!['horizontal','vertical'].includes(axis)||!mm(known,true)
        ||!Number.isInteger(w)||!Number.isInteger(h)||w<40||h<40||w*h>30000000)throw Error('Kies een geladen rechte gevelafbeelding en vul een bekende maat in mm in.');
      dimensionCapture={face,source_label:referenceLabel,image_width_px:w,image_height_px:h,reference_axis:axis,reference_mm:known,points:[]};
      traceMode='envelope';el('envelope-view-status').textContent='Klik op het eerste uiteinde van de bekende maatlijn.';
    }));
    for(const field of ['envelope-reference-axis','envelope-reference-mm'])el(field).addEventListener('input',()=>{
      if(dimensionCapture)resetCalibration();
    });
    el('envelope-proposal-clear').addEventListener('click',()=>{resetCalibration();clearEnvelopeViews();});
    el('envelope-proposal-apply').addEventListener('click',attempt(()=>{
      if(dimensionCapture)throw Error('Rond de huidige markering eerst af of annuleer deze.');
      const proposal=envelopeProposal(envelopeViews.width,envelopeViews.depth);
      if(model.positions.length&&!sameEnvelope(model.envelope,proposal.envelope))throw Error('Deze andere omhulling kan bestaande posities losmaken. Controleer en wijzig maten en posities handmatig.');
      const checked=normalize({...model,envelope:proposal.envelope,envelope_source:proposal.source},modelElements);
      armPlacement(false);model=checked;resetCalibration();clearEnvelopeViews();setInputs('data-envelope',sizes,model.envelope);refresh();notice('Beeldvoorstel toegepast aan het concept. Controleer en sla de revisie afzonderlijk op.');
    }));
    showProposal();
    el('position-apply').addEventListener('click',attempt(()=>commitPosition(readPosition())));
    el('pane-apply')?.addEventListener('click',attempt(()=>{
      if(!selected)throw Error('Selecteer eerst een bouwdeelpositie.');
      const pane={code:el('pane-code').value.trim(),parent:selected,face:el('pane-face').value,...readInputs('data-pane-field',paneFields)};
      const panes=[...(model.glass_panes??[])],index=panes.findIndex(q=>q.code===pane.code);
      if(index>=0){
        if(panes[index].parent!==selected)throw Error('Glasvakcode hoort bij een andere bouwdeelpositie.');
        panes[index]=pane;
      }else panes.push(pane);
      model=normalize({...model,glass_panes:panes},modelElements);refresh();notice('Glasvak in concept bijgewerkt; nog geen technische vrijgave.');
    }));
    el('place-graphic').addEventListener('click',attempt(()=>{
      if(placing){armPlacement(false);notice('Grafisch plaatsen geannuleerd.');return;}
      if(!fixedView(view))throw Error('Kies eerst een vast gevel- of bovenaanzicht.');
      if(!model.envelope)throw Error('Vul eerst de gebouwomhulling in.');
      const next=readPosition();
      if(!modelElements.has(next.element_id)||!/^[A-Za-z0-9_-]{1,64}$/.test(next.position)||!validPlacementInput(next,view))
        throw Error('Selecteer een bouwdeel, vul de positiecode en maten in, plus '+hiddenAxis(view).toUpperCase()+'.');
      armPlacement(true);notice('Klik eenmaal in het aanzicht waar het middelpunt van de positie moet komen.');
    }));
    el('position-new').addEventListener('click',()=>choose(null));
    for(const input of root.querySelectorAll('[data-position],[data-source-label],[data-geometry]'))input.addEventListener('input',()=>{
      if(placing){armPlacement(false);notice('Invoer gewijzigd. Kies Grafisch plaatsen opnieuw.');}
    });
    el('element').addEventListener('change',()=>{armPlacement(false);measureReadSequence++;measure=null;el('measure').value='';el('measure-status').textContent='';});
    el('measure').addEventListener('input',()=>{measureReadSequence++;});
    el('measure-apply').addEventListener('click',attempt(()=>{
      if (!modelElements.has(Number(el('element').value))) throw Error('Selecteer eerst één bouwdeel.');
      armPlacement(false);
      measureReadSequence++;
      if(el('measure').value.length>20000)throw Error('Meetvoorstel is te groot (maximaal 20 kB).');
      const candidate=measureProposal(JSON.parse(el('measure').value));
      for(const size of ['width','height']) {
        const axisSize=size==='width'&&sideFace(sourceFace)?'depth':size;
        root.querySelector('[data-geometry="'+axisSize+'"]').value=Math.round(candidate.find(v=>v.key==='opening.'+size+'.middle').value.value);
      }
      measure=candidate;el('measure-status').textContent='Meetvoorstel geladen; controleer maten en bepaal XYZ handmatig.';
    }));
    // Load only into the manual JSON input. Existing explicit apply and save
    // actions remain required; file import does not claim capture identity.
    el('measure-file').addEventListener('change',async()=>{
      const input=el('measure-file'), file=input.files[0], sequence=++measureReadSequence;
      if(!file)return;
      try{
        if(file.size>20000)throw Error('Meetbestand is te groot (maximaal 20 kB).');
        const proposal=measureProposal(JSON.parse(await file.text()));
        if(sequence!==measureReadSequence)return;
        el('measure').value=JSON.stringify(proposal,null,2);
        el('measure-status').textContent='Meetbestand geladen. Controleer het bewijs en neem het voorstel over.';
      }catch(err){if(sequence===measureReadSequence)notice(err.message||'Meetbestand niet geladen.');}
      finally{if(input.files[0]===file)input.value='';}
    });
    el('measure-clear').addEventListener('click',()=>{measureReadSequence++;measure=null;el('measure').value='';el('measure-status').textContent='';});
    el('model-export').addEventListener('click',attempt(()=>{
      const normalized=normalize(model,modelElements);
      const blob=new Blob([JSON.stringify({building_id:Number(new URLSearchParams(location.search).get('id')),model:normalized},null,2)],{type:'application/json'});
      const url=URL.createObjectURL(blob), a=document.createElement('a');a.href=url;a.download='gebouwmodel-concept.json';a.click();setTimeout(()=>URL.revokeObjectURL(url),2000);
    }));
    el('model-import').addEventListener('change',async()=>{
      try{const file=el('model-import').files[0];if (!file||file.size>1000000)throw Error('Ongeldig of te groot conceptbestand.');
        const incoming=JSON.parse(await file.text());
        if(incoming.building_id!==Number(new URLSearchParams(location.search).get('id')))throw Error('Concept hoort bij een ander gebouw.');
        model=normalize(incoming.model,modelElements);resetCalibration();clearEnvelopeViews();setInputs('data-envelope',sizes,model.envelope);choose(null);notice('Concept geïmporteerd; controleer en sla op.');
      }catch(e){notice(e.message);}finally{el('model-import').value='';}
    });
    el('reference-file').addEventListener('change',()=>{
      const f=el('reference-file').files[0], image=el('reference-image'), sequence=++referenceSequence;
      resetCalibration();referenceLabel='';image.hidden=true;image.removeAttribute('src');
      if(!f||!['image/png','image/jpeg','image/webp'].includes(f.type)||f.size>10000000){notice('Kies een JPG, PNG of WebP van maximaal 10 MB.');return;}
      const reader=new FileReader();
      reader.onload=()=>{
        if(sequence!==referenceSequence)return;
        image.src=reader.result;image.hidden=false;
        const label=[...f.name].slice(0,100);
        while(new TextEncoder().encode(label.join('')).length>160)label.pop();
        referenceLabel=label.join('');
        el('trace-status').textContent='Kalibreer de gekozen gevel zodra de afbeelding zichtbaar is.';
      };
      reader.onerror=()=>{if(sequence===referenceSequence)traceStatus('Afbeelding kon niet worden gelezen.');};
      reader.readAsDataURL(f);
    });
    const traceStatus=message=>{el('trace-status').textContent=message;};
    const cropReference=()=>{
      const image=el('reference-image'), preview=el('detection-preview');
      if(!calibration||calibratedFace!==referenceFace()||!model.envelope||image.hidden||!image.complete||!image.naturalWidth||!image.naturalHeight
          ||image.naturalWidth*image.naturalHeight>30000000)
        throw Error('Kalibreer eerst een geladen gevelbeeld van maximaal 30 megapixels.');
      const [left,top,right,bottom]=calibration;
      if(!(left>=0&&top>=0&&right<=1&&bottom<=1&&right>left&&bottom>top))throw Error('Kalibratie valt buiten het beeld.');
      const sw=(right-left)*image.naturalWidth,sh=(bottom-top)*image.naturalHeight,ratio=Math.min(1,900/Math.max(sw,sh));
      preview.width=Math.floor(sw*ratio);preview.height=Math.floor(sh*ratio);
      if(preview.width<40||preview.height<40)throw Error('Kalibratie-uitsnede is te klein.');
      const context=preview.getContext('2d');
      context.drawImage(image,left*image.naturalWidth,top*image.naturalHeight,sw,sh,0,0,preview.width,preview.height);
      return {context,w:preview.width,h:preview.height};
    };
    const paintDetections=()=>{
      const {context,w,h}=cropReference();
      context.lineWidth=2;context.font='bold 14px system-ui';context.textAlign='left';
      for(const b of detections){
        const x=b.left*w,y=b.top*h,width=(b.right-b.left)*w,height=(b.bottom-b.top)*h;
        context.strokeStyle='#087daf';context.strokeRect(x,y,width,height);
        context.fillStyle='#063e56';context.fillRect(x,y,Math.max(28,String(b.number).length*12),20);
        context.fillStyle='#fff';context.fillText(String(b.number),x+4,y+15);
      }
    };
    const renderDetections=()=>{
      checkedDetections.clear();el('detection-list').replaceChildren();
      el('detection-status').textContent='';
      el('detection-panel').hidden=!detections.length;
      if(!detections.length)return;
      paintDetections();
      for(const box of detections){
        const face=referenceFace(),p=facadeDetection(box,model.envelope,face);
        const label=document.createElement('label'), check=document.createElement('input'), item=document.createElement('p');
        check.type='checkbox';check.checked=false;
        check.addEventListener('change',()=>{if(check.checked)checkedDetections.add(box.number);else checkedDetections.delete(box.number);});
        label.append(check,document.createTextNode(' '+box.number+' · '+p.span+' × '+p.height+' mm; '+(sideFace(face)?'Y ':'X ')+p.along+', Z '+p.z));
        item.append(label);el('detection-list').append(item);
      }
    };
    el('detect-openings').addEventListener('click',()=>{
      armPlacement(false);traceMode=null;traceFirst=null;clearDetection();
      try{
        const {context,w,h}=cropReference();
        detections=detectOpenings(context.getImageData(0,0,w,h).data,w,h)
          .filter(b=>{try{facadeDetection(b,model.envelope,referenceFace());return true;}catch{return false;}});
        el('detection-label').value=referenceLabel;
        renderDetections();
        traceStatus(detections.length?detections.length+' geometrische voorstellen gevonden. Controleer ze op de afbeelding.':'Geen gesloten rechthoekige openingen gevonden. Markeer handmatig.');
      }catch(err){clearDetection();traceStatus(err.message||'Herkenning niet mogelijk.');}
    });
    el('detection-apply').addEventListener('click',()=>{
      armPlacement(false);
      try{
        if(!calibration||calibratedFace!==referenceFace())throw Error('Kalibreer eerst de gekozen gevel opnieuw.');
        const boxes=detections.filter(b=>checkedDetections.has(b.number));
        model=addDetectedPositions(model,boxes,Number(el('detection-element').value),el('detection-depth').valueAsNumber,
          el('detection-prefix').value.trim(),el('detection-label').value.trim(),modelElements,referenceFace());
        detections=detections.filter(b=>!checkedDetections.has(b.number));
        choose(null);renderDetections();
        notice(boxes.length+' beeldvoorstellen toegevoegd aan concept. Controleer de maten vóór opslag.');
        traceStatus(detections.length?detections.length+' voorstellen nog te beoordelen.':'Alle aangevinkte voorstellen zijn aan het concept toegevoegd.');
      }catch(err){el('detection-status').textContent=err.message||'Geen voorstellen toegevoegd.';}
    });
    el('trace-calibrate').addEventListener('click',attempt(()=>{
      if(!model.envelope||el('reference-image').hidden||!el('reference-image').complete||!el('reference-image').naturalWidth)throw Error('Vul de gebouwmaten in en kies een geladen afbeelding.');
      if(!validFace(referenceFace()))throw Error('Kies eerst een gevel.');
      resetCalibration();traceMode='calibrate';traceStatus('Klik linksboven op de gekozen gevel.');
    }));
    el('trace-opening').addEventListener('click',attempt(()=>{
      if(!calibration||calibratedFace!==referenceFace()||!model.envelope)throw Error('Kalibreer eerst de gekozen gevel.');
      if(!modelElements.has(Number(el('element').value)))throw Error('Selecteer eerst één bouwdeel.');
      const face=referenceFace(),thickness=el('detection-depth').valueAsNumber;
      if(!validFace(face)||!mm(thickness,true)||thickness>(sideFace(face)?model.envelope.width:model.envelope.depth))throw Error('Vul eerst de gecontroleerde bouwdeeldikte in.');
      traceMode='opening';traceFirst=null;traceStatus('Klik linksboven op de opening.');
    }));
    el('reference-image').addEventListener('click',event=>{
      if(!traceMode)return;
      const r=el('reference-image').getBoundingClientRect();
      if(!r.width||!r.height)return;
      const point=[(event.clientX-r.left)/r.width,(event.clientY-r.top)/r.height];
      if(point.some(v=>!Number.isFinite(v)||v<0||v>1))return;
      if(traceMode==='envelope'){
        const capture=dimensionCapture;
        if(!capture)return;
        const {points,image_width_px:w,image_height_px:h}=capture;
        points.push(Math.round(point[0]*w),Math.round(point[1]*h));
        const status=el('envelope-view-status');
        if(points.length<8){status.textContent={2:'Klik op het tweede uiteinde van de maatlijn.',4:'Klik linksboven op de volledige gevel.',6:'Klik rechtsonder op de volledige gevel.'}[points.length];return;}
        try{
          const derived=envelopeView({...capture,reference:points.slice(0,4),bounds:points.slice(4,8)});
          envelopeViews[sideFace(capture.face)?'depth':'width']=derived.evidence;
          showProposal();status.textContent='Gevelmaat bepaald. Controleer het voorstel.';
        }catch(e){status.textContent=e.message;}finally{traceMode=null;dimensionCapture=null;}
        return;
      }
      if(!traceFirst){traceFirst=point;traceStatus('Klik rechtsonder.');return;}
      try{
        if(traceMode==='calibrate'){
          if(point[0]<=traceFirst[0]||point[1]<=traceFirst[1])throw Error('Kalibratie moet van linksboven naar rechtsonder lopen.');
          calibration=[...traceFirst,...point];calibratedFace=referenceFace();traceStatus('Kalibratie ingesteld. Herken openingen of markeer handmatig.');
        }else{
          const face=referenceFace(),env=model.envelope;
          if(calibratedFace!==face)throw Error('Kalibreer eerst de gekozen gevel opnieuw.');
          const coords=facadeGeometry(facadeProjection(calibration,traceFirst,point,env,face),env,face,el('detection-depth').valueAsNumber);
          for(const [key,value] of Object.entries(coords))root.querySelector('[data-geometry="'+key+'"]').value=value;
          placementSource='drawing_trace';sourceFace=face;el('source-label').value=referenceLabel;
          measure=null;el('measure').value='';el('measure-status').textContent='';
          traceStatus('Conceptpositie bepaald. Controleer alle maten en pas de positie bewust toe.');
        }
      }catch(e){traceStatus(e.message);}finally{traceMode=null;traceFirst=null;}
    });
    el('model-save')?.addEventListener('submit',e=>{try{el('model-json').value=JSON.stringify(normalize(model,modelElements));}catch(err){e.preventDefault();notice(err.message);}});
  }
  refresh();
})();
