const assert=require('node:assert/strict');
const {normalize,applyPosition,measurement,projection,corners,edges,traceOpening}=require('../resources/office-building-model.js');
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
console.log('BUILDING_MODEL_JS=PASS');
