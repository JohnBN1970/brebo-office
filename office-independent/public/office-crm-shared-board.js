(() => {
'use strict';
const configs={
 lead:{root:'lead-board',card:'[data-lead-id]',zone:'section[data-stage]',id:'leadId',endpoint:'/office-test/crm/aanvragen/fase',next:{new:['contacted','onhold','rejected','junk'],contacted:['new','qualified','onhold','rejected','junk'],onhold:['new','contacted','qualified','rejected','junk'],qualified:['contacted','onhold','rejected','junk'],rejected:['contacted'],junk:['new'],accepted:['qualified']}},
 deal:{root:'crm-kanban-drag',card:'[data-crm-id]',zone:'[data-crm-stage]:not([data-crm-id])',id:'dealId',endpoint:'/office-test/crm/verkoopkansen/fase',next:{lead:['prospect','lost'],prospect:['opportunity','proposal','onhold','lost'],opportunity:['proposal','onhold','lost'],proposal:['opportunity','negotiation','onhold','won','lost'],negotiation:['opportunity','proposal','onhold','won','lost'],onhold:['prospect','opportunity','proposal','negotiation','lost'],won:[],lost:[]}}
};
Object.entries(configs).forEach(([type,cfg])=>{
 const root=document.getElementById(cfg.root);if(!root)return;
 const zones=[...root.querySelectorAll(cfg.zone)],cards=[...root.querySelectorAll(cfg.card)];
 const feedback=document.getElementById(type==='deal'?'crm-drag-feedback':'crm-board-feedback');
 const stage=el=>el.dataset[type==='lead'?'stage':'crmStage'];
 const id=el=>el.dataset[type==='lead'?'leadId':'crmId'];
 if(type==='deal'){
  const search=document.getElementById('crm-board-search');
  const count=document.getElementById('crm-board-count');
  const stageFilter=document.getElementById('crm-board-stage');
  if(search){
   const filter=()=>{
    const query=search.value.trim().toLocaleLowerCase('nl');
    let visible=0;
    cards.forEach(card=>{const match=card.textContent.toLocaleLowerCase('nl').includes(query)&&(!stageFilter?.value||stage(card)===stageFilter.value);card.hidden=!match;if(match)visible++;});
    if(count)count.textContent=visible+' van '+cards.length+' deals zichtbaar';
   };
   search.addEventListener('input',filter);
   stageFilter?.addEventListener('change',filter);
   filter();
  }
 }
 let moving=null,busy=false;
 const notify=message=>{if(feedback)feedback.textContent=message;};
 const clear=()=>zones.forEach(z=>{z.classList.remove('crm-board-drop-target');z.removeAttribute('data-drop-active');});
 const allowed=(card,target)=>{
  if(!card)return false;
  if(type==='deal'){
   if(stage(card)==='onhold')
    return !!card.dataset.crmResumeStage && [card.dataset.crmResumeStage,'lost'].includes(target);
   if(target==='onhold'&&card.dataset.crmOnholdEnabled!=='1')return false;
   if(card.dataset.crmAutoStage==='1')return ['onhold','won','lost'].includes(target)&&(cfg.next[stage(card)]||[]).includes(target);
  }
  return (cfg.next[stage(card)]||[]).includes(target);
 };
 const lossReasons={price:'Prijs',technical:'Technisch',internal:'Interne fout',planning:'Planning of capaciteit',commercial:'Commercieel',competition:'Concurrentie',contract:'Contractvoorwaarden',customer_cancelled:'Project geannuleerd',own_decision:'Eigen beslissing',unknown:'Onbekend'};
 function askLoss(){
  return new Promise(resolve=>{
   const dialog=document.createElement('dialog');dialog.setAttribute('aria-label','Niet-gunning bevestigen');
   const form=document.createElement('form');form.method='dialog';
   const title=document.createElement('h2');title.textContent='Niet-gunning bevestigen';form.append(title);
   const select=(name,label,required)=>{
    const wrapper=document.createElement('label');wrapper.textContent=label;
    const field=document.createElement('select');field.name=name;field.required=required;
    field.add(new Option(required?'Selecteer hoofdreden':'Geen aanvullende reden',''));
    Object.entries(lossReasons).forEach(([code,text])=>{if(required||code!=='unknown')field.add(new Option(text,code));});
    wrapper.append(field);form.append(wrapper);return field;
   };
   const primary=select('loss_primary','Hoofdreden (verplicht)',true);
   const secondary=select('loss_secondary','Aanvullende reden (optioneel)',false);
   primary.addEventListener('change',()=>{secondary.disabled=primary.value==='unknown';if(secondary.disabled)secondary.value='';});
   const label=document.createElement('label');label.textContent='Toelichting (optioneel)';
   const note=document.createElement('textarea');note.name='loss_explanation';note.maxLength=15000;label.append(note);form.append(label);
   const cancel=document.createElement('button');cancel.type='button';cancel.textContent='Annuleren';cancel.onclick=()=>dialog.close();
   const confirm=document.createElement('button');confirm.type='submit';confirm.textContent='Bevestigen';form.append(cancel,confirm);
   let result=null;
   form.addEventListener('submit',e=>{e.preventDefault();result=new URLSearchParams(new FormData(form));dialog.close();});
   dialog.addEventListener('close',()=>{dialog.remove();resolve(result);},{once:true});
   dialog.append(form);document.body.append(dialog);dialog.showModal();
  });
 }
 async function save(card,target){
  if(busy)return;
  if(!allowed(card,target)){notify('Kies een toegestane volgende fase.');return;}
  busy=true;
  cards.forEach(item=>{const button=item.querySelector('.lead-move-button');if(button)button.disabled=true;});
  notify('Fasewijziging voorbereiden...');
  const params=new URLSearchParams({csrf:root.dataset.csrf,stage:target});
  let url=cfg.endpoint;
  if(type==='lead')params.set('lead_id',id(card));
  else url+='?id='+encodeURIComponent(id(card));
  try{
   if(type==='deal'&&target==='lost'){
    const loss=await askLoss();
    if(!loss){notify('Fasewijziging geannuleerd.');return;}
    loss.forEach((value,key)=>params.set(key,value));
   }
   notify('Fasewijziging opslaan...');
   const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:params,redirect:'follow'});
   if(type==='lead'){
    const data=await response.json().catch(()=>({}));
    if(!response.ok||data.ok!==true)throw Error(data.error||'Opslaan geweigerd (HTTP '+response.status+')');
   }else{
    if(!response.ok||!response.redirected||new URL(response.url).pathname!=='/office-test/crm/verkoopkansen')
     throw Error('Opslaan niet bevestigd (HTTP '+response.status+')');
   }
   window.location.reload();
  }catch(error){notify(error.message||'Opslaan mislukt. De fase is niet gewijzigd.');}
  finally{busy=false;moving=null;clear();cards.forEach(item=>{const button=item.querySelector('.lead-move-button');if(button)button.disabled=false;});}
 }
 cards.forEach(card=>{
  const targets=zones.filter(z=>allowed(card,stage(z))).map(stage);
  card.draggable=targets.length>0;
  card.querySelectorAll('a').forEach(a=>a.draggable=false);
  card.addEventListener('dragstart',e=>{
   if(busy||!targets.length){e.preventDefault();return;}
   moving=card;e.dataTransfer.effectAllowed='move';e.dataTransfer.setData('text/plain',id(card));
   zones.forEach(z=>{if(allowed(card,stage(z)))z.classList.add('crm-board-drop-target');});
  });
  card.addEventListener('dragend',()=>{moving=null;clear();});
  const button=card.querySelector('.lead-move-button');
  button?.addEventListener('click',()=>save(card,card.querySelector('.lead-move-select')?.value));
 });
 zones.forEach(zone=>{
  zone.addEventListener('dragover',e=>{if(!busy&&allowed(moving,stage(zone))){e.preventDefault();e.dataTransfer.dropEffect='move';}});
  zone.addEventListener('drop',e=>{if(!busy&&allowed(moving,stage(zone))){e.preventDefault();const card=moving;moving=null;clear();save(card,stage(zone));}});
 });
});
})();