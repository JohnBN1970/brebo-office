// Run with node office-independent/tests/OfficeCalcOpenBudget.cjs. No CRM data or browser required.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const src=fs.readFileSync(path.join(__dirname,'../src/Calculation/BouwCalc/app.js'),'utf8');
function section(start,end){
 const i=src.indexOf(start),j=src.indexOf(end,i+1);
 assert(i>=0&&j>i);
 return src.slice(i,j)
}
const budget=Function(
 section('function outline(','function shownRows(')+
 section('const cash=n=>','const fmt=')+
 section('function nativeParts(','function compute(')+
 section('function openBudget(','function renderPrint(')+'\nreturn openBudget'
)();
const item={k:'Normaal',g:'01',b:'1',q:2,n:.5,t:50,c:1,costs:[12,3,7,5],s:'Test'};
const rows=[{k:'Hoofdstuk',g:'01'},{k:'Paragraaf',g:'01',b:'1'},
 {...item,flag:'Stelpost'},{...item,flag:'Notitie'},{...item,k:'Minderwerk',q:-1},{k:'Subtotaal',g:'01',b:'1'}];
const snapshot=JSON.stringify(rows);
const result=budget({herkomst:'Handmatig',rows},{direct:52});
for(const k of [0,1,5])assert.deepEqual(result.values[k],[2500,1200,300,700,500]);
assert.deepEqual(result.total,result.values[0]);
assert.deepEqual(result.allowances,[{name:'Test',amount:10400}]);
assert.equal(result.rounding,0);
assert.equal(JSON.stringify(rows),snapshot);
for(const [unit,direct,correction] of [[.004,.01,1],[.006,.01,-1]]){
 const row={...item,q:1,n:0,costs:[unit,0,0,0]};
 const z=budget({herkomst:'WpCalc',rows:[...rows.slice(0,2),row,row]},{direct});
 assert.equal(z.rounding,correction);
 assert.equal(z.sum(z.total)+correction,1);
 assert.deepEqual(z.values[0],z.total);
 assert.deepEqual(z.values[1],z.total)
}
console.log('OFFICE_CALC_OPEN_BUDGET=PASS');
