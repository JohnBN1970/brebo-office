"""Exercise the workbench scripts under their declared CSP in a Chromium fixture."""
import html
from functools import partial
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
from threading import Thread

source = Path("office-independent/public/office-calc-crm-workbench.php").read_text()
policy = re.search(r'header\("Content-Security-Policy: ([^"]*script-src[^"]*)"\)', source)[1]
nonce = "fixtureNonce0123456789"
policy = policy.replace("{$scriptNonce}", nonce)
script_names = ['office-calc-workbench.js', 'office-calc-grid.js']
assert all(f'src="/office-test/assets/{name}"' in source for name in script_names)
assert '<style>' not in source and '<script>' not in source
scripts = [f'<script nonce="{nonce}" src="{name}" defer></script>' for name in script_names]
rate_options = [line for line in source.splitlines() if "foreach($laborRates as $rate)" in line and "$rateOptions" in line]
assert len(rate_options) == 2 and all("data-hourly-rate" in line for line in rate_options)

fixture = """
<button id="calc-toggle-elements"></button><button id="calc-pin-elements"></button>
<div id="calc-workbench" class="workbench"><aside id="calc-elements" class="element-tree"></aside><div>Werkblad</div></div>
<button data-calc-tab="data"></button><button data-calc-tab="hours"></button><button data-calc-tab="structure"></button>\n<div id="panel-data"></div><div id="panel-hours" hidden></div><div id="panel-structure" hidden></div>
<div class="calc-collapsible-line"><button data-calc-rule-dialog="detail">Instellingen</button></div><dialog id="detail" class="calc-rule-dialog"><button data-calc-rule-close>Sluiten</button></dialog>
<table><tbody><tr data-calc-heading-path=""><th><button data-calc-heading-toggle="10" aria-expanded="true">Paragraaf</button></th></tr>
<tr id="recipe-header" data-calc-heading-path="10"><th><button data-calc-recipe-toggle="recipe-1" aria-expanded="true">Recept</button></th></tr>
<tr id="recipe-child" data-calc-heading-path="10" data-calc-recipe-member="recipe-1"><td>Arbeid</td></tr>
<tr id="recipe-loose" data-calc-heading-path="10"><td>Losse regel</td></tr></tbody></table>
<input id="calc-element-search"><span id="calc-element-search-status"></span>
<ul id="calc-element-list"><li><details><summary>31 Buitenwandopeningen</summary>
<a class="calc-building-element">Kunststof kozijnen</a><a class="calc-building-element">Houten kozijnen</a>
</details></li><li><details open><summary>27 Daken</summary></details></li></ul>
<form id="calc-inline-new"><input type="hidden" name="component_adjustment_mode" value="1"><input name="labor_driver" value="hours"><input name="building_element_id" value="99"><input name="building_element_revision" value="2"><input name="source_building_id" value="17"></form>\n<a class="calc-recipe-prefill" href="#calc-inline-new" data-recipe-code="install" data-recipe-quantity="2.1250" data-recipe-unit="st">Voorbereiden</a>\n<input form="calc-inline-new" name="description"><input form="calc-inline-new" name="unit"><select form="calc-inline-new" name="cost_type"><option value="material">Material</option><option value="labor">Labor</option></select><input form="calc-inline-new" name="unit_price_eur" value="12"><input form="calc-inline-new" name="material_loss_percent" value="5"><input form="calc-inline-new" name="extra_labor_hours" value="3">\n<select form="calc-inline-new" name="labor_rate_code"><option></option><option data-hourly-rate="52.50">Glaszetter</option></select>
<input form="calc-inline-new" name="labor_hourly_rate"><input form="calc-inline-new" name="labor_norm"><input form="calc-inline-new" name="labor_hours"><input form="calc-inline-new" name="quantity" value="3">
<form class="calc-line-properties"><div class="calc-fields"><select name="rule_type"><option value="normal">Normaal</option><option value="adjustable">Verrekenbaar</option><option value="distributed">Verdisconterend</option></select><label data-rule-actual hidden>Werkelijke hoeveelheid<input name="actual_quantity"></label><fieldset data-rule-distribution hidden>Verdeling</fieldset></div></form>
<div class="calc-recipe-line"><label data-recipe-parent-label hidden>Afhankelijke bronregel</label></div>
<section id="calc-theme-samples">
<aside class="element-tree"><h2 id="theme-tree-title">Elementen</h2><a id="theme-tree-link" class="calc-element-select">Buitenwandopeningen</a></aside>
<form class="calc-comparison-form"><label id="theme-form-label">Van<select id="theme-form-select"><option>Vastgelegde revisie</option></select></label></form>
<table><tbody><tr><td>Arbeid</td><td>720,00</td></tr><tr><td>Materiaal</td><td id="theme-even-cell">350,00</td></tr></tbody></table>
<div class="table-scroll"><table><tbody><tr><td id="theme-first-cell">1</td><td id="theme-sticky-cell">Montage</td><td>720,00</td></tr>
<tr class="calc-collapsible-line calc-line-reviewed"><td>2</td><td id="theme-reviewed">Gecontroleerd</td></tr>
<tr class="calc-collapsible-line calc-line-excluded"><td>3</td><td id="theme-excluded">Optie</td></tr></tbody></table></div>
<button id="theme-secondary-button" class="calc-secondary-button">Herstellen</button>
<p id="theme-alert" class="calc-alert">Historische percentages ontbreken.</p>
<div class="calc-order-block"><strong id="theme-block-title">Compleet receptblok</strong></div>
<form id="calc-recipe-form" data-max-input-vars="1000"><select data-recipe-element name="element_id"><option value="19" data-revision="2" data-quantity="16" data-unit="st">Bron A</option><option value="20" data-revision="3" data-quantity="8" data-unit="st">Bron B</option></select><input name="element_revision" value="2"><input name="width_m" value="1.2"><input name="height_m" value="1.5"><p id="calc-recipe-source">Bron A</p><span data-recipe-geometry-source>Gecontroleerde maten</span>
<details class="calc-dwelling-panel" data-dwelling-panel data-dwelling-element="19"><summary>Woningen</summary><select name="dwelling_application[mode]" data-dwelling-mode><option value="source">Bron</option><option value="selection">Woningen</option></select><p class="calc-dwelling-warning calc-alert" data-dwelling-reload-warning hidden>Laad het nieuwe bouwdeel</p><div data-dwelling-fields hidden><input name="dwelling_application[quantity_per_dwelling]" value="2"><input name="dwelling_application[objects][1][quantity]" value="0"><input name="dwelling_application[objects][2][quantity]" value=""></div></details><table><tbody id="calc-recipe-lines"></tbody></table><template id="calc-recipe-line-template"></template><button id="calc-recipe-add" type="button">Regel</button><button id="dwelling-save" type="submit">Opslaan</button><button id="dwelling-load" name="action" value="review_recipe_dwellings" type="submit" formnovalidate>Laden</button></form>
<table class="calc-document-review"><tbody><tr><td><input id="theme-document-input" value="16"></td></tr></tbody></table>
<section class="calc-ai-panel"><label id="theme-ai-label">Beoordeling<textarea>Bron gecontroleerd</textarea></label></section>
</section>
<div id="print-fixture"><input type="checkbox" data-print-section-control="s1" checked><input type="checkbox" data-print-recipe-control="s1-r1" checked><input type="checkbox" data-print-line-control="l1" checked><input type="checkbox" data-print-column-control="labor" checked>
<p id="print-fixed-total">190.22345678</p><table><tbody><tr id="print-recipe" data-print-section="s1"><td>Recept</td></tr><tr id="print-line" data-print-section="s1" data-print-recipe="s1-r1" data-print-line="l1"><td>Arbeid</td><td data-print-column="labor">120</td></tr><tr id="print-other" data-print-section="s1"><td>Losse regel</td></tr></tbody></table></div>
<script>window.unapprovedScriptRan=true</script><output></output><input form="calc-inline-new" type="number" name="component_labor" value="0"><input form="calc-inline-new" type="number" name="component_material" value="0"><input form="calc-inline-new" type="number" name="component_equipment" value="0"><input form="calc-inline-new" type="number" name="component_other" value="0"><input form="calc-inline-new" type="number" name="component_subcontract" value="0"><output id="mixed-preview" form="calc-inline-new" name="component_total"></output>
"""

# Use the actual 21-column PHP contract rather than inventing a second grid schema.
grid_headers = re.search(r'<div class="grid-toolbar">.*?<thead><tr>(.*?)</tr></thead>', source)[1]
def fixture_line(key, description, rule, checked, path, recipe=""):
    metadata = f'<form class="calc-line-properties"><select name="rule_type"><option value="{rule}">{rule}</option></select><span data-rule-actual></span><span data-rule-distribution></span></form>'
    cells = [key, description, "Materiaal", "2,1250", "m²", "0,0000", "1,0000", "2,1250", "MONT", "52,5000",
             "€ 10,00", "€ 20,00", "€ 0,00", "€ 0,00", "€ 0,00", "€ 15,00", "€ 30,00",
             "Eigen prijslijst", "21%", f'<input class="calc-review-toggle" type="checkbox" {checked}>', metadata]
    return (f'<tr class="calc-collapsible-line" id="view-{key}" data-calc-row="{key}" data-calc-heading-path="{path}" data-calc-recipe-member="{recipe}">'
            + "".join(f"<td>{cell}</td>" for cell in cells) + "</tr>")
view_grid = ('<div class="gridlayout"><section><div class="grid-toolbar">Calculatieregels</div><div class="table-scroll"><table id="view-table"><thead><tr>'
             + grid_headers + '</tr></thead><tbody>'
             + '<tr class="calc-heading-row" id="view-chapter" data-calc-heading-path=""><th colspan="16"><button data-calc-heading-toggle="20" aria-expanded="true">▾</button><strong>20 Gevels</strong></th><td colspan="5" id="view-total">€ 60,00</td></tr>'
             + '<tr class="calc-heading-row" id="view-paragraph" data-calc-heading-path="20"><th colspan="16"><button data-calc-heading-toggle="21" aria-expanded="true">▾</button><strong>21 Bétonherstel</strong></th><td colspan="5">€ 60,00</td></tr>'
             + '<tr class="calc-recipe-grid-row" id="view-recipe" data-calc-heading-path="20 21"><th colspan="16"><button data-calc-recipe-toggle="v-recipe" aria-expanded="true">▾</button><strong>Herstelrecept</strong></th><td>€ 30,00</td><td colspan="4"></td></tr>'
             + fixture_line("1", "Wapening vrijmaken", "normal", "checked", "20 21", "v-recipe")
             + fixture_line("2", "Notitie: ondergrond controleren", "note", "", "20 21")
             + fixture_line("3", "Verdisconteerde toeslag", "distributed", "", "")
             + '<tr class="calc-inline-row" id="view-new"><td>+</td><td><input id="view-input" value="Ongeslagen invoer"></td><td colspan="19">Nieuwe regel</td></tr>'
             + '</tbody></table></div></section></div>')
# Keep existing fixture selectors unambiguous: place the real-grid clone last.
fixture = fixture.replace('<div id="panel-data"></div>', '') + '<div id="panel-data">' + view_grid + '</div>'

checks = """
const find = selector => document.querySelector(selector);
find('#calc-toggle-elements').click();
const collapsed = find('#calc-elements').hidden && find('#calc-workbench').classList.contains('calc-elements-hidden')
    && getComputedStyle(find('#calc-workbench')).gridTemplateColumns.split(' ').length === 1;
find('#calc-toggle-elements').click();
const expanded = !find('#calc-elements').hidden && !find('#calc-workbench').classList.contains('calc-elements-hidden');
find('[data-calc-tab="structure"]').click();
const structureVisible = !find('#panel-structure').hidden && find('#panel-data').hidden;
find('[data-calc-tab="hours"]').click();
const structureClosed = find('#panel-structure').hidden;
find('[data-calc-rule-dialog]').click();
const ruleDialogOpened = find('#detail').open;
find('[data-calc-rule-close]').click();
const ruleDialogClosed = !find('#detail').open;
bindCalcPrintPreview();
const setPrint=(selector,value)=>{const control=find(selector);control.checked=value;control.dispatchEvent(new Event('change'));};
setPrint('[data-print-recipe-control]',false);
const recipePrintHidden=find('#print-line').hidden&&!find('#print-recipe').hidden&&!find('#print-other').hidden;
setPrint('[data-print-section-control]',false);
const sectionPrintHidden=find('#print-recipe').hidden&&find('#print-other').hidden;
setPrint('[data-print-section-control]',true);
setPrint('[data-print-recipe-control]',true);
setPrint('[data-print-line-control]',false);
const linePrintHidden=find('#print-line').hidden&&!find('#print-other').hidden;
setPrint('[data-print-line-control]',true);
setPrint('[data-print-column-control]',false);
const columnPrintHidden=find('[data-print-column="labor"]').hidden&&!find('#print-line').hidden;
const printTotalUnchanged=find('#print-fixed-total').textContent==='190.22345678';
find('[data-calc-recipe-toggle]').click();
const recipeFolded = find('#recipe-child').classList.contains('calc-recipe-folded') && !find('#recipe-loose').classList.contains('calc-recipe-folded');
find('[data-calc-heading-toggle]').click();
const parentFolded = find('#recipe-header').classList.contains('calc-heading-folded') && find('#recipe-loose').classList.contains('calc-heading-folded');
find('[data-calc-heading-toggle]').click();
const childStillFolded = !find('#recipe-header').classList.contains('calc-heading-folded') && find('#recipe-child').classList.contains('calc-recipe-folded');
find('[data-calc-recipe-toggle]').click();
const recipeRestored = !find('#recipe-child').classList.contains('calc-recipe-folded');
const rate = find('select');
rate.selectedIndex = 1;
rate.dispatchEvent(new Event('change'));
const norm = find('[name=labor_norm]');
norm.value = '1.5';
norm.dispatchEvent(new Event('input'));
const search = find('#calc-element-search');
const groups = document.querySelectorAll('details');
const elements = document.querySelectorAll('.calc-building-element');
const filter = value => { search.value = value; search.dispatchEvent(new Event('input')); };
filter('KÚNSTSTOF');
const childMatch = groups[0].open && !elements[0].hidden && elements[1].hidden && groups[1].parentNode.hidden;
filter('31');
const groupMatch = !elements[0].hidden && !elements[1].hidden;
filter('onbekend');
const noMatch = groups[0].parentNode.hidden && groups[1].parentNode.hidden;
search.dispatchEvent(new KeyboardEvent('keydown', {key:'Escape'}));
const restored = !groups[0].open && groups[1].open && !groups[0].parentNode.hidden && !elements[1].hidden;
const previousHours = find('[name=labor_hours]').value === '4.5';
find('.calc-recipe-prefill').click();
const prefillSafe = find('[name=description]').value.includes('Receptvoorstel install')
    && find('[name=quantity]').value === '2.1250' && find('[name=cost_type]').value === 'labor'
    && find('[name=labor_norm]').value === '' && find('[name=labor_hours]').value === ''
    && find('[name=labor_hourly_rate]').value === '' && find('[name=labor_rate_code]').value === ''
    && find('[name=material_loss_percent]').value === '' && find('[name=extra_labor_hours]').value === ''
    && find('[name=labor_driver]').value === 'norm' && find('[name=building_element_id]').value === ''
    && find('[name=building_element_revision]').value === '' && find('[name=source_building_id]').value === ''
    && find('[name=unit_price_eur]').value === '';
const rule = find('[name=rule_type]'), actual = find('[data-rule-actual]'), distribution = find('[data-rule-distribution]');
const normalFieldsHidden = getComputedStyle(actual).display === 'none' && getComputedStyle(distribution).display === 'none';
rule.value = 'adjustable'; rule.dispatchEvent(new Event('change'));
const actualFieldVisible = getComputedStyle(actual).display !== 'none' && getComputedStyle(distribution).display === 'none';
rule.value = 'distributed'; rule.dispatchEvent(new Event('change'));
const distributionFieldVisible = getComputedStyle(actual).display === 'none' && getComputedStyle(distribution).display !== 'none';
const parentFieldHidden = getComputedStyle(find('[data-recipe-parent-label]')).display === 'none';
const recipeForm=find('#calc-recipe-form'), dwellingMode=find('[data-dwelling-mode]'), dwellingFields=find('[data-dwelling-fields]');
const inactiveDwellingsExcluded=dwellingFields.hidden&&!new FormData(recipeForm).has('dwelling_application[quantity_per_dwelling]');
dwellingMode.value='selection';dwellingMode.dispatchEvent(new Event('change'));
const dwellingValues=new FormData(recipeForm);
const dwellingZeroPreserved=!dwellingFields.hidden&&dwellingValues.get('dwelling_application[objects][1][quantity]')==='0'&&dwellingValues.get('dwelling_application[objects][2][quantity]')==='';
const recipeSource=find('[data-recipe-element]');recipeSource.value='20';recipeSource.dispatchEvent(new Event('change'));
const staleGeometryCleared=recipeForm.elements.width_m.value===''&&recipeForm.elements.height_m.value===''&&recipeForm.elements.element_revision.value==='3';
const sourceWarningVisible=!find('[data-dwelling-reload-warning]').hidden;
const submitAllowed=button=>recipeForm.dispatchEvent(new SubmitEvent('submit',{submitter:button,cancelable:true}));
const changedDwellingSourceBlocked=!submitAllowed(find('#dwelling-save'))&&submitAllowed(find('#dwelling-load'));
dwellingMode.value='source';dwellingMode.dispatchEvent(new Event('change'));
const normalSourceRestored=find('[data-dwelling-reload-warning]').hidden&&submitAllowed(find('#dwelling-save'))&&!new FormData(recipeForm).has('dwelling_application[objects][1][quantity]');
const originalAlert=window.alert;let formLimitMessage='';window.alert=message=>{formLimitMessage=message;};recipeForm.dataset.maxInputVars='2';
const oversizedFormBlocked=!submitAllowed(find('#dwelling-save'))&&formLimitMessage.includes('niets opgeslagen');
window.alert=originalAlert;recipeForm.dataset.maxInputVars='1000';
// Reproduce the actual shared Office theme, including striped cells and sticky columns.
// The live regression was light text on hardcoded white calculation surfaces.
const rgb = value => (value.match(/[0-9.]+/g) || []).map(Number);
const luminance = colour => colour.slice(0,3).map(v => {v /= 255; return v <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4;}).reduce((n,v,i) => n + v * [.2126,.7152,.0722][i],0);
const background = element => {
    for (let node=element; node; node=node.parentElement) {
        const colour=rgb(getComputedStyle(node).backgroundColor);
        if (colour.length===3 || colour[3]===1) return colour;
    }
    return [255,255,255];
};
const themeSamples=['theme-tree-title','theme-tree-link','theme-form-label','theme-form-select','theme-even-cell','theme-first-cell','theme-sticky-cell','theme-reviewed','theme-excluded','theme-secondary-button','theme-alert','theme-block-title','theme-document-input','theme-ai-label'];
const themeFailures=[];
for (const theme of ['day','night']) {
    document.documentElement.dataset.officeTheme=theme;
    for (const id of themeSamples) {
        const element=document.getElementById(id), foreground=luminance(rgb(getComputedStyle(element).color)), surface=luminance(background(element));
        const contrast=(Math.max(foreground,surface)+.05)/(Math.min(foreground,surface)+.05);
        if (contrast<4.5) themeFailures.push({theme,id,contrast});
    }
}
const themeReadable=themeFailures.length===0;

const viewControls=find('.calc-grid-views');
const viewSelect=viewControls.querySelector('select');
const viewFilter=viewControls.querySelectorAll('select')[1];
const viewSearch=viewControls.querySelector('input[type=search]');
const viewButton=label=>Array.from(viewControls.querySelectorAll('button')).find(b=>b.textContent===label);
const viewVisible=id=>getComputedStyle(find('#view-'+id)).display!=='none';
const viewHeader=find('#view-table thead tr');
const viewColumns=()=>Array.from(viewHeader.cells).filter(c=>getComputedStyle(c).display!=='none').map(c=>c.textContent.trim());
const viewChange=(value)=>{viewSelect.value=value;viewSelect.dispatchEvent(new Event('change'));};
const viewType=(value)=>{viewFilter.value=value;viewFilter.dispatchEvent(new Event('change'));};
const viewFind=(value)=>{viewSearch.value=value;viewSearch.dispatchEvent(new Event('input'));};
viewChange('labor');
const laborView=viewColumns().includes('Uren')&&viewColumns().includes('Loon')&&!viewColumns().includes('Materiaal')&&viewColumns().includes('Subtotaal')
    && find('#view-chapter th').colSpan+find('#view-total').colSpan===viewColumns().length;
viewChange('review');
const reviewView=viewColumns().includes('Btw')&&viewColumns().includes('Controle')&&!viewColumns().includes('Norm');
viewChange('estimate');
const estimateView=viewColumns().includes('Kosten/eh')&&viewColumns().includes('Actie')&&!viewColumns().includes('Tarief');
viewChange('costs');
const costView=viewColumns().includes('Materiaal')&&viewColumns().includes('Materieel')&&!viewColumns().includes('Uren')
    && find('#view-recipe th').colSpan+find('#view-recipe td:last-child').colSpan+1===viewColumns().length;
viewButton('Alles inklappen').click();
const viewFolded=!viewVisible('1')&&!viewVisible('2')&&viewVisible('new');
viewFind('betonherstel wapening');
const foundFolded=viewVisible('1')&&viewVisible('chapter')&&viewVisible('paragraph')&&viewVisible('recipe')&&!viewVisible('2')&&!viewVisible('3')&&viewVisible('new')
    && viewControls.querySelector('[role=status]').textContent.includes('1 van 3');
viewButton('Filters wissen').click();
const foldRestored=!viewVisible('1')&&!viewVisible('2');
viewButton('Alles uitklappen').click();
viewType('rule:note');
const noteFilter=viewVisible('2')&&!viewVisible('1')&&!viewVisible('3')&&viewVisible('paragraph')&&!viewVisible('recipe');
viewType('rule:distributed');
const distributedFilter=viewVisible('3')&&!viewVisible('chapter')&&!viewVisible('2');
viewType('unchecked');
const uncheckedFilter=!viewVisible('1')&&viewVisible('2')&&viewVisible('3');
viewFind('does-not-exist');
const zeroFilter=!viewVisible('1')&&!viewVisible('2')&&!viewVisible('3')&&viewVisible('new')&&viewControls.querySelector('[role=status]').textContent.includes('0 van 3');
viewButton('Filters wissen').click();
find('#view-input').focus();
const preservedEntry=viewColumns().length===21&&find('#view-input').value==='Ongeslagen invoer'&&find('#view-total').textContent==='€ 60,00'
    && find('#view-chapter th').colSpan===16&&find('#view-total').colSpan===5&&find('#view-1 td:nth-child(4)').textContent==='2,1250';
const gridViewPass=laborView&&reviewView&&estimateView&&costView&&viewFolded&&foundFolded&&foldRestored&&noteFilter&&distributedFilter&&uncheckedFilter&&zeroFilter&&preservedEntry;

for(const [kind,value] of Object.entries({labor:'125',material:'450',equipment:'25',other:'10',subcontract:'5'})){
    const input=find('[name=component_'+kind+']');
    input.value=value;
    input.dispatchEvent(new Event('input'));
}
queueMicrotask(()=>{
const mixedPreview=find('#mixed-preview').value==='615,00';
for(const [name,value] of Object.entries({quantity:'10',labor_hourly_rate:'50',labor_norm:'2.5',material_loss_percent:'10',extra_labor_hours:'5'})){
    const input=find('[name='+name+']');input.value=value;input.dispatchEvent(new Event('input'));
}
queueMicrotask(()=>{
const correctionPreview=find('#mixed-preview').value==='685,00'&&find('[name=labor_hours]').value==='25';
if (gridViewPass && mixedPreview && correctionPreview && collapsed && expanded && childMatch && groupMatch && noMatch && restored && previousHours && prefillSafe && normalFieldsHidden && actualFieldVisible && distributionFieldVisible && parentFieldHidden && inactiveDwellingsExcluded && dwellingZeroPreserved && staleGeometryCleared && sourceWarningVisible && changedDwellingSourceBlocked && normalSourceRestored && oversizedFormBlocked && themeReadable && !window.unapprovedScriptRan && find('#panel-hours').hidden && !find('#panel-data').hidden
    && ruleDialogOpened && ruleDialogClosed && structureVisible && structureClosed && recipeFolded && parentFolded && childStillFolded && recipeRestored && recipePrintHidden && sectionPrintHidden && linePrintHidden && columnPrintHidden && printTotalUnchanged) {
    find('output').textContent = 'PASS';
} else {
    find('output').textContent = JSON.stringify({gridViewPass,laborView,reviewView,estimateView,costView,viewFolded,foundFolded,foldRestored,noteFilter,distributedFilter,uncheckedFilter,zeroFilter,preservedEntry,collapsed,expanded,childMatch,groupMatch,noMatch,restored,previousHours,prefillSafe,normalFieldsHidden,actualFieldVisible,distributionFieldVisible,parentFieldHidden,inactiveDwellingsExcluded,dwellingZeroPreserved,staleGeometryCleared,sourceWarningVisible,changedDwellingSourceBlocked,normalSourceRestored,oversizedFormBlocked,themeFailures,mixedPreview,correctionPreview});
}
});
});
"""
browser = shutil.which("google-chrome") or shutil.which("chromium")
if browser is None:
    raise RuntimeError('Chromium is required for workbench browser acceptance')
with tempfile.TemporaryDirectory() as tmp:
    page = Path(tmp) / "workbench.html"
    for name in script_names:
        (Path(tmp) / name).write_text(Path('office-independent/public', name).read_text())
    for stylesheet in ['office-calculation.css','office-navigation.css','office-theme.css']:
        (Path(tmp) / stylesheet).write_text(Path('office-independent/resources', stylesheet).read_text())
    page.write_text('<meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="' + html.escape(policy) + '">' +
                    '<link rel="stylesheet" href="office-calculation.css"><link rel="stylesheet" href="office-navigation.css"><link rel="stylesheet" href="office-theme.css"><body class="office-ui"><main>' + fixture + '</main>' + "".join(scripts) +
                    f'<script nonce="{nonce}">window.addEventListener("load",()=>{{{checks}}});</script>')
    class QuietHandler(SimpleHTTPRequestHandler):
        def log_message(self, *_):
            pass
    server = ThreadingHTTPServer(('127.0.0.1', 0), partial(QuietHandler, directory=tmp))
    Thread(target=server.serve_forever, daemon=True).start()
    command = [browser, "--headless", "--disable-gpu", "--dump-dom", "--user-data-dir=" + tmp + "/profile",
               f'http://127.0.0.1:{server.server_port}/workbench.html']
    if os.getuid() == 0:
        command.insert(1, "--no-sandbox")
    # A fresh CI browser can take longer than 30 seconds to start.
    # Keep the functional assertion mandatory and report browser diagnostics.
    try:
        result = subprocess.run(command, capture_output=True, text=True, timeout=90, check=True)
    except subprocess.TimeoutExpired as exc:
        raise RuntimeError(f"Chromium fixture timed out after 90 seconds: {exc.stderr!r}") from exc
    except subprocess.CalledProcessError as exc:
        raise RuntimeError(f"Chromium fixture failed: {exc.stderr}") from exc
    finally:
        server.shutdown()
        server.server_close()
    assert "<output>PASS</output>" in result.stdout, "Workbench controls or script policy regression: " + str(re.findall(r'<output>(.*?)</output>', result.stdout))
print("CALC_WORKBENCH_BROWSER=PASS")
print("CALC_WORKBENCH_DAY_NIGHT_CONTRAST=PASS")
print("CALC_WORKBENCH_DWELLING_AND_DOCUMENT_CONTROLS=PASS")

print("CALC_WORKBENCH_GRID_VIEWS_AND_FILTERS=PASS")
