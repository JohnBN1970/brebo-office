(() => {
'use strict';
const actions=new Set(['save_deal_details','save_commercial','save_contract_basis','save_regie_ceiling','save_deal_categories','save_deal_team']);
let busy=false,timer;
const enabled=()=>!!document.querySelector('[data-office-autosave="enabled"]');
const sync=()=>{
 document.querySelectorAll('select[name="ceiling_enabled"]').forEach(select=>{
  const field=select.form.querySelector('[name="regie_ceiling"]');
  if(field){field.closest('label').hidden=select.value!=='1';field.required=select.value==='1';}
 });
};
document.addEventListener('change',e=>{if(e.target.matches('select[name="ceiling_enabled"]'))sync();});
sync();
const initial=new WeakMap();
const capture=()=>document.querySelectorAll('main input:not([type=hidden]),main textarea,main select').forEach(x=>initial.set(x,x.type==='checkbox'?x.checked:x.value));
capture();
const changed=form=>[...form.querySelectorAll('input:not([type=hidden]),textarea,select')].some(x=>initial.has(x)&&initial.get(x)!==(x.type==='checkbox'?x.checked:x.value));
const eligible=form=>actions.has(form?.querySelector('button[name="action"]')?.value);
const dirtyForms=()=>[...document.querySelectorAll('main form')].filter(f=>changed(f));
const schedule=e=>{
 if(!enabled()||busy||!eligible(e.target.form))return;
 clearTimeout(timer);
 const form=e.target.form;
 timer=setTimeout(()=>{
  if(busy||!form.isConnected||!changed(form)||!form.checkValidity()||dirtyForms().some(f=>f!==form))return;
  form.dataset.autosaving='1';
  form.requestSubmit(form.querySelector('button[name="action"]'));
  delete form.dataset.autosaving;
 },800);
};
document.addEventListener('input',schedule);
document.addEventListener('change',schedule);
window.addEventListener('beforeunload',e=>{
 if(busy||dirtyForms().length){e.preventDefault();e.returnValue='';}
});
document.addEventListener('submit',async e=>{
 const form=e.target,button=e.submitter;
 if(!(form instanceof HTMLFormElement)||!button||button.name!=='action'||!actions.has(button.value))return;
 e.preventDefault();
 if(busy)return;
 const root=document.querySelector('main');
 if(!root||!root.contains(form))return;
 const dirty=[...root.querySelectorAll('form')].some(f=>f!==form&&[...f.querySelectorAll('input:not([type=hidden]),textarea,select')].some(x=>initial.has(x)&&initial.get(x)!==(x.type==='checkbox'?x.checked:x.value)));
 if(dirty){alert('Er zijn wijzigingen in meerdere blokken. Herstel de invoer in de andere blokken voordat u opslaat.');return;}
 const data=new FormData(form);data.set('action',button.value);
 if(form.dataset.autosaving==='1')data.set('save_source','autosave');
 delete form.dataset.autosaving;
 const feedback=document.createElement('p');feedback.setAttribute('role','status');feedback.textContent='Opslaan…';form.append(feedback);
 busy=true;
 const controls=[...root.querySelectorAll('button,input,select,textarea')].filter(x=>!x.disabled);
 controls.forEach(x=>x.disabled=true);
 try{
  const response=await fetch(location.href,{method:'POST',body:data,credentials:'same-origin',redirect:'follow',cache:'no-store'});
  if(!response.ok)throw Error('Opslaan niet bevestigd. Controleer de invoer en ververs zo nodig.');
  const url=new URL(response.url);
  if(url.origin!==location.origin||url.pathname!==location.pathname||url.searchParams.get('id')!==new URL(location.href).searchParams.get('id'))throw Error('Sessie of Deal gewijzigd. Ververs de pagina.');
  const doc=new DOMParser().parseFromString(await response.text(),'text/html');
  const next=doc.querySelector('main');
  if(!next||!next.querySelector('.deal-head'))throw Error('Onverwacht antwoord. Ververs de pagina.');
  const errors=[...next.querySelectorAll('[role="alert"]')];
  if(errors.length){
   // Keep the submitted values and original revision; do not silently rebase a failed write.
   feedback.textContent=errors.map(x=>x.textContent.trim()).join(' ');
   feedback.setAttribute('role','alert');
   return;
  }
  const oldRevision=form.querySelector('[name="revision"]')?.value;
  const freshRevision=next.querySelector('[name="revision"]')?.value;
  if(!oldRevision||!freshRevision||Number(freshRevision)!==Number(oldRevision)+1)
   throw Error('Opslag niet eenduidig bevestigd. Ververs de Deal voordat u opnieuw opslaat.');
  const y=window.scrollY;
  root.replaceWith(next);sync();capture();window.scrollTo(0,y);
  const saved=next.querySelector('button[name="action"][value="'+button.value+'"]')?.form;
  if(saved&&!next.querySelector('[role="alert"]')){
   const msg=document.createElement('p');msg.setAttribute('role','status');msg.textContent='Gegevens bijgewerkt.';saved.append(msg);
  }
 }catch(err){feedback.textContent=err.message||'Opslaan niet bevestigd. Ververs de pagina.';feedback.setAttribute('role','alert');}
 finally{controls.forEach(x=>x.disabled=false);busy=false;}
});
})();
