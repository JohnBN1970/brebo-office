(() => {
'use strict';
const actions=new Set(['save_deal_details','save_commercial','save_contract_basis','save_regie_ceiling','save_deal_categories','save_deal_team']);
let busy=false,timer,failed=false,allowLeave=false,pendingUrl=null;
window.addEventListener('pageshow',()=>{allowLeave=false;});
const enabled=()=>!!document.querySelector('[data-office-autosave="enabled"]');
const sync=()=>{
 document.querySelectorAll('select[name="ceiling_enabled"]').forEach(select=>{
  const field=select.form.querySelector('[name="regie_ceiling"]');
  if(field){field.closest('label').hidden=select.value!=='1';field.required=select.value==='1';}
 });
};
document.addEventListener('change',e=>{if(e.target.matches('select[name="ceiling_enabled"]'))sync();});
sync();
// Progressive enhancement: retain the inline loss fields without JavaScript.
const lossDialog=document.createElement('dialog');
lossDialog.setAttribute('aria-label','Niet-gunning bevestigen');
document.body.append(lossDialog);
let lossForm=null,lossFields=null,lossSubmitter=null,lossConfirmed=false;
const restoreLoss=()=>{if(lossForm&&lossFields){lossForm.append(lossFields);lossFields.hidden=true;}lossForm=null;lossFields=null;lossSubmitter=null;};
lossDialog.addEventListener('cancel',()=>restoreLoss());
document.addEventListener('submit',e=>{
 const form=e.target;
 if(!(form instanceof HTMLFormElement))return;
 const fields=form.querySelector('[data-loss-fields]');
 if(!fields||form.querySelector('[name="stage"]')?.value!=='lost')return;
 if(lossConfirmed){lossConfirmed=false;allowLeave=true;return;}
 e.preventDefault();
 if(busy||dirtyForms().some(f=>f!==form)){alert('Sla eerst de overige wijzigingen op.');return;}
 lossForm=form;lossFields=fields;lossSubmitter=e.submitter;
 fields.hidden=false;
 lossDialog.replaceChildren(fields);
 const cancel=document.createElement('button');cancel.type='button';cancel.textContent='Annuleren';
 cancel.onclick=()=>{restoreLoss();lossDialog.close();};
 const confirm=document.createElement('button');confirm.type='button';confirm.textContent='Bevestigen';
 confirm.onclick=()=>{
  const primary=fields.querySelector('[name="loss_primary"]');
  if(!primary.value){primary.focus();alert('Selecteer de hoofdreden.');return;}
  const target=lossForm,submitter=lossSubmitter;
  restoreLoss();lossDialog.close();lossConfirmed=true;
  target.requestSubmit(submitter||undefined);
  lossConfirmed=false;
 };
 lossDialog.append(cancel,confirm);lossDialog.showModal();
});
const hideLossFields=()=>document.querySelectorAll('[data-loss-fields]').forEach(x=>x.hidden=true);
hideLossFields();
const initial=new WeakMap();
const capture=()=>document.querySelectorAll('main input:not([type=hidden]),main textarea,main select').forEach(x=>initial.set(x,x.type==='checkbox'?x.checked:x.value));
capture();
const changed=form=>[...form.querySelectorAll('input:not([type=hidden]),textarea,select')].some(x=>initial.has(x)&&initial.get(x)!==(x.type==='checkbox'?x.checked:x.value));
const eligible=form=>actions.has(form?.querySelector('button[name="action"]')?.value);
const dirtyForms=()=>[...document.querySelectorAll('main form')].filter(f=>changed(f));
const indicator=()=>{
 const head=document.querySelector('.deal-head');if(!head)return;
 let node=head.querySelector('[data-save-indicator]');
 if(!node){node=document.createElement('p');node.dataset.saveIndicator='1';node.setAttribute('role','status');head.append(node);}
 node.textContent=busy?'Bezig met opslaan…':failed?'Niet opgeslagen – controleer invoer':dirtyForms().length?'Niet-opgeslagen wijzigingen':'Alle wijzigingen opgeslagen';
};
const guard=document.createElement('dialog');
guard.setAttribute('aria-label','Niet-opgeslagen wijzigingen');
const message=document.createElement('p');
message.textContent='Er zijn wijzigingen die nog niet zijn opgeslagen.';
guard.append(message);
const choice=(label,fn)=>{const button=document.createElement('button');button.type='button';button.textContent=label;button.addEventListener('click',fn);guard.append(button);return button;};
const leave=()=>{allowLeave=true;location.assign(pendingUrl);};
const saveAndLeave=choice('Opslaan en doorgaan',()=>{
 if(busy)return;
 const forms=dirtyForms();
 if(!forms.length&&!failed){leave();return;}
 if(!forms.length||forms.some(f=>!eligible(f)||!f.reportValidity())){message.textContent='Controleer de gewijzigde blokken en sla deze eerst op.';return;}
 guard.close();forms[0].requestSubmit(forms[0].querySelector('button[name="action"]'));
});
const discard=choice('Doorgaan zonder opslaan',()=>{if(!busy)leave();});
choice('Op deze pagina blijven',()=>{pendingUrl=null;guard.close();});
guard.addEventListener('cancel',()=>{pendingUrl=null;});
document.body.append(guard);
document.addEventListener('click',e=>{
 const link=e.target.closest('a[href]');
 if(!link||e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||link.download||link.target&&link.target!=='_self')return;
 const url=new URL(link.href,location.href);
 if(!['http:','https:'].includes(url.protocol)||url.href===location.href||url.pathname===location.pathname&&url.search===location.search)return;
 if(!busy&&!dirtyForms().length&&!failed)return;
 e.preventDefault();clearTimeout(timer);pendingUrl=url.href;
 if(busy)return;
 const forms=dirtyForms();
 if(enabled()&&!failed&&forms.length&&forms.every(f=>eligible(f)&&f.checkValidity())){
  const first=forms[0];
  first.dataset.autosaving='1';
  first.requestSubmit(first.querySelector('button[name="action"]'));
  delete first.dataset.autosaving;
  return;
 }
 message.textContent='Er zijn wijzigingen die nog niet zijn opgeslagen.';
 saveAndLeave.disabled=discard.disabled=busy;
 if(!guard.open)guard.showModal();
});
indicator();
const schedule=e=>{
 indicator();
 if(!enabled()||busy||!eligible(e.target.form))return;
 clearTimeout(timer);
 const form=e.target.form;
 timer=setTimeout(()=>{
  if(busy||!form.isConnected||!changed(form)||!form.checkValidity())return;
  form.dataset.autosaving='1';
  form.requestSubmit(form.querySelector('button[name="action"]'));
  delete form.dataset.autosaving;
 },e.target.matches('select,input[type=checkbox],input[type=radio]')?0:800);
};
document.addEventListener('input',schedule);
document.addEventListener('change',schedule);
window.addEventListener('beforeunload',e=>{
 if(!allowLeave&&(busy||dirtyForms().length||failed)){e.preventDefault();e.returnValue='';}
});
document.addEventListener('submit',async e=>{
 const form=e.target,button=e.submitter;
 if(form instanceof HTMLFormElement && ['preview_external_calc','confirm_external_calc'].includes(form.querySelector('input[type="hidden"][name="action"]')?.value)){
  // Native upload/confirmation is its own explicit save, not CRM autosave.
  // Never suppress protection for another dirty form or an in-flight update.
  if(busy||failed||dirtyForms().some(f=>f!==form)){e.preventDefault();alert('Sla de overige wijzigingen eerst op.');return;}
  if(e.defaultPrevented)return;
  allowLeave=true;
  return;
 }
 // A native quotation save posts all fields of this form, including its version.
 if(form instanceof HTMLFormElement && form.matches('.quotation-studio-form')
    && form.querySelector('input[type="hidden"][name="action"]')?.value==='set_quotation_sale_price'){
  if(e.defaultPrevented)return;
  if(busy||failed||dirtyForms().some(f=>f!==form)){
   e.preventDefault();alert('Sla de overige wijzigingen eerst op.');return;
  }
  clearTimeout(timer);
  allowLeave=true;
  // Reinstate the guard if navigation is cancelled or the page returns from history.
  setTimeout(()=>{allowLeave=false;},3000);
  return;
 }
 if(form instanceof HTMLFormElement && form.id==='direct-project-form'){
  if(busy){e.preventDefault();alert('De Deal wordt nog opgeslagen. Probeer projectaanmaak opnieuw zodra het opslaan klaar is.');return;}
  // This is a native commercial handoff, not an autosave or AJAX edit.
  // Leave the actual fields enabled for the browser's multipart form submission.
  allowLeave=true;return;
 }
 if(!(form instanceof HTMLFormElement)||!button||button.name!=='action'||!actions.has(button.value))return;
 e.preventDefault();
 if(busy)return;
 const root=document.querySelector('main');
 if(!root||!root.contains(form))return;
 const pending=dirtyForms().filter(f=>f!==form);
 if(pending.some(f=>!eligible(f))){alert('Sla de overige gewijzigde formulieren eerst afzonderlijk op.');return;}
 const drafts=pending.map(f=>({action:f.querySelector('button[name="action"]').value,fields:[...f.querySelectorAll('input:not([type=hidden]),textarea,select')].filter(x=>initial.has(x)&&initial.get(x)!==(x.type==='checkbox'?x.checked:x.value)).map(x=>({name:x.name,type:x.type,value:x.value,checked:x.checked}))}));
 const data=new FormData(form);data.set('action',button.value);
 if(form.dataset.autosaving==='1')data.set('save_source','autosave');
 delete form.dataset.autosaving;
 const feedback=document.createElement('p');feedback.setAttribute('role','status');feedback.textContent='Opslaan…';form.append(feedback);
 busy=true;failed=false;indicator();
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
   feedback.setAttribute('role','alert');failed=true;
   return;
  }
  const oldRevision=form.querySelector('[name="revision"]')?.value;
  const freshRevision=next.querySelector('[name="revision"]')?.value;
  if(!oldRevision||!freshRevision||Number(freshRevision)!==Number(oldRevision)+1)
   throw Error('Opslag niet eenduidig bevestigd. Ververs de Deal voordat u opnieuw opslaat.');
  const y=window.scrollY;
  // Validate that all pending fields still exist before replacing the current view.
  const restore=[];
  for(const draft of drafts){
   const target=next.querySelector('button[name="action"][value="'+draft.action+'"]')?.form;
   if(!target)throw Error('Een ander gewijzigd blok is niet meer beschikbaar. Kopieer de invoer voordat u ververst.');
   for(const field of draft.fields){
    const input=[...target.elements].find(x=>x.name===field.name&&x.type===field.type&&(field.type!=='checkbox'||x.value===field.value));
    if(!input||input.tagName==='SELECT'&&![...input.options].some(o=>o.value===field.value))throw Error('Een gewijzigde keuze is niet meer beschikbaar. Controleer de invoer.');
    restore.push([input,field]);
   }
  }
  root.replaceWith(next);sync();hideLossFields();capture();
  for(const [input,field] of restore){if(field.type==='checkbox')input.checked=field.checked;else input.value=field.value;}
  sync();window.scrollTo(0,y);
  const saved=next.querySelector('button[name="action"][value="'+button.value+'"]')?.form;
  if(saved&&!next.querySelector('[role="alert"]')){
   const msg=document.createElement('p');msg.setAttribute('role','status');msg.textContent='Gegevens bijgewerkt.';saved.append(msg);
  }
 }catch(err){failed=true;feedback.textContent=err.message||'Opslaan niet bevestigd. Ververs de pagina.';feedback.setAttribute('role','alert');}
 finally{controls.forEach(x=>x.disabled=false);busy=false;indicator();saveAndLeave.disabled=discard.disabled=false;if(pendingUrl&&!failed&&!dirtyForms().length){leave();}else if(!failed&&(pendingUrl||enabled())&&dirtyForms().length){const nextForm=dirtyForms()[0];if(eligible(nextForm)&&nextForm.checkValidity()){nextForm.dataset.autosaving='1';queueMicrotask(()=>{if(!busy&&nextForm.isConnected)nextForm.requestSubmit(nextForm.querySelector('button[name="action"]'));delete nextForm.dataset.autosaving;});}else if(pendingUrl){message.textContent='Controleer de resterende invoer.';if(!guard.open)guard.showModal();}}else if(pendingUrl&&failed){message.textContent='Opslag niet bevestigd. Controleer de invoer.';if(!guard.open)guard.showModal();}}
});
})();
