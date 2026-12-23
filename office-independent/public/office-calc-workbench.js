/* Client-side grid views never change saved values, rule semantics or totals. */
const calcGridViewState = {draft:null, view:"all", query:"", filter:"all"};
function bindCalcGridView(){
  const toolbar=document.querySelector("#panel-data .gridlayout .grid-toolbar");
  const table=toolbar?.nextElementSibling?.querySelector("table");
  const expected=["Nr.","Omschrijving","Kostensoort","Hoeveelheid","Eenheid","Verliesfactor %","Norm","Uren","Disc.","Tarief","Loon","Materiaal","Materieel","Overig","Ond.aann.","Kosten/eh","Subtotaal","Prijsbron","Btw","Controle","Actie"];
  const header=table?.tHead?.rows[0];
  if(!header||toolbar.querySelector(".calc-grid-views")||
      JSON.stringify(Array.from(header.cells,c=>c.textContent.trim()))!==JSON.stringify(expected))return;
  const draft=document.querySelector('input[name="draft_id"]')?.value||"";
  if(calcGridViewState.draft!==draft)Object.assign(calcGridViewState,{draft,view:"all",query:"",filter:"all"});
  const presets={
    all:expected.map((_,i)=>i),
    estimate:[0,1,2,3,4,15,16,19,20],
    labor:[0,1,2,3,4,6,7,8,9,10,16,19,20],
    costs:[0,1,2,3,4,5,10,11,12,13,14,15,16,19,20],
    review:[0,1,2,3,4,16,17,18,19,20]
  };
  const labels={all:"Volledig",estimate:"Begroting",labor:"Arbeid en uren",costs:"Kostensoorten",review:"Controle"};
  const rows=Array.from(table.tBodies).flatMap(body=>Array.from(body.rows));
  const headings=rows.filter(row=>row.matches(".calc-heading-row"));
  const recipes=rows.filter(row=>row.matches(".calc-recipe-grid-row"));
  const saved=rows.filter(row=>row.matches(".calc-collapsible-line[data-calc-row]"));
  const inline=rows.filter(row=>row.matches(".calc-inline-row"));
  const headingControls=headings.map(row=>row.querySelector("[data-calc-heading-toggle]")).filter(Boolean);
  const recipeControls=recipes.map(row=>row.querySelector("[data-calc-recipe-toggle]")).filter(Boolean);
  const toggleControls=[...headingControls,...recipeControls];
  const headingIds=row=>(row.dataset.calcHeadingPath||"").split(" ").filter(Boolean);
  const headingNames=new Map(headingControls.map(b=>[b.dataset.calcHeadingToggle,b.parentElement.querySelector("strong")?.textContent||""]));
  const recipeNames=new Map(recipeControls.map(b=>[b.dataset.calcRecipeToggle,b.parentElement.querySelector("strong")?.textContent||""]));
  const normalize=value=>String(value??"").normalize("NFD").replace(/[\u0300-\u036f]/g,"").toLocaleLowerCase("nl");
  const ruleLabels=new Map();
  const reviewAvailable=saved.some(row=>row.querySelector(".calc-review-toggle"));
  const lines=saved.map(row=>{
    const rule=row.querySelector('.calc-line-properties select[name="rule_type"]');
    for(const option of rule?.options||[])ruleLabels.set(option.value,option.textContent);
    return {row,rule:rule?.value??null,review:row.querySelector(".calc-review-toggle")?.checked??null,
      text:normalize([0,1,2,4,8,17].map(i=>row.cells[i]?.textContent).concat(
        headingIds(row).map(id=>headingNames.get(id)),recipeNames.get(row.dataset.calcRecipeMember)).join(" "))};
  });
  const control=document.createElement("div");control.className="calc-grid-views";
  const make=(tag,txt)=>{const el=document.createElement(tag);if(txt!==undefined)el.textContent=txt;return el;};
  const field=(title,element)=>{const label=make("label");label.append(make("span",title),element);control.append(label);};
  const select=entries=>{const el=make("select");for(const [value,title] of entries){const option=make("option",title);option.value=value;el.append(option);}return el;};
  const view=select(Object.entries(labels));field("Kolommen",view);
  const query=make("input");query.type="search";query.placeholder="Regel, code of paragraaf";field("Zoeken",query);
  const filters=[["all","Alle regels"]];
  if(reviewAvailable)filters.push(["unchecked","Nog te controleren"],["checked","Gecontroleerd"]);
  for(const [key,label] of ruleLabels)filters.push(["rule:"+key,label]);
  const filter=select(filters);field("Regeltype / controle",filter);
  const buttons=make("div");buttons.className="calc-grid-view-actions";control.append(buttons);
  const button=(title,action)=>{const el=make("button",title);el.type="button";el.addEventListener("click",action);buttons.append(el);return el;};
  const clear=button("Filters wissen",()=>{query.value="";filter.value="all";applyFilter();query.focus();});
  const setFolded=expanded=>{
    for(const b of toggleControls){b.setAttribute("aria-expanded",String(expanded));b.textContent=expanded?"▾":"▸";}
    const folded=new Set(expanded?[]:headingControls.map(b=>b.dataset.calcHeadingToggle));
    const foldedRecipes=new Set(expanded?[]:recipeControls.map(b=>b.dataset.calcRecipeToggle));
    for(const row of rows){
      row.classList.toggle("calc-heading-folded",!row.matches(".calc-inline-row")&&headingIds(row).some(id=>folded.has(id)));
      row.classList.toggle("calc-recipe-folded",!row.matches(".calc-inline-row")&&foldedRecipes.has(row.dataset.calcRecipeMember));
    }
  };
  const expand=button("Alles uitklappen",()=>setFolded(true));
  const collapse=button("Alles inklappen",()=>setFolded(false));
  const status=make("p");status.className="calc-grid-view-status";status.setAttribute("role","status");status.setAttribute("aria-live","polite");
  control.append(status);toolbar.append(control);
  // Capture original logical columns once; grouped totals retain their correct columns.
  const cells=Array.from(table.rows).flatMap(row=>{
    let start=0;
    return Array.from(row.cells,cell=>{const span=cell.colSpan;const original={cell,start,span};start+=span;return original;});
  });
  const editing=Boolean(document.getElementById("calc-inline-edit"));
  view.value=editing?"all":calcGridViewState.view;
  view.disabled=editing;
  if(editing)view.title="Bij het bewerken blijven alle invoervelden zichtbaar.";
  function applyView(){
    const active=new Set(presets[view.value]||presets.all);
    for(const {cell,start,span} of cells){
      let visible=0;for(let i=start;i<start+span;i++)if(active.has(i))visible++;
      cell.classList.toggle("calc-view-column-hidden",visible===0);
      const nextSpan=visible>0?visible:span;if(cell.colSpan!==nextSpan)cell.colSpan=nextSpan;
    }
  }
  function applyFilter(){
    calcGridViewState.query=query.value;calcGridViewState.filter=filter.value;
    const tokens=normalize(query.value).trim().split(/\s+/).filter(Boolean);
    const active=tokens.length>0||filter.value!=="all";
    const matchingHeadings=new Set(),matchingRecipes=new Set();
    let matches=0;
    for(const line of lines){
      const typeMatch=filter.value==="all"||(filter.value==="unchecked"&&line.review===false)||
        (filter.value==="checked"&&line.review===true)||filter.value==="rule:"+line.rule;
      const show=!active||(typeMatch&&tokens.every(token=>line.text.includes(token)));
      line.row.classList.toggle("calc-filter-excluded",!show);
      if(show){matches++;headingIds(line.row).forEach(id=>matchingHeadings.add(id));if(line.row.dataset.calcRecipeMember)matchingRecipes.add(line.row.dataset.calcRecipeMember);}
    }
    for(const row of inline){headingIds(row).forEach(id=>matchingHeadings.add(id));if(row.dataset.calcRecipeMember)matchingRecipes.add(row.dataset.calcRecipeMember);}
    for(const row of headings)row.classList.toggle("calc-filter-excluded",active&&!matchingHeadings.has(row.querySelector("[data-calc-heading-toggle]")?.dataset.calcHeadingToggle));
    for(const row of recipes)row.classList.toggle("calc-filter-excluded",active&&!matchingRecipes.has(row.querySelector("[data-calc-recipe-toggle]")?.dataset.calcRecipeToggle));
    table.classList.toggle("calc-grid-filtering",active);
    for(const b of toggleControls)b.disabled=active;
    expand.disabled=active||!toggleControls.length;collapse.disabled=expand.disabled;clear.disabled=!active;
    status.textContent=(active?matches+" van "+saved.length+" regels gevonden":saved.length+" calculatieregels")+
      " · Totalen blijven die van de volledige begroting."+(active?" Wis filters om weer in te klappen.":"")+
      (editing?" Alle kolommen zichtbaar tijdens bewerken.":"");
  }
  query.value=calcGridViewState.query;filter.value=calcGridViewState.filter;
  if(!filter.value)filter.value="all";
  query.addEventListener("input",applyFilter);filter.addEventListener("change",applyFilter);
  view.addEventListener("change",()=>{calcGridViewState.view=view.value;applyView();});
  // New line entry opens the full view without modifying its input or submitted payload.
  table.addEventListener("focusin",event=>{
    if(event.target.closest(".calc-inline-row")&&view.value!=="all"){view.value="all";calcGridViewState.view="all";applyView();}
  });
  applyView();applyFilter();
}

function bindCalcWorkbench(){
  "use strict";
  bindCalcBlocks();
  bindCalcGridView();
  document.querySelectorAll(".calc-review-toggle").forEach(input=>input.addEventListener("change",()=>input.form?.requestSubmit()));
  document.querySelectorAll(".calc-line-properties").forEach(form=>{
    const renderRule=()=>{form.querySelector("[data-rule-actual]").hidden=form.elements.rule_type.value!=="adjustable";form.querySelector("[data-rule-distribution]").hidden=form.elements.rule_type.value!=="distributed";};
    form.elements.rule_type.addEventListener("change",renderRule);renderRule();
    if(form.hasAttribute("data-properties-error")){
      const dialog=form.closest("dialog");if(dialog&&!dialog.open)dialog.showModal();
    }
  });
  const wb=document.getElementById("calc-workbench"),panel=document.getElementById("calc-elements");
  const toggle=document.getElementById("calc-toggle-elements"),pin=document.getElementById("calc-pin-elements"),popout=document.getElementById("calc-popout-elements");
  const tabs=Array.from(document.querySelectorAll("[data-calc-tab]"));
  const selectTab=name=>{for(const tab of tabs){const active=tab.dataset.calcTab===name;tab.setAttribute("aria-selected",String(active));tab.tabIndex=active?0:-1;const target=document.getElementById("panel-"+tab.dataset.calcTab);if(target)target.hidden=!active;}try{sessionStorage.setItem("brebo_calc_active_tab",name);}catch(e){}};
  tabs.forEach(tab=>tab.addEventListener("click",()=>selectTab(tab.dataset.calcTab)));
  document.getElementById("calc-check-hourly-rate")?.addEventListener("click",()=>selectTab("hours"));
  let initial="data";
  try{initial=sessionStorage.getItem("brebo_calc_active_tab")||"data";}catch(e){}
  const query=new URLSearchParams(location.search);
  if(["compare_from","compare_to","compare_page","change_id"].some(key=>query.has(key)))initial="history";
  else if(query.has("recipe_id"))initial="recipes";
  else if(query.has("ai_project"))initial="sources";
  if(location.hash){
    try{
      const target=document.getElementById(decodeURIComponent(location.hash.slice(1)));
      const sheet=target?.closest('[role="tabpanel"]');
      if(sheet)initial=sheet.id.replace(/^panel-/,"");
      else if(location.hash==="#calc-tail")initial="tail";
      else if(location.hash==="#calc-hours")initial="hours";
      else if(location.hash.startsWith("#calc-"))initial="data";
      let node=target;
      while(node){if(node.tagName==="DETAILS")node.open=true;node=node.parentElement;}
    }catch(e){}
  }
  selectTab(tabs.some(t=>t.dataset.calcTab===initial)?initial:"data");
  const returnLinks=document.querySelectorAll(".calc-return");
  if(returnLinks.length){
    let dirty=false;
    const markDirty=event=>{
      const field=event.target;
      if(field.matches?.("input:not([type=hidden]),select,textarea")&&field.form?.method.toLowerCase()==="post")dirty=true;
    };
    wb?.addEventListener("input",markDirty);
    wb?.addEventListener("change",markDirty);
    returnLinks.forEach(link=>link.addEventListener("click",event=>{
      if(dirty&&!window.confirm("Er zijn mogelijk niet-opgeslagen wijzigingen. Calculatie verlaten?"))event.preventDefault();
    }));
  }
  const safeRead=(key)=>{try{return localStorage.getItem(key);}catch(e){return null;}};
  const safeWrite=(key,value)=>{try{localStorage.setItem(key,value);}catch(e){/* Storage may be blocked; controls remain usable. */}};
  let pinned=safeRead("brebo_calc_elements_pinned")!=="false";
  let visible=safeRead("brebo_calc_elements_visible")!=="false";
  const render=()=>{if(!wb||!panel)return;panel.hidden=!visible;panel.classList.toggle("calc-pinned",pinned);panel.classList.toggle("calc-unpinned",!pinned);wb.classList.toggle("calc-elements-hidden",!visible);toggle.textContent=visible?"Elementen inklappen":"Elementen tonen";toggle.setAttribute("aria-expanded",String(visible));pin.textContent=pinned?"Elementen vastgezet":"Elementen los";pin.setAttribute("aria-pressed",String(pinned));};
  toggle?.addEventListener("click",()=>{visible=!visible;safeWrite("brebo_calc_elements_visible",String(visible));render();});
  pin?.addEventListener("click",()=>{pinned=!pinned;safeWrite("brebo_calc_elements_pinned",String(pinned));render();});
  popout?.addEventListener("click",()=>{const w=window.open("","calc-elements","width=460,height=760");if(!w){alert("Sta pop-ups toe om de elementenlijst los te openen.");return;}const title=w.document.createElement("h2");title.textContent="Elementen · Bouwkosten";const list=panel.querySelector("ul");w.document.title="BREBO · Elementen";w.document.body.append(title,w.document.importNode(list,true));});
  render();
  // Prevent adjustment fields from a different cost type being submitted.
  for(const formId of ["calc-inline-new","calc-inline-edit"]){
    const form=document.getElementById(formId);
    if(!form)continue;
    const field=name=>document.querySelector(`[form="${formId}"][name="${name}"]`)||form.querySelector(`[name="${name}"]`);
    const type=field("cost_type"),loss=field("material_loss_percent"),extra=field("extra_labor_hours");
    if(!type)continue;
    const update=()=>{
      if(loss){
        const allowed=field("component_adjustment_mode")?.value==="1"||field("combined_entry")?.value==="1"||type.value==="material";
        if(!allowed)loss.value="";
        loss.disabled=!allowed;
      }
      if(extra){
        const allowed=field("component_adjustment_mode")?.value==="1"||type.value==="labor";
        if(!allowed)extra.value="";
        extra.disabled=!allowed;
      }
    };
    type.addEventListener("change",update);
    form.addEventListener("submit",update);
    update();
  }
  // Worksheet preview only: persistence and precision remain server-side.
  for(const formId of ["calc-inline-new","calc-inline-edit"]){
    const form=document.getElementById(formId);
    if(!form)continue;
    const field=name=>document.querySelector(`[form="${formId}"][name="${name}"]`)||form.querySelector(`[name="${name}"]`);
    const amounts=["labor","material","equipment","other","subcontract"].map(kind=>field("component_"+kind));
    const total=field("component_total")||field("unit_price_eur");
    if(!total||amounts.some(field=>!field||field.disabled))continue;
    const preview=()=>{
      const values=amounts.map(input=>Number(input.value));
      const quantity=Number(field("quantity")?.value||0),rate=field("labor_hourly_rate"),norm=field("labor_norm"),hours=field("labor_hours");
      if(quantity>0&&rate?.value?.trim()&&norm&&hours){
        if(field("labor_driver")?.value==="hours"&&hours.value.trim()!=="")values[0]=Number(hours.value)*Number(rate.value)/quantity;
        else if(norm.value.trim()!=="")values[0]=Number(norm.value)*Number(rate.value);
      }
      if(field("component_adjustment_mode")?.value==="1"){
        values[1]*=1+Number(field("material_loss_percent")?.value||0)/100;
        if(quantity>0&&rate?.value?.trim())values[0]+=Number(field("extra_labor_hours")?.value||0)*Number(rate.value)/quantity;
      }
      const amount=values.reduce((sum,value)=>sum+value,0);
      total.value=Number.isFinite(amount)?amount.toLocaleString("nl-NL",{minimumFractionDigits:2,maximumFractionDigits:4}):"";
    };
    for(const input of [...amounts,field("quantity"),field("labor_hourly_rate"),field("labor_norm"),field("labor_hours"),field("material_loss_percent"),field("extra_labor_hours")])input?.addEventListener("input",()=>queueMicrotask(preview));
    field("labor_rate_code")?.addEventListener("change",()=>queueMicrotask(preview));
    preview();
  }
  // Last edited labor cell determines the calculation; no separate selector.
  for(const formId of ["calc-inline-new","calc-inline-edit"]){
    const form=document.getElementById(formId);
    if(!form)continue;
    const field=name=>document.querySelector(`[form="${formId}"][name="${name}"]`)||form.querySelector(`[name="${name}"]`);
    const discipline=field("labor_rate_code"),hourly=field("labor_hourly_rate");
    if(discipline&&hourly){
      discipline.addEventListener("change",()=>{
        const option=discipline.options[discipline.selectedIndex];
        const rate=option?option.getAttribute("data-hourly-rate"):null;
        if(rate!==null)hourly.value=rate;const refresh=field("refresh_labor_rate");if(refresh)refresh.value="1";
      });
    }
    const norm=field("labor_norm"),hours=field("labor_hours"),qty=field("quantity"),driver=field("labor_driver");
    if(!norm||!hours||!qty||!driver)continue;
    const format=n=>Number.isFinite(n)?String(Math.round((n+Number.EPSILON)*10000)/10000):"";
    const read=el=>Number(String(el.value).replace(",","."));
    const sync=()=>{
      const quantity=read(qty);
      if(!(quantity>0))return;
      if(driver.value==="hours"){
        if(hours.value.trim()!=="")norm.value=format(read(hours)/quantity);
      }else if(norm.value.trim()!==""){
        hours.value=format(read(norm)*quantity);
      }
    };
    norm.addEventListener("input",()=>{driver.value="norm";sync();});
    hours.addEventListener("input",()=>{driver.value="hours";sync();});
    qty.addEventListener("input",sync);
    form.addEventListener("submit",sync);
  }
  // Proposal selection is a prefill only. Never submit automatically or
  // associate derived work with the source element without explicit review.
  document.querySelectorAll(".calc-recipe-prefill").forEach(link=>link.addEventListener("click",event=>{
    event.preventDefault();
    const form=document.getElementById("calc-inline-new");
    const field=name=>document.querySelector("[form=calc-inline-new][name="+name+"]");
    const description=field("description"),quantity=field("quantity"),unit=field("unit");
    if(!form||!description||!quantity||!unit)return;
    const code=link.dataset.recipeCode||"";
    const amount=link.dataset.recipeQuantity||"";
    if(!/^[a-z_]+$/.test(code)||!/^[0-9]{1,6}(\.[0-9]{1,4})?$/.test(amount))return;
    if(description.value.trim()!==""&&!window.confirm("Huidige invoer vervangen door dit receptvoorstel?"))return;
    const costType=field("cost_type");
    const types={window_supply:"material",glass_supply:"material",seal:"material",install:"labor",glass_install:"labor",equipment:"equipment",transport:"other"};
    if(costType){costType.value=types[code]||"other";costType.dispatchEvent(new Event("change",{bubbles:true}));}
     for(const name of ["labor_norm","labor_hours","labor_hourly_rate","labor_rate_code","material_loss_percent","extra_labor_hours"]){
       const input=field(name);if(input)input.value="";
     }
     const driver=form.querySelector("[name=labor_driver]");if(driver)driver.value="norm";
    description.value="Receptvoorstel "+code+" (normen en prijzen controleren)";
    quantity.value=amount;
    unit.value=link.dataset.recipeUnit||"st";
    for(const name of ["building_element_id","building_element_revision","source_building_id"]){
      const source=form.querySelector("[name="+name+"]");
      if(source)source.value="";
    }
    const price=field("unit_price_eur");
    if(price)price.value="";
    for(const kind of ["labor","material","equipment","other","subcontract"]){
      const amount=field("component_"+kind);
      if(amount){amount.value="0";amount.dispatchEvent(new Event("input",{bubbles:true}));}
    }
    quantity.dispatchEvent(new Event("input",{bubbles:true}));
    document.querySelector("[data-calc-tab=data]")?.click();
    description.focus();
  }));
  // Reference codes are not building quantities: only prefill a new draft line.
  document.querySelectorAll(".calc-element-select").forEach(button=>button.addEventListener("click",event=>{
    event.preventDefault();
    const description=document.querySelector("input[form=calc-inline-new][name=description]");
    if(!description){return;}
    const selected=button.dataset.element||"";
    if(!selected){return;}
    if(description.value.trim()!==""&&!window.confirm("Bestaande omschrijving vervangen door de gekozen referentiecode?"))return;
    description.value=selected;
    const source=document.querySelector("#calc-inline-new [name=building_element_id]");
    const revision=document.querySelector("#calc-inline-new [name=building_element_revision]");
    const sourceBuilding=document.querySelector("#calc-inline-new [name=source_building_id]");
    if(source)source.value="";
    if(revision)revision.value="";
    if(sourceBuilding)sourceBuilding.value="";
    const unit=document.querySelector("input[form=calc-inline-new][name=unit]");
    const quantity=document.querySelector("input[form=calc-inline-new][name=quantity]");
    if(unit&&quantity&&button.dataset.buildingTotal==="true"&&Number(button.dataset.quantity)>0&&Number(button.dataset.quantity)<1000000){
      if(source)source.value=button.dataset.buildingId||"";
      if(sourceBuilding)sourceBuilding.value=button.dataset.sourceBuildingId||"";
      if(revision)revision.value=button.dataset.buildingRevision||"";
      unit.value=button.dataset.unit;
      quantity.value=button.dataset.quantity;
      quantity.dispatchEvent(new Event("input",{bubbles:true}));
    }
    document.querySelectorAll(".calc-element-select").forEach(link=>link.removeAttribute("aria-current"));
    button.setAttribute("aria-current","true");
    document.querySelector("[data-calc-tab=data]")?.click();
    description.focus();
  }));
  const search=document.getElementById("calc-element-search");
  const list=document.getElementById("calc-element-list");
  const status=document.getElementById("calc-element-search-status");
  if(!search||!list||!status)return;
  const items=Array.from(list.querySelectorAll("li"));
  const normalize=value=>value.toLocaleLowerCase("nl").normalize("NFD").replace(/[\u0300-\u036f]/g,"").trim();
  let openBeforeSearch=null;
  const filter=()=>{
    const query=normalize(search.value);
    if(query && openBeforeSearch===null){
      openBeforeSearch=new Set(list.querySelectorAll("details[open]"));
    }
    let groupCount=0, elementCount=0;
    for(const item of items){
      const group=item.querySelector("details");
      const groupMatch=normalize(group.querySelector("summary").textContent).includes(query);
      let visibleElements=0;
      for(const element of group.querySelectorAll(".calc-building-element")){
        const match=groupMatch || normalize(element.textContent).includes(query);
        element.hidden=!match;
        if(match)visibleElements++;
      }
      item.hidden=!groupMatch && visibleElements===0;
      if(item.hidden===false){
        groupCount++;
        elementCount+=visibleElements;
      }
      if(query)group.open=!item.hidden;
      else if(openBeforeSearch!==null)group.open=openBeforeSearch.has(group);
    }
    if(!query)openBeforeSearch=null;
    status.textContent=query?(groupCount+" groepen · "+elementCount+" bouwdelen"):"";
  };
  search.addEventListener("input",filter);
  search.addEventListener("keydown",event=>{if(event.key==="Escape"){search.value="";filter();}});
}
if(!document.body.classList.contains('calc-print-page'))bindCalcWorkbench();
function bindCalcDetails(){
  document.querySelectorAll("[data-calc-rule-dialog]").forEach(button=>button.addEventListener("click",()=>{
    const dialog=document.getElementById(button.dataset.calcRuleDialog);
    if(dialog&&!dialog.open)dialog.showModal();
  }));
  document.querySelectorAll("[data-calc-rule-close]").forEach(button=>button.addEventListener("click",()=>button.closest("dialog")?.close()));
}
if(!document.body.classList.contains('calc-print-page'))bindCalcDetails();
function bindCalcCommercialMethod(){
  const selector=document.querySelector("[data-calc-commercial-method-select]");
  if(!selector)return;
  const sync=()=>{
    document.querySelectorAll("[data-calc-commercial-for]").forEach(panel=>{
      const active=panel.dataset.calcCommercialFor===selector.value;
      panel.hidden=!active;
      // Preserve inactive values on POST so switching methods never erases
      // stored percentages; only stop browser validation of hidden inputs.
      panel.querySelectorAll("input").forEach(input=>{input.required=active;});
    });
  };
  selector.addEventListener("change",sync);
  sync();
}
if(!document.body.classList.contains('calc-print-page'))bindCalcCommercialMethod();


function bindCalcRecipes(){
  document.querySelectorAll(".calc-commercial-reset").forEach(button=>button.addEventListener("click",()=>{
    const form=button.closest("form");
    ["ak","risk","profit","margin"].forEach(name=>{if(form.elements[name])form.elements[name].value="";});
    form.requestSubmit();
  }));
  const form=document.getElementById("calc-recipe-form");
  if(!form)return;
  const body=document.getElementById("calc-recipe-lines");
  const template=document.getElementById("calc-recipe-line-template");
  const source=form.querySelector("[data-recipe-element]");
  const dwellingMode=form.querySelector("[data-dwelling-mode]");
  const dwellingFields=form.querySelector("[data-dwelling-fields]");
  const dwellingPanel=form.querySelector("[data-dwelling-panel]");
  const dwellingWarning=form.querySelector("[data-dwelling-reload-warning]");
  const syncDwellings=()=>{
    if(!dwellingMode||!dwellingFields)return;
    const active=dwellingMode.value==="selection";
    dwellingFields.hidden=!active;
    dwellingFields.querySelectorAll("input,select,textarea").forEach(field=>{field.disabled=!active;});
    if(dwellingWarning)dwellingWarning.hidden=!active||!dwellingPanel?.dataset.dwellingElement||dwellingPanel.dataset.dwellingElement==="0"||dwellingPanel.dataset.dwellingElement===source.value;
  };
  dwellingMode?.addEventListener("change",syncDwellings);
  syncDwellings();
  source.addEventListener("change",()=>{
    const option=source.options[source.selectedIndex];
    form.elements.element_revision.value=option.dataset.revision||"";
    document.getElementById("calc-recipe-source").textContent="Bronhoeveelheid: "+(option.dataset.quantity||"")+" "+(option.dataset.unit||"")+". Een ingevulde hoeveelheid geldt alleen in deze calculatie.";
    // Dimensions belong to a specific source. Never carry them to another element.
    ["width_m","height_m"].forEach(name=>{if(form.elements[name])form.elements[name].value="";});
    const geometry=form.querySelector("[data-recipe-geometry-source]");
    if(geometry)geometry.textContent="Bouwdeel gewijzigd. Laad de gecontroleerde documentmaten of vul de maatvoering opnieuw in.";
    syncDwellings();
  });
  form.addEventListener("submit",event=>{
    syncDwellings();
    const readOnly=["review_recipe_dwellings","review_recipe_geometry"].includes(event.submitter?.value);
    if(!readOnly&&dwellingMode?.value==="selection"&&dwellingWarning&&!dwellingWarning.hidden){
      event.preventDefault();dwellingPanel.open=true;dwellingWarning.scrollIntoView({block:"center"});
      return;
    }
    const limit=Number(form.dataset.maxInputVars||0);
    if(limit>0&&Array.from(new FormData(form).keys()).length+1>limit){
      event.preventDefault();
      window.alert("Dit formulier bevat te veel woningen of regels voor één opslag. Verklein de selectie of verdeel het werk over meerdere recepten. Er is niets opgeslagen.");
    }
  });
  let nextIndex=body.querySelectorAll(".calc-recipe-line").length;
  const refreshParents=()=>{
    const rows=Array.from(body.querySelectorAll(".calc-recipe-line"));
    for(const row of rows){
      const picker=row.querySelector("[data-recipe-parent]"),selected=picker.value;
      picker.replaceChildren(new Option("Kies bronregel",""));
      for(const sourceRow of rows){
        if(sourceRow===row)continue;
        const key=sourceRow.querySelector('[name$="[key]"]').value;
        const label=sourceRow.querySelector('[name$="[description]"]').value||"Naamloze regel";
        picker.add(new Option(label,key,false,selected===key));
      }
      if(selected&&!Array.from(picker.options).some(option=>option.value===selected))picker.add(new Option("Bronregel verwijderd — kies opnieuw",selected,false,true));
    }
    form.querySelectorAll("[data-dwelling-add-line]").forEach(picker=>{
      const selected=picker.value;picker.replaceChildren(new Option("Kies een receptregel",""));
      for(const row of rows){
        const key=row.querySelector('[name$="[key]"]').value;
        const label=row.querySelector('[name$="[description]"]').value||"Naamloze regel";
        picker.add(new Option(label,key,false,selected===key));
      }
      if(selected&&!Array.from(picker.options).some(option=>option.value===selected))picker.add(new Option("Regel verwijderd — kies opnieuw",selected,false,true));
    });
  };
  let draggedRow=null;
  const bindLine=row=>{
    const field=suffix=>row.querySelector(`[name$="[${suffix}]"]`);
    field("basis").addEventListener("change",()=>{
      row.querySelector("[data-recipe-parent-label]").hidden=field("basis").value!=="line";
      if(field("basis").value!=="line")field("parent_line_key").value="";
    });
    field("description").addEventListener("change",refreshParents);
    row.querySelector(".calc-recipe-up").addEventListener("click",()=>{if(row.previousElementSibling)body.insertBefore(row,row.previousElementSibling);});
    row.querySelector(".calc-recipe-down").addEventListener("click",()=>{if(row.nextElementSibling)row.nextElementSibling.after(row);});
    row.querySelector(".calc-recipe-drag").addEventListener("dragstart",event=>{draggedRow=row;event.dataTransfer.effectAllowed="move";event.dataTransfer.setData("text/plain",field("key").value);row.classList.add("calc-is-dragging");});
    row.querySelector(".calc-recipe-drag").addEventListener("dragend",()=>{row.classList.remove("calc-is-dragging");draggedRow=null;});
    row.addEventListener("dragover",event=>{if(draggedRow&&draggedRow!==row){event.preventDefault();event.dataTransfer.dropEffect="move";}});
    row.addEventListener("drop",event=>{if(draggedRow&&draggedRow!==row){event.preventDefault();body.insertBefore(draggedRow,row);}});
    row.querySelector(".calc-recipe-remove").addEventListener("click",()=>{
      if(body.querySelectorAll(".calc-recipe-line").length===1){
        field("description").focus();
        document.getElementById("calc-recipe-material-status")?.replaceChildren(document.createTextNode("Een recept heeft minimaal één regel nodig."));
        return;
      }
      row.remove();
      refreshParents();
    });
    field("cost_type").addEventListener("change",()=>{
      const type=field("cost_type").value;
      if(type==="labor")field("unit").value="uur";
      if(type!=="material"){
        ["loss_pct","package_size"].forEach(name=>{field(name).value="0";});
        field("price_basis").value="consumption_unit";
        field("supplier_article_id").value="";field("price_id").value="";
        const picker=row.querySelector("[data-recipe-catalog]");if(picker)picker.value="";
      }
      if(type!=="labor")field("rate_code").value="";
    });
    row.querySelector("[data-recipe-catalog]")?.addEventListener("change",event=>{
      const select=event.target,option=select.options[select.selectedIndex];
      const ids=select.value.split(":");
      field("supplier_article_id").value=ids[0]||"";field("price_id").value=ids[1]||"";
      if(select.value){
        field("cost_type").value="material";
        field("price_basis").value="consumption_unit";
        field("rate_code").value="";
        if(option.dataset.unit)field("unit").value=option.dataset.unit;
        if(option.dataset.cost)field("unit_cost").value=option.dataset.cost;
      }
    });
  };
  body.querySelectorAll(".calc-recipe-line").forEach(bindLine);
  document.getElementById("calc-recipe-add").addEventListener("click",()=>{
    if(body.querySelectorAll(".calc-recipe-line").length>=40)return;
    const fragment=template.content.cloneNode(true),index=String(nextIndex++);
    const key="regel_"+index+"_"+Date.now().toString(36);
    fragment.querySelectorAll("[name]").forEach(input=>{input.name=input.name.replace("__INDEX__",index);if(input.value==="__KEY__")input.value=key;});
    const row=fragment.querySelector(".calc-recipe-line");body.append(fragment);bindLine(row);refreshParents();row.querySelector('[name$="[description]"]').focus();
  });
  document.getElementById("calc-recipe-material-search")?.addEventListener("click",async event=>{
    const button=event.target,status=document.getElementById("calc-recipe-material-status");
    const url=new URL(form.action,location.href);url.searchParams.set("draft_id",form.elements.draft_id.value);url.searchParams.set("recipe_id","new");url.searchParams.set("material_q",document.getElementById("calc-recipe-material-query").value);
    button.disabled=true;status.textContent="Zoeken…";
    try{
      const response=await fetch(url,{headers:{"X-Calc-Grid":"1"}});
      if(!response.ok)throw new Error("De prijslijst kon niet worden gelezen.");
      const page=new DOMParser().parseFromString(await response.text(),"text/html");
      const options=Array.from(page.querySelector("[data-recipe-catalog]")?.options||[]).filter(option=>option.value&&option.dataset.unit);
      document.querySelectorAll("[data-recipe-catalog]").forEach(picker=>{
        const selected=picker.options[picker.selectedIndex]?.cloneNode(true);
        while(picker.options.length>1)picker.remove(1);
        if(selected?.value)picker.add(selected);
        options.forEach(option=>{if(option.value!==selected?.value)picker.add(option.cloneNode(true));});
        if(selected?.value)picker.value=selected.value;
      });
      // New lines use the same search results without another request.
      template.content.querySelectorAll("[data-recipe-catalog]").forEach(picker=>{while(picker.options.length>1)picker.remove(1);options.forEach(option=>picker.add(option.cloneNode(true)));});
      status.textContent=options.length?options.length+" gecontroleerde prijzen gevonden; kies per materiaalregel.":"Geen gecontroleerde prijzen gevonden.";
    }catch(error){status.textContent=error.message;}finally{button.disabled=false;}
  });
}
if(!document.body.classList.contains('calc-print-page'))bindCalcRecipes();

function bindCalcBlocks(){
  const panel=document.getElementById("calc-block-order");if(!panel)return;
  const filterPositions=form=>{
    const heading=form.elements.heading_id.value,positions=form.elements.before_block_key;
    for(const option of positions.options){if(!option.value)continue;option.disabled=option.dataset.headingId!==heading;option.hidden=option.disabled;}
    if(positions.selectedOptions[0]?.disabled)positions.value="";
  };
  panel.querySelectorAll("[data-block-move-form]").forEach(form=>{form.elements.heading_id.addEventListener("change",()=>filterPositions(form));filterPositions(form);});
  let dragged=null;
  panel.querySelectorAll("[data-block-key]").forEach(block=>{
    block.draggable=false;
    const handle=block.querySelector("[data-block-drag]");if(!handle)return;
    handle.draggable=true;
    handle.addEventListener("dragstart",event=>{dragged=block;event.dataTransfer.effectAllowed="move";event.dataTransfer.setData("text/plain",block.dataset.blockKey);block.classList.add("calc-is-dragging");});
    handle.addEventListener("dragend",()=>{block.classList.remove("calc-is-dragging");panel.querySelectorAll(".calc-block-target").forEach(target=>target.classList.remove("calc-block-target"));dragged=null;});
  });
  const targetFor=event=>{
    const end=event.target.closest("[data-block-end]");if(end&&panel.contains(end))return {node:end,heading:end.dataset.headingId,before:""};
    const row=event.target.closest("[data-block-key]"),list=row?.closest("[data-block-list]");
    if(row&&list&&row!==dragged&&panel.contains(list))return {node:row,heading:list.dataset.headingId,before:row.dataset.blockKey};
    const empty=event.target.closest("[data-block-list]");if(empty&&panel.contains(empty)&&!empty.querySelector("[data-block-key]"))return {node:empty,heading:empty.dataset.headingId,before:""};
    return null;
  };
  panel.addEventListener("dragover",event=>{const target=targetFor(event);if(!dragged||!target)return;event.preventDefault();event.dataTransfer.dropEffect="move";panel.querySelectorAll(".calc-block-target").forEach(node=>node.classList.remove("calc-block-target"));target.node.classList.add("calc-block-target");});
  panel.addEventListener("drop",event=>{
    const target=targetFor(event);if(!dragged||!target)return;event.preventDefault();
    const form=dragged.querySelector("[data-block-move-form]");if(!form)return;
    form.elements.heading_id.value=target.heading;filterPositions(form);form.elements.before_block_key.value=target.before;
    panel.querySelector("#calc-block-order-status").textContent="Blok verplaatsen…";
    form.requestSubmit();
  });
}

/* Delegated events also work after the existing inline grid refresh. */
document.addEventListener("click",event=>{
  const recipeToggle=event.target.closest("[data-calc-recipe-toggle]");
  if(recipeToggle){
    const table=recipeToggle.closest("table");
    const expanded=recipeToggle.getAttribute("aria-expanded")==="true";
    recipeToggle.setAttribute("aria-expanded",String(!expanded));
    recipeToggle.textContent=expanded?"▸":"▾";
    table?.querySelectorAll("[data-calc-recipe-member]").forEach(row=>{
      if(row.dataset.calcRecipeMember===recipeToggle.dataset.calcRecipeToggle)row.classList.toggle("calc-recipe-folded",expanded);
    });
    return;
  }
  const toggle=event.target.closest("[data-calc-heading-toggle]");
  if(toggle){
    const table=toggle.closest("table");
    const expanded=toggle.getAttribute("aria-expanded")==="true";
    toggle.setAttribute("aria-expanded",String(!expanded));
    toggle.textContent=expanded?"▸":"▾";
    const folded=new Set(Array.from(table.querySelectorAll('[data-calc-heading-toggle][aria-expanded="false"]'),button=>button.dataset.calcHeadingToggle));
    table.querySelectorAll("[data-calc-heading-path]").forEach(row=>{
      row.classList.toggle("calc-heading-folded",row.dataset.calcHeadingPath.split(" ").some(id=>folded.has(id)));
    });
    return;
  }
  const add=event.target.closest("[data-calc-add-paragraph]");
  if(add){
    const panel=document.getElementById("calc-headings");
    const form=panel?.querySelector(".calc-heading-create");
    if(!form||!form.elements.parent_heading_id)return;
    document.querySelector('[data-calc-tab="structure"]')?.click();
    panel.open=true;
    form.elements.parent_heading_id.value=add.dataset.calcAddParagraph;
    form.elements.heading_code.focus();
    form.scrollIntoView({block:"nearest"});
  }
});

document.addEventListener("click",event=>{
  const add=event.target.closest("[data-calc-add-line]");
  if(!add)return;
  const form=document.getElementById("calc-inline-new");
  const select=form?.elements.new_heading_id;
  if(!select)return;
  select.value=add.dataset.calcAddLine;
  form.elements.description.focus();
  select.scrollIntoView({block:"nearest"});
});

/* Print selections only affect the current preview. Monetary totals are server-rendered and immutable. */
function bindCalcPrintPreview(){
  const controls=document.querySelectorAll("[data-print-section-control],[data-print-recipe-control],[data-print-line-control],[data-print-column-control]");
  if(!controls.length)return;
  const refresh=()=>{
    const checked=(attribute)=>new Map(Array.from(document.querySelectorAll("["+attribute+"]"),input=>[input.getAttribute(attribute),input.checked]));
    const sections=checked("data-print-section-control"),recipes=checked("data-print-recipe-control"),lines=checked("data-print-line-control"),columns=checked("data-print-column-control");
    document.querySelectorAll("[data-print-section]").forEach(row=>{
      const sectionVisible=sections.get(row.dataset.printSection)!==false;
      const recipeVisible=recipes.get(row.dataset.printRecipe)!==false;
      const lineVisible=lines.get(row.dataset.printLine)!==false;
      row.hidden=!(sectionVisible&&recipeVisible&&lineVisible);
    });
    document.querySelectorAll("[data-print-column]").forEach(cell=>{cell.hidden=columns.get(cell.dataset.printColumn)===false;});
  };
  controls.forEach(control=>control.addEventListener("change",refresh));
  document.querySelector("[data-calc-print-now]")?.addEventListener("click",()=>window.print());
  refresh();
}
if(document.body.classList.contains("calc-print-page"))bindCalcPrintPreview();
