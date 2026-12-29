const round=n=>Math.sign(n)*Math.round((Math.abs(n)+1e-9)*100)/100;
export function calc(d){
 let sums=[0,0,0,0,0],h=0,groups=new Map(),seq=[],total=0;
 for(let r of d.rows){
 let v=[0,0,0,0,0],u=0;
 if(r.k==='Normaal'||r.k==='Stelpost'||r.k==='Minderwerk'){
 u=r.q*r.n;v[0]=u*r.t;v[r.c]=r.q*r.p;h+=u;
 v.forEach((x,i)=>sums[i]+=x);
 for(let key of [r.g,r.g+'/'+r.b]){
 let a=groups.get(key)||[0,0];a[0]+=u;a[1]+=v.reduce((x,y)=>x+y,0);groups.set(key,a)
 }
 }
 seq.push([u,v.reduce((x,y)=>x+y,0)])
 }
 let direct=sums.reduce((a,b)=>a+b,0);total=direct;
 let tail=d.tail.map(x=>{let base=x.type===1?x.keys.reduce((n,k)=>n+sums[k],0):total;let amount=base*x.p;total+=amount;return {...x,base,amount,total}});
 d.rows.forEach((r,i)=>{if(['Hoofdstuk','Paragraaf','Subtotaal'].includes(r.k))seq[i]=groups.get(r.k==='Paragraaf'?r.g+'/'+r.b:r.g)||[0,0]});
 const e=round(total),vat=round(total*.21);return {h:round(h),direct:round(direct),e,vat,i:round(e+vat),seq,sums,tail}
}
