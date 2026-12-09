"""Exercise the workbench scripts under their declared CSP in a Chromium fixture."""
import html
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

source = Path("office-independent/public/office-calc-crm-workbench.php").read_text()
policy = re.search(r'header\("Content-Security-Policy: ([^"]*script-src[^"]*)"\)', source)[1]
nonce = "fixtureNonce0123456789"
policy = policy.replace("{$scriptNonce}", nonce)
scripts = re.findall(r'<script[^>]*>.*?</script>', source, re.S)
assert len(scripts) == 3
assert "readfile(__DIR__.'/office-calc-grid.js')" in scripts[2]
scripts[2] = f'<script nonce="{nonce}">' + Path("office-independent/public/office-calc-grid.js").read_text() + '</script>'
scripts = [s.replace("""'.$scriptNonce.'""", nonce).replace("\\\\", "\\") for s in scripts]
rate_options = [line for line in source.splitlines() if "foreach($laborRates as $rate)" in line and "$rateOptions" in line]
assert len(rate_options) == 2 and all("data-hourly-rate" in line for line in rate_options)

fixture = """
<button data-calc-tab="data"></button><button data-calc-tab="hours"></button>
<div id="panel-data"></div><div id="panel-hours" hidden></div>
<div class="calc-collapsible-line"><button class="calc-line-toggle" aria-controls="detail" aria-expanded="false"></button></div><div id="detail" hidden></div>
<input id="calc-element-search"><span id="calc-element-search-status"></span>
<ul id="calc-element-list"><li><details><summary>31 Buitenwandopeningen</summary>
<a class="calc-building-element">Kunststof kozijnen</a><a class="calc-building-element">Houten kozijnen</a>
</details></li><li><details open><summary>27 Daken</summary></details></li></ul>
<form id="calc-inline-new"><input name="labor_driver" value="hours"><input name="building_element_id" value="99"><input name="building_element_revision" value="2"><input name="source_building_id" value="17"></form>\n<a class="calc-recipe-prefill" href="#calc-inline-new" data-recipe-code="install" data-recipe-quantity="2.1250" data-recipe-unit="st">Voorbereiden</a>\n<input form="calc-inline-new" name="description"><input form="calc-inline-new" name="unit"><select form="calc-inline-new" name="cost_type"><option value="material">Material</option><option value="labor">Labor</option></select><input form="calc-inline-new" name="unit_price_eur" value="12"><input form="calc-inline-new" name="material_loss_percent" value="5"><input form="calc-inline-new" name="extra_labor_hours" value="3">\n<select form="calc-inline-new" name="labor_rate_code"><option></option><option data-hourly-rate="52.50">Glaszetter</option></select>
<input form="calc-inline-new" name="labor_hourly_rate"><input form="calc-inline-new" name="labor_norm"><input form="calc-inline-new" name="labor_hours"><input form="calc-inline-new" name="quantity" value="3">
<script>window.unapprovedScriptRan=true</script><output></output>
"""
checks = """
const find = selector => document.querySelector(selector);
find('[data-calc-tab="hours"]').click();
find('.calc-line-toggle').click();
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
if (childMatch && groupMatch && noMatch && restored && previousHours && prefillSafe && !window.unapprovedScriptRan && find('#panel-hours').hidden && !find('#panel-data').hidden
    && !find('#detail').hidden) {
    find('output').textContent = 'PASS';
}
"""
browser = shutil.which("google-chrome") or shutil.which("chromium")
with tempfile.TemporaryDirectory() as tmp:
    page = Path(tmp) / "workbench.html"
    page.write_text('<meta http-equiv="Content-Security-Policy" content="' + html.escape(policy) + '">' +
                    fixture + "".join(scripts) + f'<script nonce="{nonce}">{checks}</script>')
    command = [browser, "--headless", "--disable-gpu", "--dump-dom", "--user-data-dir=" + tmp + "/profile", page.as_uri()]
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
    assert "<output>PASS</output>" in result.stdout, "Workbench controls or script policy regression"
print("CALC_WORKBENCH_BROWSER=PASS")
