(() => {
'use strict';
function init(root) {
 const endpoint=root.dataset.saveUrl;
 const csrf=root.dataset.csrf;
 let revision=Number(root.dataset.revision);
 if(!endpoint||!csrf||!Number.isSafeInteger(revision)||revision<0)return;
 const url=new URL(endpoint,location.href);
 if(url.origin!==location.origin)return;
 const status=root.querySelector('[data-report-status]');
 let timer, pending=null, saving=false, blocked=false;
 async function save(){
  if(saving||blocked||!pending)return;
  saving=true;
  const draft=pending;pending=null;
  status.textContent='Opslaan…';
  try{
   const response=await fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({expected_revision:revision,draft})});
   if(response.status===409){blocked=true;pending=pending||draft;status.textContent='Revisieconflict — lokale wijzigingen behouden. Automatisch opslaan gestopt.';return;}
   if(!response.ok)throw new Error('Save failed');
   const result=await response.json();
   if(result.revision!==revision+1)throw new Error('Invalid revision response');
   revision=result.revision;root.dataset.revision=String(revision);
   status.textContent=pending?'Wijzigingen wachten op opslag':'Opgeslagen — revisie '+revision;
  }catch(error){pending=pending||draft;blocked=true;status.textContent='Opslag niet bevestigd — lokale wijzigingen behouden. Automatisch opslaan gestopt.';}
  finally{saving=false;if(pending&&!blocked)void save();}
 }
 root.addEventListener('report:draft-change',event=>{
  pending=event.detail;
  clearTimeout(timer);
  if(blocked){status.textContent='Niet opgeslagen — controleer opslagconflict of verbindingsfout';return;}
  timer=setTimeout(save,800);
 });
 window.addEventListener('beforeunload',event=>{if(pending||saving){event.preventDefault();event.returnValue='';}});
}
function boot(){document.querySelectorAll('[data-report-studio]').forEach(init);}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
})();
