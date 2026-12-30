// Run with node office-independent/tests/OfficeCalcChapters.cjs
const assert=require('node:assert/strict');
const fs=require('node:fs'),path=require('node:path');
const dir=path.join(__dirname,'../src/Calculation/BouwCalc');
const read=f=>fs.readFileSync(path.join(dir,f),'utf8');
const src=read('app.js');
function section(a,b){
 const i=src.indexOf(a),j=src.indexOf(b,i+1);
 assert(i>=0&&j>i);
 return src.slice(i,j)
}
const {chapterTitles,readChapterLibrary}=Function(section('function readChapterLibrary(','function chapterDialog(')+';return {chapterTitles,readChapterLibrary}')();
for(const [key,n] of [['stabu',55],['nlsfb',61]]){
 const codes=chapterTitles[key].split('|').map(v=>v.slice(0,2));
 assert.equal(codes.length,n);assert.equal(new Set(codes).size,n)
}
const entry=['31.20.00','Voorbeeld'];
assert.deepEqual(readChapterLibrary(JSON.stringify({built:[entry]})).built,[entry]);
for(const built of [[entry,entry],[['bad','bad']],[['31.20.00','']]])assert.throws(()=>readChapterLibrary(JSON.stringify({built})));
const lib=require(path.join(dir,'pdf-lib.min.js'));
const render=Function('window',read('uitdraai.js')+';return worksheetPdf')({PDFLib:lib});
const cell=textContent=>({textContent,colSpan:1,childNodes:[{nodeType:3,textContent}],querySelector:()=>null});
const table={tHead:{rows:[{cells:[cell('Omschrijving'),cell('Direct €')]}]},tBodies:[{rows:Array.from({length:90},(_,i)=>({className:i%10?'':'printChapter',cells:[cell('Isolatie Rc ≥ 6,3 · ≤ 12 m² · ⌀ 15 · 水 '+i),cell('1.000,00')]}))}]};
const root={querySelector:s=>s==='table'?table:null,querySelectorAll:()=>[]};
(async()=>{
 for(const size of ['A3','A4']){
  const pdf=await lib.PDFDocument.load(await render(root,size));
  assert(pdf.getPageCount()>1);
  for(const p of pdf.getPages())assert.deepEqual(p.getSize(),{width:lib.PageSizes[size][1],height:lib.PageSizes[size][0]})
 }
 console.log('OFFICE_CALC_CHAPTERS=PASS')
})().catch(err=>{console.error(err);process.exitCode=1});

