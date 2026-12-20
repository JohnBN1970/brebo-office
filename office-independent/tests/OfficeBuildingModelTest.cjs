const assert=require('node:assert/strict');
const {normalize,applyPosition,measurement,projection,corners,edges,traceOpening,placeInView,measureProposal}=require('../resources/office-building-model.js');
const elements=new Map([[7,{revision:2}]]);
const p={position:'K01-01',element_id:7,element_revision:2,x:0,y:0,z:500,width:1200,depth:80,height:1300,measure:null,placement_source:'manual',source_label:''};
const model={unit:'mm',envelope:{width:10000,depth:5000,height:3000},positions:[p]};
assert.deepEqual(normalize(model,elements),model);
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
const views={front:[0,0,'y'],side:[Math.PI/2,0,'x'],top:[0,Math.PI/2,'z']};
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
const apiObservations=m.map(({uncertaintyMm,...obs})=>({...obs,uncertainty_mm:uncertaintyMm}));
assert.deepEqual(measureProposal({observations:apiObservations}),m);
assert.deepEqual(measureProposal(m),m);
assert.throws(()=>measureProposal({observations:[{...m[0],uncertainty_mm:100},m[1]]}));
assert.throws(()=>measureProposal([m[0],{...m[1],method:'ios_arkit_lidar_automatic_scan'}]));
assert.throws(()=>measureProposal([m[0],{...m[1],provenance:'detected'}]));
assert.throws(()=>measureProposal([m[0],{...m[1],uncertaintyMm:NaN}]));
assert.throws(()=>measureProposal(null));
assert.throws(()=>measureProposal({observations:[m[0]]}));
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
    setAttribute:(name,value)=>{attrs[name]=value;},hasAttribute:name=>Object.hasOwn(attrs,name),
    get valueAsNumber(){return this.value===''?NaN:Number(this.value);},
    append(...children){this.children.push(...children);},
    replaceChildren(){this.children=[];}};
};
async function interactionTest(manage){
  const names=['model-canvas','model-notice','position-list','save-button','position','element','source-label','measure','measure-status','envelope-apply','position-apply','position-new','place-graphic','measure-apply','measure-clear','measure-file','model-export','model-import','reference-file','reference-image','trace-status','trace-calibrate','trace-opening','model-save','model-json'];
  const fields=Object.fromEntries(names.map(k=>[k,node()]));
  const geometryFields=Object.fromEntries(['x','y','z','width','depth','height'].map(k=>[k,node()]));
  const envelopeFields=Object.fromEntries(['width','depth','height'].map(k=>[k,node()]));
  const buttons=Object.fromEntries(['iso','front','side','top'].map(k=>[k,Object.assign(node(),{dataset:{view:k}})]));
  const canvas=fields['model-canvas'];
  Object.assign(canvas,{width:960,height:600,setPointerCapture(){},getBoundingClientRect:()=>({left:10,top:20,width:480,height:300}),
    getContext:()=>Object.fromEntries(['clearRect','fillText','beginPath','moveTo','lineTo','stroke'].map(k=>[k,()=>{}]))});
  const root={dataset:{model:JSON.stringify({...model,positions:[measured]}),elements:JSON.stringify([{id:7,revision:2,code:'K01'}]),manage:manage?'1':'0'},
    querySelector(selector){
      const field=selector.match(/^\[data-(geometry|envelope)="([^"]+)"\]$/);
      if(field)return (field[1]==='geometry'?geometryFields:envelopeFields)[field[2]];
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
  vm.runInNewContext(source,{document:{querySelector:()=>root,createElement:node,createTextNode:text=>text},getComputedStyle:()=>({color:'#fff'}),TextEncoder});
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
}
Promise.all([interactionTest(true),interactionTest(false)]).then(()=>console.log('BUILDING_MODEL_INTERACTION=PASS')).catch(err=>{console.error(err);process.exitCode=1;});
console.log('BUILDING_MODEL_JS=PASS');
