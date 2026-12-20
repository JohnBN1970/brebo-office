const assert=require('node:assert/strict');
const {normalize,applyPosition,measurement,projection,corners,edges,traceOpening,placeInView,measureProposal,detectOpenings,detectedGeometry,addDetectedPositions,facadeProjection,facadeGeometry,facadeDetection,envelopeView,envelopeProposal,visibleInView,normalizePanes,paneGeometry,glassContext}=require('../resources/office-building-model.js');
const elements=new Map([[7,{revision:2}]]);
const p={position:'K01-01',element_id:7,element_revision:2,x:0,y:0,z:500,width:1200,depth:80,height:1300,measure:null,placement_source:'manual',source_label:''};
const model={unit:'mm',envelope:{width:10000,depth:5000,height:3000},positions:[p]};
assert.deepEqual(normalize(model,elements),model);
const frontEvidence={face:'front',source_label:'front.png',image_width_px:320,image_height_px:240,reference_axis:'horizontal',reference_mm:2000,reference:[20,15,80,15],bounds:[10,30,310,120]};
const sideEvidence={face:'right',source_label:'right.png',image_width_px:320,image_height_px:240,reference_axis:'vertical',reference_mm:2000,reference:[10,40,10,120],bounds:[20,40,220,160]};
assert.equal(envelopeView(frontEvidence).span,10000);
assert.equal(envelopeView(sideEvidence).span,5000);
const proposal=envelopeProposal(frontEvidence,sideEvidence);
assert.deepEqual(proposal.envelope,model.envelope);
assert.deepEqual(normalize({...model,envelope_source:proposal.source},elements),{...model,envelope_source:proposal.source});
assert.deepEqual(envelopeProposal({...frontEvidence,face:'back'},{...sideEvidence,face:'left'}).envelope,model.envelope);
for(const bad of [{reference:[20,15,80,23]},{reference:[20,15,25,15]},{bounds:[310,30,10,120]},{bounds:[10,30,321,120]},{reference_mm:0},{image_width_px:1000000},{source_label:''},{reference_axis:'diagonal'},{bounds:[10,30,310,121.5]},{reference_mm:10000000}])assert.throws(()=>envelopeView({...frontEvidence,...bad}));
assert.throws(()=>envelopeProposal(frontEvidence,{...sideEvidence,face:'front'}));
assert.throws(()=>envelopeProposal(frontEvidence,{...sideEvidence,bounds:[20,40,220,170]}));
assert.equal(envelopeProposal(frontEvidence,{...sideEvidence,bounds:[20,40,220,162]}).envelope.height,3025);
assert.throws(()=>normalize({...model,envelope:{...model.envelope,width:10001},envelope_source:proposal.source},elements));
assert.throws(()=>normalize({...model,envelope_source:null},elements));
assert.deepEqual(normalize({unit:'mm',envelope:proposal.envelope,positions:[],envelope_source:proposal.source},elements).envelope,model.envelope);

for (const bad of [{element_id:0,element_revision:undefined},{element_id:8,element_revision:undefined},{element_id:8},{element_revision:undefined},{element_revision:1},{height:3000},{x:-1},{width:0},{y:.5}])assert.throws(()=>normalize({...model,positions:[{...p,...bad}]},elements));
assert.throws(()=>normalize({...model,positions:[p,{...p,position:'k01-01'}]},elements));
const m=['width','height'].map(k=>({key:'opening.'+k+'.middle',provenance:'measured',method:'manual_tape',value:{value:1234.5,unit:'mm'},confidence:.8,uncertaintyMm:3}));
assert.deepEqual(measurement(m),m);assert.throws(()=>measurement([m[0]]));
assert.equal(edges.length,12);assert.equal(corners(p).length,8);
assert.deepEqual(projection([0,0,0],[0,0,0],0,0,2,100,100),[50,50]);
assert.deepEqual(projection([10,0,10],[0,0,0],0,0,2,100,100),[70,30]);
assert.deepEqual(traceOpening([0,0,1,1],[.1,.2],[.3,.4],{width:10000,height:3000}),{x:1000,y:0,z:1800,width:2000,height:600});
assert.throws(()=>traceOpening([0,0,1,1],[.4,.2],[.3,.4],{width:10000,height:3000}));
// Two instances of the same element can be repaired separately after a revision bump.
const stale={...model,positions:[{...p,element_revision:1},{...p,position:'K01-02',x:2000,element_revision:1}]};
const repairedOne=applyPosition(stale,p,'K01-01',elements);
assert.equal(repairedOne.positions[0].element_revision,2);
assert.equal(repairedOne.positions[1].element_revision,1);
assert.throws(()=>normalize(repairedOne,elements)); // cannot yet save/export
assert.throws(()=>applyPosition(repairedOne,{...p,position:'k01-02'},'K01-01',elements));
assert.throws(()=>applyPosition(repairedOne,{...p,element_id:0,element_revision:undefined},'K01-01',elements));
const repairedBoth=applyPosition(repairedOne,{...p,position:'K01-02',x:2000},'K01-02',elements);
assert.deepEqual(normalize(repairedBoth,elements),repairedBoth);
assert.equal(stale.positions[0].element_revision,1); // no mutation
assert.throws(()=>normalize(model,new Map([[7,{revision:undefined}]])));
// Graphic placement uses the same fixed-view projection at every zoom.
const env=model.envelope, center=[env.width/2,env.depth/2,env.height/2], w=960,h=600;
const measured={...p,x:2500,y:1500,z:1000,measure:m,source_label:'Meetstaat 1'};
const views={front:[0,0,'y'],back:[Math.PI,0,'y'],right:[-Math.PI/2,0,'x'],left:[Math.PI/2,0,'x'],side:[Math.PI/2,0,'x'],top:[0,Math.PI/2,'z']};
for(const [view,[yaw,pitch,hidden]] of Object.entries(views)){
  for(const s of [.025,.05,.1]){
    const target={...measured,x:3100,y:2200,z:900,[hidden]:measured[hidden]};
    const point=projection([target.x+target.width/2,target.y+target.depth/2,target.z+target.height/2],center,yaw,pitch,s,w,h);
    const source={...measured};
    for(const axis of ['x','y','z'])if(axis!==hidden)source[axis]=NaN;
    const placed=placeInView(source,env,view,point,s,w,h);
    assert.deepEqual(placed,target);
    assert.equal(placed.measure,m);
    assert.deepEqual(normalize({...model,positions:[placed]},elements).positions[0],target);
  }
}
assert.throws(()=>placeInView(measured,env,'iso',[480,300],.05,w,h));
assert.throws(()=>placeInView(measured,env,'free',[480,300],.05,w,h));
assert.throws(()=>placeInView({...measured,y:NaN},env,'front',[480,300],.05,w,h));
assert.throws(()=>placeInView(measured,env,'front',[0,0],.05,w,h));
assert.throws(()=>placeInView({...measured,y:env.depth},env,'front',[480,300],.05,w,h));
assert.throws(()=>placeInView(measured,env,'front',[480,300],0,w,h));
assert.throws(()=>placeInView(measured,env,'front',[Infinity,300],.05,w,h));
assert.deepEqual(placeInView(measured,env,'front',projection([measured.width/2,0,measured.height/2],center,0,0,.05,w,h),.05,w,h),{...measured,x:0,z:0});
assert.equal(measured.x,2500);
// Exterior views use contact with the actual outer plane, not a projected
// silhouette of every position nor potentially stale source metadata.
const exteriorPositions=[
  {...p,position:'FRONT',x:2000,y:0,z:500},
  {...p,position:'BACK',x:3000,y:env.depth-p.depth,z:500},
  {...p,position:'LEFT',x:0,y:2000,z:500},
  {...p,position:'RIGHT',x:env.width-p.width,y:2000,z:500},
  {...p,position:'ROOF',x:2000,y:2000,z:env.height-p.height},
  {...p,position:'INSIDE',x:2000,y:2000,z:500,source_face:'front',source_label:'Oude bron'},
];
for(const [view,code] of Object.entries({front:'FRONT',back:'BACK',left:'LEFT',right:'RIGHT',top:'ROOF',side:'LEFT'}))
  assert.deepEqual(exteriorPositions.filter(q=>visibleInView(q,env,view)).map(q=>q.position),[code]);
assert.equal(exteriorPositions.filter(q=>visibleInView(q,env,'iso')).length,6);
assert.equal(exteriorPositions.filter(q=>visibleInView(q,env,'free')).length,6);
assert.equal(visibleInView({...p,x:0,y:0},env,'front'),true);
assert.equal(visibleInView({...p,x:0,y:0},env,'left'),true);
const facadeParent=exteriorPositions[0];
const glassPanes=[
  {code:'GL-A',parent:'FRONT',face:'front',u:80,v:100,width:450,height:1000},
  {code:'GL-B',parent:'FRONT',face:'front',u:600,v:100,width:450,height:1000}
];
const glassModel={...model,positions:[facadeParent],glass_panes:glassPanes};
assert.deepEqual(normalize(glassModel,elements),glassModel);
assert.deepEqual(paneGeometry(glassPanes[0],facadeParent,env),{x:2080,y:0,z:600,width:450,depth:0,height:1000});
const sidePane={...glassPanes[0],u:10,v:100,width:40,height:1000};
for(const [face,parent,expected] of [
  ['back',exteriorPositions[1],{x:4150,y:5000,z:600,width:40,depth:0,height:1000}],
  ['left',exteriorPositions[2],{x:0,y:2030,z:600,width:0,depth:40,height:1000}],
  ['right',exteriorPositions[3],{x:10000,y:2010,z:600,width:0,depth:40,height:1000}]
])assert.deepEqual(paneGeometry({...sidePane,face,parent:parent.position},parent,env),expected);
for(const bad of [{code:'gl-a'},{code:'FRONT'},{u:300},{v:500},{width:0},{u:-1},{parent:'MISSING'},{face:'back'}])
  assert.throws(()=>normalize({...glassModel,glass_panes:[glassPanes[0],{...glassPanes[1],...bad}]},elements));
assert.throws(()=>applyPosition(glassModel,{...facadeParent,position:'RENAMED'},'FRONT',elements));
assert.throws(()=>applyPosition(glassModel,{...facadeParent,y:200},'FRONT',elements));
assert.throws(()=>applyPosition(glassModel,{...facadeParent,width:700},'FRONT',elements));
assert.deepEqual(applyPosition(glassModel,{...facadeParent,x:3000},'FRONT',elements).glass_panes,glassPanes);
const glassContextFixture=glassContext(glassModel,elements,5,8,'GL-A');
assert.deepEqual(glassContextFixture.pane,glassPanes[0]);
assert.equal(glassContextFixture.model_revision,8);assert.equal(glassContextFixture.building_id,5);
assert.equal(glassContextFixture.measurement_verified,false);assert.equal(glassContextFixture.engineering_status,'requires_expert_review');
assert.equal(glassContextFixture.status,'concept_geometry_only');
assert.throws(()=>glassContext(glassModel,elements,5,0,'GL-A'));
assert.throws(()=>glassContext(glassModel,elements,5,8,'MISSING'));


const apiObservations=m.map(({uncertaintyMm,...obs})=>({...obs,uncertainty_mm:uncertaintyMm}));
assert.deepEqual(measureProposal({observations:apiObservations}),m);
assert.deepEqual(measureProposal(m),m);
assert.throws(()=>measureProposal({observations:[{...m[0],uncertainty_mm:100},m[1]]}));
assert.throws(()=>measureProposal([m[0],{...m[1],method:'ios_arkit_lidar_automatic_scan'}]));
assert.throws(()=>measureProposal([m[0],{...m[1],provenance:'detected'}]));
assert.throws(()=>measureProposal([m[0],{...m[1],uncertaintyMm:NaN}]));
assert.throws(()=>measureProposal(null));
assert.throws(()=>measureProposal({observations:[m[0]]}));
const iw=320,ih=240;
const picture=(background=255,ink=25,includeIncomplete=false)=>{
  const image=new Uint8ClampedArray(iw*ih*4);
  for(let i=0;i<image.length;i+=4){image[i]=image[i+1]=image[i+2]=background;image[i+3]=255;}
  const paint=(x1,y1,x2,y2)=>{for(let y=y1;y<=y2;y++)for(let x=x1;x<=x2;x++){const i=4*(y*iw+x);image[i]=image[i+1]=image[i+2]=ink;}};
  for(const [x,y,r,b] of [[36,44,90,115],[154,45,218,112],[55,145,116,204]]){
    paint(x,y,r,y+2);paint(x,b-2,r,b);paint(x,y,x+2,b);paint(r-2,y,r,b);
  }
  // An isolated edge and a three-sided contour must not become an opening.
  if(includeIncomplete){paint(240,150,300,152);paint(240,150,242,207);paint(298,150,300,207);}
  return image;
};
const recognized=detectOpenings(picture(255,25,true),iw,ih);
assert.equal(recognized.length,3);
assert.deepEqual(recognized.map(b=>b.number),[1,2,3]);
assert.equal(detectOpenings(picture(35,215,true),iw,ih).length,3);
// Review regression: average side support must not join stacked openings.
const stacked=(gap,background,ink,muntin=false)=>{
  const image=new Uint8ClampedArray(iw*ih*4);
  for(let i=0;i<image.length;i+=4){image[i]=image[i+1]=image[i+2]=background;image[i+3]=255;}
  const paint=(x1,y1,x2,y2)=>{for(let y=y1;y<=y2;y++)for(let x=x1;x<=x2;x++){const i=4*(y*iw+x);image[i]=image[i+1]=image[i+2]=ink;}};
  const frame=(top,bottom)=>{paint(36,top,90,top+2);paint(36,bottom-2,90,bottom);paint(36,top,38,bottom);paint(88,top,90,bottom);};
  if(muntin){frame(30,190);paint(36,109,90,111);}
  else{frame(30,100);frame(100+gap,170+gap);}
  return image;
};
for(const [background,ink] of [[255,25],[35,215]]){
  for(const gap of [2,3,4,5,6,8,12,20]){
    const proposals=detectOpenings(stacked(gap,background,ink),iw,ih);
    assert.equal(proposals.length,2,`stacked frames, gap ${gap}`);
    assert.ok(proposals[0].bottom<=proposals[1].top,'separate outlines');
    assert.ok(Math.abs(proposals[0].top*ih-30)<=1&&Math.abs(proposals[0].bottom*ih-100)<=1);
    assert.ok(Math.abs(proposals[1].top*ih-(100+gap))<=1&&Math.abs(proposals[1].bottom*ih-(170+gap))<=1);
  }
  const divided=detectOpenings(stacked(0,background,ink,true),iw,ih);
  assert.equal(divided.length,1,'continuous frame divided by a muntin');
  assert.ok(Math.abs(divided[0].top*ih-30)<=1&&Math.abs(divided[0].bottom*ih-190)<=1);
}
// Photo-like filled contrasts against a gently varying facade (synthetic).
const facade=new Uint8ClampedArray(iw*ih*4);
for(let y=0;y<ih;y++)for(let x=0;x<iw;x++){
  const i=4*(y*iw+x), inside=(x>=40&&x<=100&&y>=35&&y<=110)||(x>=180&&x<=250&&y>=130&&y<=210);
  const value=(inside?65:195)+Math.round((x+y)/40)+(x%3-y%3);
  facade[i]=value;facade[i+1]=value+3;facade[i+2]=value+6;facade[i+3]=255;
}
assert.equal(detectOpenings(facade,iw,ih).length,2);
assert.deepEqual(detectOpenings(new Uint8ClampedArray(iw*ih*4).fill(255),iw,ih),[]);
assert.throws(()=>detectOpenings(new Uint8ClampedArray(16),iw,ih));
assert.throws(()=>detectOpenings(new Uint8ClampedArray(16),901,901));
const geo=detectedGeometry(recognized[0],env);
assert.ok(Math.abs(geo.x-1125)<=63);
assert.ok(Math.abs(geo.width-1688)<=94);
const proposed=addDetectedPositions(model,recognized,7,150,'K01-AUTO','Fictieve gevel',elements);
assert.equal(proposed.positions.length,4);
assert.equal(proposed.positions[1].position,'K01-AUTO-001');
assert.equal(proposed.positions[1].placement_source,'image_proposal');
assert.equal(proposed.positions[1].source_label,'Fictieve gevel');
assert.equal(proposed.positions[1].measure,null);
assert.equal(proposed.positions[1].depth,150);
assert.deepEqual(proposed.positions[0],p);
assert.equal(model.positions.length,1);
assert.deepEqual(normalize(proposed,elements),proposed);
assert.throws(()=>addDetectedPositions(proposed,recognized,7,150,'ANDER','Fictieve gevel',elements));
assert.throws(()=>addDetectedPositions(model,[recognized[0],recognized[0]],7,150,'K01-AUTO','Fictieve gevel',elements));
assert.throws(()=>addDetectedPositions(model,recognized,7,0,'K01-AUTO','Fictieve gevel',elements));
assert.throws(()=>addDetectedPositions(model,recognized,7,150,'K01-AUTO','',elements));
assert.throws(()=>addDetectedPositions(model,recognized,77,150,'K01-AUTO','Fictieve gevel',elements));
// One non-square building with all four outside views, including mirrored
// back/left image axes. Each facade sees the same relative image rectangle.
const facadeBox={number:1,left:.1,top:.2,right:.3,bottom:.4};
const empty={...model,positions:[]};
const expectedFaces={
  front:{x:1000,y:0,z:1800,width:2000,depth:150,height:600},
  right:{x:9850,y:500,z:1800,width:150,depth:1000,height:600},
  back:{x:7000,y:4850,z:1800,width:2000,depth:150,height:600},
  left:{x:0,y:3500,z:1800,width:150,depth:1000,height:600},
};
let combined=empty;
for(const [face,expected] of Object.entries(expectedFaces)){
  assert.deepEqual(facadeGeometry(facadeDetection(facadeBox,env,face),env,face,150),expected);
  assert.deepEqual(facadeGeometry(facadeProjection([.1,.1,.9,.9],[.18,.26],[.34,.42],env,face),env,face,150),expected);
  const before=combined;
  combined=addDetectedPositions(combined,[facadeBox],7,150,'K-'+face,'Fictieve '+face,elements,face);
  const added=combined.positions.at(-1);
  assert.equal(added.source_face,face);
  assert.deepEqual(Object.fromEntries(Object.keys(expected).map(k=>[k,added[k]])),expected);
  assert.deepEqual(combined.positions.slice(0,-1),before.positions);
  assert.throws(()=>addDetectedPositions(combined,[facadeBox],7,250,'ANDER-'+face,'Zelfde '+face,elements,face));
}
assert.equal(combined.positions.length,4);
assert.deepEqual(normalize(combined,elements),combined);
assert.throws(()=>addDetectedPositions(empty,[facadeBox],7,150,'INVALID','Bron',elements,'constructor'));
assert.throws(()=>addDetectedPositions(empty,[facadeBox],7,5001,'TE-DIK','Bron',elements,'back'));
assert.throws(()=>addDetectedPositions(empty,[facadeBox],7,10001,'TE-DIK','Bron',elements,'left'));
assert.throws(()=>normalize({...combined,positions:[{...combined.positions[0],source_face:'top'}]},elements));
assert.throws(()=>normalize({...combined,positions:[{...combined.positions[0],source_face:null}]},elements));
assert.throws(()=>normalize({...combined,positions:[{...combined.positions[0],placement_source:'manual',source_label:''}]},elements));
// Existing front snapshot without the optional source-face field remains
// round-trippable and must still block a repeated geometric front proposal.
const {source_face:legacyFace,...legacy}=combined.positions[0];
assert.deepEqual(normalize({...empty,positions:[legacy]},elements).positions[0],legacy);
assert.throws(()=>addDetectedPositions({...empty,positions:[legacy]},[facadeBox],7,150,'OLD','Bron',elements,'front'));
// Exercise the real event handlers with a minimal DOM/canvas fixture.
// Browser visual acceptance is separate; this detects event ordering and
// accidental persistence when a user rotates, cancels or changes inputs.
const vm=require('node:vm'), fs=require('node:fs');
const source=fs.readFileSync(require.resolve('../resources/office-building-model.js'),'utf8');
const node=()=>{
  const listeners={}, attrs={};
  return {value:'',children:[],dataset:{},disabled:false,textContent:'',attrs,
    addEventListener:(event,fn)=>{(listeners[event]??=[]).push(fn);},
    dispatch(event,data={}){return Promise.all((listeners[event]??[]).map(fn=>fn(data)));},
    setAttribute:(name,value)=>{attrs[name]=value;},hasAttribute:name=>Object.hasOwn(attrs,name),removeAttribute:name=>{delete attrs[name];},
    get valueAsNumber(){return this.value===''?NaN:Number(this.value);},
    append(...children){this.children.push(...children);},
    replaceChildren(){this.children=[];}};
};
async function interactionTest(manage,surface=false,glass=false){
  const names=['model-canvas','model-notice','position-list','save-button','position','element','source-label','measure','measure-status','envelope-apply','position-apply','position-new','place-graphic','measure-apply','measure-clear','measure-file','model-export','model-import','reference-file','reference-image','reference-face','trace-status','trace-calibrate','trace-opening','model-save','model-json','detect-openings','detection-panel','detection-preview','detection-list','detection-element','detection-prefix','detection-depth','detection-label','detection-apply','detection-status','envelope-source-summary','envelope-view-status','envelope-proposal-status','envelope-reference-axis','envelope-reference-mm','envelope-capture','envelope-proposal-apply','envelope-proposal-clear','view-status','pane-list','pane-parent','pane-code','pane-face','pane-apply','pane-context-json'];
  const fields=Object.fromEntries(names.map(k=>[k,node()]));
  const geometryFields=Object.fromEntries(['x','y','z','width','depth','height'].map(k=>[k,node()]));
  const envelopeFields=Object.fromEntries(['width','depth','height'].map(k=>[k,node()]));
  const paneInput=Object.fromEntries(['u','v','width','height'].map(k=>[k,node()]));
  const buttons=Object.fromEntries(['iso','front','right','back','left','side','top'].map(k=>[k,Object.assign(node(),{dataset:{view:k}})]));
  const canvas=fields['model-canvas'],drawCalls=[];
  const context=Object.fromEntries(['clearRect','fillText','fillRect','strokeRect','beginPath','moveTo','lineTo','stroke'].map(k=>[k,(...args)=>{if(k==='clearRect')drawCalls.length=0;drawCalls.push([k,...args]);}]));
  Object.assign(canvas,{width:960,height:600,setPointerCapture(){},getBoundingClientRect:()=>({left:10,top:20,width:480,height:300}),getContext:()=>context});
  Object.assign(fields['reference-image'],{hidden:false,complete:true,naturalWidth:iw,naturalHeight:ih,getBoundingClientRect:()=>({left:0,top:0,width:iw,height:ih})});
  Object.assign(fields['detection-preview'],{width:iw,height:ih,getContext:()=>({...Object.fromEntries(['drawImage','strokeRect','fillRect','fillText'].map(k=>[k,()=>{}])),getImageData:()=>({data:picture()})})});
  const root={dataset:{model:JSON.stringify(glass?glassModel:{...model,positions:surface?exteriorPositions:[measured]}),building:'5',revision:'8',elements:JSON.stringify([{id:7,revision:2,code:'K01'}]),manage:manage?'1':'0'},
    querySelector(selector){
      const field=selector.match(/^\[data-(geometry|envelope|pane-field)="([^"]+)"\]$/);
      if(field)return (field[1]==='geometry'?geometryFields:field[1]==='envelope'?envelopeFields:paneInput)[field[2]];
      const name=selector.slice(6,-1);
      if(!manage&&['place-graphic','save-button'].includes(name))return null;
      return fields[name]??null;
    },
    querySelectorAll(selector){
      if(selector==='[data-view]')return Object.values(buttons);
      if(selector==='[data-zoom]')return [];
      if(selector==='[data-position],[data-source-label],[data-geometry]')return [fields.position,fields['source-label'],...Object.values(geometryFields)];
      return [];
    }};
  fields['reference-face'].value='front';
  class LocalReader{readAsDataURL(){this.result='data:image/png;base64,fixture';this.onload();}}
  vm.runInNewContext(source,{document:{querySelector:()=>root,createElement:node,createTextNode:text=>text},getComputedStyle:()=>({color:'#fff',getPropertyValue:()=> '#e7e7e7'}),TextEncoder,FileReader:LocalReader});
  if(glass){
    const labels=()=>drawCalls.filter(c=>c[0]==='fillText').map(c=>c[1]);
    assert.deepEqual(labels(),['FRONT','GL-A','GL-B']);
    await buttons.front.dispatch('click');assert.deepEqual(labels(),['FRONT','GL-A','GL-B']);
    await buttons.back.dispatch('click');assert.deepEqual(labels(),[]);
    assert.equal(fields['pane-list'].children.length,2);
    if(!manage){assert.equal(fields['pane-list'].children[0].children.length,2);return;}
    const pick=()=>fields['pane-list'].children[0].children[0];
    const transfer=()=>fields['pane-list'].children[0].children.at(-1);
    await transfer().dispatch('click');
    assert.deepEqual(JSON.parse(fields['pane-context-json'].value),glassContextFixture);
    await pick().dispatch('click');
    assert.equal(fields['pane-code'].value,'GL-A');
    assert.equal(paneInput.width.value,450);
    paneInput.width.value=700;await fields['pane-apply'].dispatch('click');
    assert.match(fields['model-notice'].textContent,/overlappen/);
    paneInput.width.value=400;await fields['pane-apply'].dispatch('click');
    assert.match(fields['model-notice'].textContent,/concept bijgewerkt/);
    await transfer().dispatch('click');
    assert.match(fields['model-notice'].textContent,/Bewaar eerst/);
    assert.equal(fields['pane-context-json'].value,'');
    await fields['position-list'].children[0].children.at(-1).dispatch('click');
    assert.match(fields['model-notice'].textContent,/Verwijder eerst/);
    let stopped=false;await fields['model-save'].dispatch('submit',{preventDefault(){stopped=true;}});
    const snapshot=JSON.parse(fields['model-json'].value);
    assert.equal(stopped,false);assert.deepEqual(snapshot.positions,glassModel.positions);
    assert.equal(snapshot.glass_panes[0].width,400);assert.equal(snapshot.glass_panes.length,2);
    return;
  }
  if(surface){
    const labels=()=>drawCalls.filter(c=>c[0]==='fillText').map(c=>c[1]);
    assert.deepEqual(labels(),exteriorPositions.map(p=>p.position));
    assert.equal(drawCalls.filter(c=>c[0]==='fillRect').length,0);
    for(const [view,code] of Object.entries({front:'FRONT',back:'BACK',right:'RIGHT',left:'LEFT',top:'ROOF'})){
      await buttons[view].dispatch('click');
      assert.deepEqual(labels(),[code]);
      assert.equal(drawCalls.filter(c=>c[0]==='fillRect').length,1);
      assert.equal(drawCalls.filter(c=>c[0]==='strokeRect').length,2);
      assert.equal(drawCalls.filter(c=>c[0]==='lineTo').length,0);
      assert.equal(buttons[view].attrs['aria-pressed'],'true');
      assert.match(fields['view-status'].textContent,/1 van 6 posities/);
      assert.equal(fields['position-list'].children.length,6);
    }
    await canvas.dispatch('pointerdown',{isPrimary:true,button:0,pointerId:1,clientX:150,clientY:160});
    await canvas.dispatch('pointermove',{pointerId:1,clientX:200,clientY:190});
    await canvas.dispatch('pointerup',{pointerId:1,clientX:200,clientY:190});
    assert.deepEqual(labels(),exteriorPositions.map(p=>p.position));
    assert.equal(drawCalls.filter(c=>c[0]==='fillRect').length,0);
    assert.equal(fields['view-status'].textContent,'');
    await buttons.front.dispatch('click');
    await fields['position-list'].children[5].children[0].dispatch('click'); // selecting interior is not an x-ray override
    assert.deepEqual(labels(),['FRONT']);
    await buttons.iso.dispatch('click');
    assert.deepEqual(labels(),exteriorPositions.map(p=>p.position));
    assert.equal(fields['position-list'].children.length,6);
    return;
  }
  const original=fields['position-list'].children[0].children[1];
  assert.match(original,/XYZ 2500 \/ 1500 \/ 1000/);
  const event=(x,y)=>({isPrimary:true,button:0,pointerId:1,clientX:x,clientY:y});
  await buttons.front.dispatch('click');
  await canvas.dispatch('pointerdown',event(150,160));
  await canvas.dispatch('pointerup',event(150,160));
  assert.equal(fields['position-list'].children[0].children[1],original);
  if(!manage)return;
  await fields['position-list'].children[0].children[0].dispatch('click');
  await fields['place-graphic'].dispatch('click');
  assert.equal(fields['place-graphic'].attrs['aria-pressed'],'true');
  await canvas.dispatch('pointerdown',event(150,160));
  await canvas.dispatch('pointermove',event(200,190));
  await canvas.dispatch('pointerup',event(200,190));
  assert.equal(fields['place-graphic'].attrs['aria-pressed'],'false');
  assert.equal(fields['position-list'].children[0].children[1],original);
  const scale=Math.min(w,h)*.78/Math.hypot(env.width,env.depth,env.height), desired={...measured,x:3100,z:900};
  const screen=projection([desired.x+desired.width/2,desired.y+desired.depth/2,desired.z+desired.height/2],center,0,0,scale,w,h);
  const click=event(10+screen[0]/2,20+screen[1]/2);
  await fields['place-graphic'].dispatch('click');
  await canvas.dispatch('pointerdown',click);
  await canvas.dispatch('pointerup',click);
  assert.match(fields['position-list'].children[0].children[1],/XYZ 3100 \/ 1500 \/ 900 · Measure-concept/);
  assert.match(fields['model-notice'].textContent,/achter het gekozen buitenvlak/);
  let prevented=false;
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  assert.equal(prevented,false);
  assert.deepEqual(JSON.parse(fields['model-json'].value).positions[0],desired);
  // Loading a file does not apply its proposed sizes to the selected position.
  const newObs=m.map(v=>({...v,value:{...v.value,value:1400}}));
  fields['measure-file'].files=[{size:100,text:async()=>JSON.stringify({observations:newObs})}];
  await fields['measure-file'].dispatch('change');
  assert.deepEqual(JSON.parse(fields.measure.value),newObs);
  assert.equal(geometryFields.width.value,measured.width);
  await fields['measure-apply'].dispatch('click');
  assert.equal(geometryFields.width.value,1400);
  assert.equal(geometryFields.height.value,1400);
  // No position is added by recognition alone; only checked and explicitly
  // linked proposals become new concept positions.
  await fields['trace-calibrate'].dispatch('click');
  await fields['reference-image'].dispatch('click',{clientX:0,clientY:0});
  await fields['reference-image'].dispatch('click',{clientX:iw,clientY:ih});
  await fields['detect-openings'].dispatch('click');
  assert.equal(fields['detection-list'].children.length,3);
  assert.equal(fields['position-list'].children.length,1);
  fields['detection-element'].value='7';
  fields['detection-prefix'].value='AUTO';
  fields['detection-depth'].value='150';
  fields['detection-label'].value='Fictieve bron';
  await fields['detection-apply'].dispatch('click');
  assert.equal(fields['position-list'].children.length,1);
  const first=fields['detection-list'].children[0].children[0].children[0];
  first.checked=true;await first.dispatch('change');
  await fields['detection-apply'].dispatch('click');
  assert.equal(fields['position-list'].children.length,2);
  assert.equal(fields['detection-list'].children.length,2);
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  const snapshot=JSON.parse(fields['model-json'].value).positions;
  assert.deepEqual(snapshot[0],desired);
  assert.equal(snapshot[1].position,'AUTO-001');
  assert.equal(snapshot[1].placement_source,'image_proposal');
  assert.equal(snapshot[1].source_face,'front');
  assert.equal(snapshot[1].measure,null);
  // Change to the right wall: pending front detections cannot be added
  // on the other wall without a fresh calibration.
  fields['reference-face'].value='right';
  await fields['reference-face'].dispatch('change');
  assert.equal(fields['detection-panel'].hidden,true);
  await fields['detect-openings'].dispatch('click');
  assert.equal(fields['detection-panel'].hidden,true);
  assert.equal(fields['position-list'].children.length,2);
  fields['reference-file'].files=[{name:'right.png',type:'image/png',size:100}];
  await fields['reference-file'].dispatch('change');
  await fields['trace-calibrate'].dispatch('click');
  await fields['reference-image'].dispatch('click',{clientX:0,clientY:0});
  await fields['reference-image'].dispatch('click',{clientX:iw,clientY:ih});
  await fields['detect-openings'].dispatch('click');
  assert.equal(fields['detection-list'].children.length,3);
  const rightFirst=fields['detection-list'].children[0].children[0];
  assert.match(rightFirst.children[1],/; Y /);
  rightFirst.children[0].checked=true;await rightFirst.children[0].dispatch('change');
  fields['detection-prefix'].value='RIGHT';fields['detection-depth'].value='150';
  await fields['detection-apply'].dispatch('click');
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  const afterSide=JSON.parse(fields['model-json'].value).positions;
  assert.deepEqual(afterSide.slice(0,2),snapshot);
  assert.equal(afterSide[2].source_face,'right');
  assert.equal(afterSide[2].x,9850);
  assert.equal(afterSide[2].width,150);
  assert.equal(afterSide[2].source_label,'right.png');
  // Measure middle width on an identified side facade follows Y, not
  // the existing wall thickness on X.
  await fields['position-list'].children[2].children[0].dispatch('click');
  fields.measure.value=JSON.stringify(newObs);
  await fields['measure-apply'].dispatch('click');
  assert.equal(geometryFields.width.value,150);
  assert.equal(geometryFields.depth.value,1400);
  // The manual tracing tool uses exactly the same outside-looking
  // orientation and explicit thickness, so a marked left-wall opening
  // is proposed on X=0 with reversed Y.
  await fields['position-new'].dispatch('click');
  fields.element.value='7';fields.position.value='LEFT-TRACE';
  fields['reference-face'].value='left';
  await fields['reference-face'].dispatch('change');
  fields['reference-file'].files=[{name:'left.png',type:'image/png',size:100}];
  await fields['reference-file'].dispatch('change');
  await fields['trace-calibrate'].dispatch('click');
  await fields['reference-image'].dispatch('click',{clientX:0,clientY:0});
  await fields['reference-image'].dispatch('click',{clientX:iw,clientY:ih});
  await fields['trace-opening'].dispatch('click');
  await fields['reference-image'].dispatch('click',{clientX:32,clientY:48});
  await fields['reference-image'].dispatch('click',{clientX:96,clientY:96});
  await fields['position-apply'].dispatch('click');
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  const manualTrace=JSON.parse(fields['model-json'].value).positions.at(-1);
  assert.equal(manualTrace.position,'LEFT-TRACE');
  assert.equal(manualTrace.source_face,'left');
  assert.equal(manualTrace.placement_source,'drawing_trace');
  assert.deepEqual(Object.fromEntries(Object.keys(expectedFaces.left).map(k=>[k,manualTrace[k]])),expectedFaces.left);
  assert.equal(prevented,false);
  const oldSnapshot=JSON.parse(fields['model-json'].value);
  const mark=async evidence=>{
    fields['reference-face'].value=evidence.face;await fields['reference-face'].dispatch('change');
    fields['reference-file'].files=[{name:evidence.source_label,type:'image/png',size:100}];await fields['reference-file'].dispatch('change');
    fields['envelope-reference-axis'].value=evidence.reference_axis;fields['envelope-reference-mm'].value=evidence.reference_mm;
    await fields['envelope-capture'].dispatch('click');
    const points=[...evidence.reference,...evidence.bounds];
    for(let i=0;i<points.length;i+=2)await fields['reference-image'].dispatch('click',{clientX:points[i],clientY:points[i+1]});
  };
  await mark(frontEvidence);
  assert.equal(fields['envelope-proposal-apply'].disabled,true);
  await mark({...sideEvidence,bounds:[20,40,220,170]});
  assert.equal(fields['envelope-proposal-apply'].disabled,true);
  assert.match(fields['envelope-proposal-status'].textContent,/hoogten verschillen/);
  await mark({...sideEvidence,bounds:[20,40,210,160]});
  assert.equal(fields['envelope-proposal-apply'].disabled,false);
  await fields['envelope-proposal-apply'].dispatch('click');
  assert.match(fields['model-notice'].textContent,/bestaande posities/);
  await mark(sideEvidence);
  assert.match(fields['envelope-proposal-status'].textContent,/10000 × 5000 × 3000/);
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  assert.deepEqual(JSON.parse(fields['model-json'].value),oldSnapshot); // not yet applied
  await fields['envelope-proposal-apply'].dispatch('click');
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  assert.deepEqual(JSON.parse(fields['model-json'].value),{...oldSnapshot,envelope_source:proposal.source});
  assert.match(fields['envelope-source-summary'].textContent,/front.png.*right.png/);
  assert.equal(fields['envelope-proposal-apply'].disabled,true);
  // A changed source input cancels a partial mark. Manual changed dimensions invalidate the evidence.
  await fields['envelope-capture'].dispatch('click');
  await fields['reference-image'].dispatch('click',{clientX:10,clientY:40});
  fields['envelope-reference-mm'].value=3000;
  await fields['envelope-reference-mm'].dispatch('input');
  assert.match(fields['envelope-view-status'].textContent,/geannuleerd/);
  envelopeFields.width.value=11000;
  await fields['envelope-apply'].dispatch('click');
  await fields['model-save'].dispatch('submit',{preventDefault(){prevented=true;}});
  assert.equal(JSON.parse(fields['model-json'].value).envelope_source,undefined);
  assert.deepEqual(JSON.parse(fields['model-json'].value).positions,oldSnapshot.positions);
  assert.equal(prevented,false);
}
Promise.all([interactionTest(true),interactionTest(false),interactionTest(false,true),interactionTest(true,true),interactionTest(true,false,true),interactionTest(false,false,true)]).then(()=>console.log('BUILDING_MODEL_INTERACTION=PASS')).catch(err=>{console.error(err);process.exitCode=1;});
console.log('BUILDING_MODEL_JS=PASS');
