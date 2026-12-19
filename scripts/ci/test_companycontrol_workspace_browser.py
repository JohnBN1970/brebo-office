"""Check native CompanyControl views in Chromium, using fictitious data.

The PHP route regressions create and remove isolated SQLite accounts/sessions.
The project execution case exports the existing native read-model/panel test
through the shared decorator; that case is visual evidence, not an HTTP ACL test.
This test inlines the repository's exact assets in a copy of the captured HTML;
it does not replace readers, quantities or financial markup.
The existing PHP route test checks response CSP separately.
Marketing uses the native router's buffer registration and the controller's real
Content-Type; its fixture must never decorate a response with an invented type.

Run from the repository root:
  python3 scripts/ci/test_companycontrol_workspace_browser.py
Optional screenshot/report directory: OFFICE_WORKSPACE_BROWSER_ARTIFACTS.
No browser or Python package installation is performed here.
"""
from __future__ import annotations

import base64
import hashlib
from html import escape, unescape
from html.parser import HTMLParser
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]
FIXTURES = (
    "projects", "builder", "wallboard", "finance", "builder-zero", "projects-zero",
    "marketing", "marketing-empty", "marketing-unavailable",
    "marketing-editor", "marketing-campaigns", "marketing-projects", "marketing-12build", "marketing-monitoring", "marketing-annual-plan",
    "project-dashboard", "project-dashboard-hours", "project-dashboard-progress",
    "project-execution", "project-handover", "project-packages", "project-dossier", "calc-start", "inzet-planning", "inzet-dashboard", "mail-inbox", "mail-reader", "sales-invoice",
)
ASSETS = {
    "/office-test/assets/" + name: ROOT / "office-independent/resources" / name
    for name in (
        "office-dashboard.css", "office-finance.css", "office-finance-dashboard.css", "office-navigation.css",
        "office-theme.css", "office-theme.js", "office-forms.css", "office-marketing.css", "office-marketing-editor.js", "office-project.css", "office-sales.css",
    )
}
VERSIONED_ASSETS = {
    "/office-test/assets/office-marketing.css",
    "/office-test/assets/office-marketing-editor.js",
}
IMAGE_ASSETS = {
    "/office-test/assets/companycontrol-logo.png": (ROOT / "office-independent/resources/companycontrol-logo.png", "image/png"),
    "/office-test/assets/companycontrol-mark.svg": (ROOT / "office-independent/resources/companycontrol-mark.svg", "image/svg+xml"),
}
RESULT_ID = "office-workspace-browser-result"


class ResultParser(HTMLParser):
    """Read only the browser-produced result, never console text or app markup."""
    def __init__(self) -> None:
        super().__init__(convert_charrefs=True)
        self.in_result = False
        self.result = ""

    def handle_starttag(self, tag: str, attrs: list[tuple[str, str | None]]) -> None:
        if tag == "pre" and dict(attrs).get("id") == RESULT_ID:
            self.in_result = True

    def handle_endtag(self, tag: str) -> None:
        if tag == "pre":
            self.in_result = False

    def handle_data(self, data: str) -> None:
        if self.in_result:
            self.result += data


def inline_assets(source: str) -> str:
    def asset(reference: str, suffix: str) -> Path:
        name, separator, query = unescape(reference).partition("?")
        if name not in ASSETS or not name.endswith(suffix):
            raise AssertionError(f"Unknown fixture asset: {reference}")
        path = ASSETS[name]
        if name in VERSIONED_ASSETS:
            expected = "v=" + hashlib.sha256(path.read_bytes()).hexdigest()[:12]
            if not separator or query != expected:
                raise AssertionError(f"Missing or outdated fixture asset version: {reference}")
        elif separator:
            raise AssertionError(f"Unexpected fixture asset query: {reference}")
        return path

    def stylesheet(match: re.Match[str]) -> str:
        tag = match.group(0)
        href = re.search(r'\bhref=["\']([^"\']+)["\']', tag)
        if href is None:
            raise AssertionError(f"Unknown fixture stylesheet: {tag}")
        path = asset(href[1], ".css")
        return f'<style data-fixture-asset="{escape(path.name)}">{path.read_text()}</style>'

    def script(match: re.Match[str]) -> str:
        tag = match.group(0)
        src = re.search(r'\bsrc=["\']([^"\']+)["\']', tag)
        if src is None:
            raise AssertionError(f"Unknown fixture script: {tag}")
        path = asset(src[1], ".js")
        return f'<script data-fixture-asset="{escape(path.name)}">{path.read_text()}</script>'

    def image(match: re.Match[str]) -> str:
        tag = match.group(0)
        attribute = "src" if re.match(r"<img\b", tag, re.I) else "href"
        source = re.search(r"\b" + attribute + r'=["\']([^"\']+)["\']', tag)
        if source and re.search(r'\bclass=["\']brand-logo["\']', tag) and source[1].startswith("data:image/png;base64,"):
            # Native invoice renderer already embeds the repository's BREBO logo.
            data = base64.b64decode(source[1].split(",", 1)[1], validate=True)
            if not data.startswith(b"\x89PNG\r\n\x1a\n"):
                raise AssertionError("Invalid native BREBO PNG")
            return tag
        if source is None or source[1] not in IMAGE_ASSETS:
            raise AssertionError(f"Unknown fixture image: {tag}")
        path, mime = IMAGE_ASSETS[source[1]]
        data = path.read_bytes()
        if not data:
            raise AssertionError(f"Empty fixture image: {path.name}")
        encoded = base64.b64encode(data).decode("ascii")
        return tag[:source.start(1)] + f"data:{mime};base64,{encoded}" + tag[source.end(1):]

    source = re.sub(r'<link\b(?=[^>]*\brel=["\']stylesheet["\'])[^>]*>', stylesheet, source, flags=re.I)
    source = re.sub(r'<script\b(?=[^>]*\bsrc=)[^>]*>\s*</script>', script, source, flags=re.I)
    source = re.sub(r'<img\b[^>]*>|<link\b(?=[^>]*\brel=["\']icon["\'])[^>]*>', image, source, flags=re.I)
    return source


BOOTSTRAP = """
window.__workspaceRuntimeErrors = [];
window.addEventListener('error', event => { if (event.message) window.__workspaceRuntimeErrors.push(event.message); });
window.addEventListener('unhandledrejection', event => window.__workspaceRuntimeErrors.push(String(event.reason)));
localStorage.setItem('brebo-office-theme', __THEME__);
"""

CHECKS = r"""
window.addEventListener('load', () => setTimeout(() => {
  const config = __CONFIG__;
  const failures = [];
  const check = (condition, message) => { if (!condition) failures.push(message); };
  const visible = node => !!node && node.getClientRects().length > 0 && getComputedStyle(node).visibility !== 'hidden';
  const name = node => node.id || node.getAttribute('name') || node.className || node.tagName;
  const isMarketing = config.fixture.startsWith('marketing');
  const isExecution = config.fixture === 'project-execution';
  const isProjectWorkspace = config.fixture.startsWith('project-');
  const isCalcStart = config.fixture === 'calc-start';
  const isInzet = config.fixture.startsWith('inzet-');
  const isMail = config.fixture.startsWith('mail-');
  const isSales = config.fixture === 'sales-invoice';
  const isMarketingResults = ['marketing','marketing-empty','marketing-unavailable'].includes(config.fixture);
  const main = document.querySelector(isMarketing ? 'main.office-marketing-page' : (isProjectWorkspace ? '.office-project-page main' : ((isCalcStart || isInzet || isMail || isSales) ? '.office-shell > main' : 'main.office-dashboard-page')));
  check(!!main && visible(main), 'Main workspace missing or hidden');
  if (isMarketing) check(document.querySelectorAll('main.office-marketing-page').length === 1, 'Marketing main duplicated');
  check(document.body.classList.contains('office-ui'), 'Shared workspace body theme missing');
  check(document.querySelectorAll('.office-shell .office-sidebar').length === 1, 'Shared workspace shell missing or duplicated');
  check(document.querySelectorAll('.office-sidebar nav[aria-label="Hoofdnavigatie"]').length === 1, 'Shared main navigation missing or duplicated');
  for (const asset of ['office-navigation.css', 'office-theme.css']) {
    check(document.querySelectorAll('style[data-fixture-asset="' + asset + '"]').length === 1, 'Real shared stylesheet missing or duplicated: ' + asset);
  }
  check(document.querySelectorAll('script[data-fixture-asset="office-theme.js"]').length === 1, 'Real shared theme script missing or duplicated');
  check(getComputedStyle(document.body).getPropertyValue('--office-surface').trim() !== '', 'Shared theme CSS did not initialize its surface colors');
  const sidebar = document.querySelector('.office-shell .office-sidebar');
  const brands = [...document.querySelectorAll('.office-sidebar .office-companycontrol-brand')];
  const brand = brands[0];
  const logo = brand?.querySelector('.office-companycontrol-logo');
  const logoImage = logo?.querySelector('img');
  const brandLoaded = !!logoImage && logoImage.complete && logoImage.naturalWidth > 0 && logoImage.naturalHeight > 0;
  check(brands.length === 1 && visible(brand) && visible(logo), 'Shared CompanyControl branding missing or duplicated');
  check(brand?.getAttribute('href') === '/office-test/', 'Brand lost its workspace home link');
  check(logoImage?.getAttribute('alt') === 'CompanyControl', 'Logo lost its accessible brand name');
  check(brandLoaded, 'CompanyControl logo did not load from the repository asset');
  check(!!document.querySelector('link[rel=icon][type="image/svg+xml"]'), 'CompanyControl browser icon missing');
  const brandRect = logo?.getBoundingClientRect();
  if (brandRect && sidebar) {
    const sidebarRect = sidebar.getBoundingClientRect();
    const menuToggle = sidebar.querySelector('.office-menu-disclosure-toggle');
    const menuDisclosure = sidebar.querySelector('.office-menu-disclosure');
    const navigationTarget = menuToggle && visible(menuToggle) ? menuToggle : sidebar.querySelector('nav');
    const navigationRect = navigationTarget?.getBoundingClientRect();
    check(brandRect.width >= 100 && brandRect.height >= 25, 'Brand is collapsed or too small to read');
    // The full image can intentionally extend beyond its cropping wrapper;
    // inspect the visible logo boundary instead of the source image rectangle.
    check(brandRect.left >= sidebarRect.left - 1 && brandRect.right <= sidebarRect.right + 1, 'Brand overflows the sidebar');
    check(brandRect.top >= sidebarRect.top - 1, 'Brand is clipped above the sidebar');
    if (navigationRect) check(brandRect.bottom <= navigationRect.top + 1, 'Brand overlaps the navigation');
    if (config.width <= 760 && menuDisclosure) {
      check(!menuDisclosure.open, 'Mobile main menu must start collapsed');
      check(!!menuToggle && visible(menuToggle), 'Mobile Hoofdmenu button is hidden');
      menuToggle.click();
      check(menuDisclosure.open && visible(menuDisclosure.querySelector('nav')), 'Mobile main menu cannot open');
      menuToggle.click();
      check(!menuDisclosure.open, 'Mobile main menu cannot close');
    }
    if (config.width > 760 && menuDisclosure) {
      check(menuDisclosure.open && visible(menuDisclosure.querySelector('nav')), 'Desktop navigation is collapsed');
    }
  }
  check(!!document.querySelector('h1')?.textContent.trim(), 'Dashboard heading is empty');
  check(innerWidth === config.width, 'Wrong viewport: ' + innerWidth + ', expected ' + config.width);
  check(document.documentElement.dataset.officeTheme === config.theme, 'Requested theme was not applied by the real theme script');
  check(document.querySelector('[data-office-mode="' + config.theme + '"]')?.getAttribute('aria-pressed') === 'true', 'Theme controls disagree with active theme');
  const documentWidth = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth);
  check(documentWidth <= innerWidth + 2, 'Document overflows by ' + (documentWidth - innerWidth) + 'px');
  const cards = [...document.querySelectorAll(isMarketing && !isMarketingResults ? '.mk-panel,.mk-kpi' : '.office-dash-card,.fd-kpi,.fd-work-item,.mk-kpi,.office-work-budget__kpi,.project-workspace-tile,.project-handover-metric')].filter(visible);
  if (!isCalcStart && !isInzet && !isMail && !isSales) check(cards.length > 0, 'No visible dashboard cards');
  if (isProjectWorkspace) {
    const primary = document.querySelector('nav.project-workspace-nav[aria-label="Projectdossier onderdelen"]');
    const work = document.querySelector('nav.project-workspace-nav.project-work-nav');
    const tiles = [...(primary?.querySelectorAll('a.project-workspace-tile') || [])];
    const expected = ['Overzicht','Werkvoorbereiding','Uitvoering','Arbeid','Finance','Dossier'];
    const columns = config.width > 1050 ? 6 : 2;
    check(tiles.length === 6 && tiles.every((tile,i) => tile.querySelector('.project-workspace-tile-label')?.textContent === expected[i]), 'Six agreed project cards missing or in wrong order');
    check(primary && getComputedStyle(primary).display === 'grid' && getComputedStyle(primary).gridTemplateColumns.split(' ').length === columns,'Project tiles do not use the responsive six/two column grid');
    check(tiles.every(tile => visible(tile.querySelector('svg')) && visible(tile.querySelector('small')) && tile.getBoundingClientRect().height >= 85),'Project card icon, description or card height missing');
    check(primary?.querySelectorAll('[aria-current=page]').length === 1,'Project card selection ambiguous');
    check(!!document.querySelector('.project-workspace-heading .project-workspace-status'),'Compact project status header missing');
    if (config.fixture.startsWith('project-dashboard')) {
      check(!work && primary?.querySelector('[aria-current=page] .project-workspace-tile-label')?.textContent==='Overzicht','Dashboard card context incorrect');
      const dashboard=document.querySelector('.project-dashboard-compact');
      const headings=[...(dashboard?.querySelectorAll('.project-dashboard-grid > article > h3')||[])].map(h=>h.textContent);
      check(JSON.stringify(headings)===JSON.stringify(['Planning & uitvoering','Aandachtspunten','Gebouwen','Projectteam']),'Dashboard four cards missing or in wrong order');
      check(dashboard?.querySelectorAll('.project-dashboard-kpis .project-metric').length===6,'Dashboard six KPIs missing');
      const detailPanel=dashboard?.querySelector('.project-dashboard-details');
      check(!!detailPanel && !detailPanel.open && detailPanel?.querySelector('summary')?.textContent==='Meer projectinformatie','Secondary project information must be collapsed by default');
      const chartGrid=detailPanel?.querySelector('.project-chart-grid');
      check(chartGrid?.querySelectorAll('.project-chart-card').length===4 && !dashboard?.querySelector('.project-chart-tabs'),'Four detailed dashboard charts missing');
      check(!visible(chartGrid),'Secondary charts should not lengthen the default overview');
      detailPanel?.querySelector('summary')?.click();
      check(detailPanel?.open && visible(chartGrid),'Secondary project details cannot be expanded');
      check(chartGrid && getComputedStyle(chartGrid).gridTemplateColumns.split(' ').length===(config.width>850?2:1),'Chart grid not responsive');
      const graph=dashboard?.querySelector('.project-cost-chart');
      check(visible(graph) && graph?.querySelectorAll('rect.project-chart-paid').length===3 && graph?.querySelectorAll('rect.project-chart-open').length===3 && !graph?.querySelector('polyline'),'Gross payment columns missing or misleading line');
      check(dashboard?.textContent.includes('€ 7.500,00') && dashboard?.textContent.includes('€ 4.900,00'),'Paid/open values not rendered');
      const costs=dashboard?.querySelector('.project-chart-budget');
      check(visible(costs) && costs?.textContent.includes('€ 15.247,93') && !!costs?.querySelector('line.project-chart-limit'),'Net cost budget chart missing');
      const limits=[...(chartGrid?.querySelectorAll('.project-limit-chart:has(line.project-chart-limit)')||[])];
      const planning=chartGrid?.querySelector('svg[aria-labelledby^="project-limit-planning-title"]');
      check(visible(planning) && planning?.querySelectorAll('rect.project-chart-neutral').length===4 && !planning?.querySelector('line.project-chart-limit'),'Planning columns must use counts without invented budget');
      check(limits.length===2 && limits.every(svg=>visible(svg) && svg.querySelector('line.project-chart-limit')),'Cost and hours limit charts missing');
      const over=config.fixture.endsWith('-hours');
      check(limits.every(svg=>!!svg.querySelector('rect.project-chart-excess')===over),'Red segment does not match actual excess');
      if(over) for(const svg of limits){
        const red=svg.querySelector('rect.project-chart-excess');
        const line=svg.querySelector('line.project-chart-limit');
        check(Math.abs(Number(red.getAttribute('y'))+Number(red.getAttribute('height'))-Number(line.getAttribute('y1')))<0.001,'Red segment must begin exactly at budget limit');
      }
      check(dashboard?.textContent.includes('2,50 uur') && dashboard?.textContent.includes('1,50 uur') && dashboard?.textContent.includes('1 / 4'),'Hours and planning source values missing');
      const detail=dashboard?.querySelector('.project-chart-details');
      detail?.querySelector('summary')?.click();
      check(detail?.open && visible(detail?.querySelector('table')),'Exact amounts table cannot open');
      detail?.querySelector('summary')?.click();
      detailPanel?.querySelector('summary')?.click();
      check(!detailPanel?.open && !visible(chartGrid),'Project detail panel does not collapse after review');
      const grid=dashboard?.querySelector('.project-dashboard-grid');
      check(!!grid && getComputedStyle(grid).display==='grid' && getComputedStyle(grid).gridTemplateColumns.split(' ').length===(config.width>650?2:1),'Dashboard card grid not responsive');
      check(!dashboard?.querySelector('[style]'),'Dashboard uses inline CSS');
    } else if (['project-handover','project-packages'].includes(config.fixture)) {
      check(work?.querySelectorAll('a.project-workspace-tile').length === (config.fixture==='project-handover'?3:6),'Workflow section cards missing');
      check(work && getComputedStyle(work).display === 'grid' && getComputedStyle(work).gridTemplateColumns.split(' ').length === (config.width > 1050 ? 3 : 2),'Work cards are not the agreed three/two column grid');
      const selected=config.fixture==='project-handover'?'Oplevering':'Werkpakketten en instructies';
      check(work?.querySelector('[aria-current=page] .project-workspace-tile-label')?.textContent === selected,'Work card selection incorrect');
      if(config.fixture==='project-handover') check(document.querySelectorAll('.project-handover-metric').length===5,'Five handover counters missing');
      else {
        const packages=[...document.querySelectorAll('.project-package-card')];
        check(packages.length===2 && packages.every(card=>visible(card.querySelector('a[href*="&node="]'))),'Package cards or OnSite actions missing');
        check(getComputedStyle(document.querySelector('.project-package-grid')).display==='grid','Package grid CSS missing');
      }
    } else {
      const selected=isExecution?'Finance':'Dossier';
      check((isExecution ? work?.querySelectorAll('a.project-workspace-tile').length===2 && work?.querySelector('[aria-current=page] .project-workspace-tile-label')?.textContent==='Werkbegroting' : !work) && primary?.querySelector('[aria-current=page] .project-workspace-tile-label')?.textContent===selected,'Project card context incorrect');
      if(!isExecution) {
        const categories=document.querySelector('.project-category-grid');
        check(!categories,'Dossier must not show redundant category cards');
        const filter=document.querySelector('.project-dossier-filter');
        check(visible(filter) && visible(filter?.querySelector('select[name=category]')) && visible(filter?.querySelector('input[name=q]')),'Dossier type and search filters missing');
        check(filter?.querySelector('select[name=category]')?.value==='werkplan','Dossier type selection lost');
        check(document.querySelectorAll('.project-dossier-entry').length===1 && visible(document.querySelector('.project-dossier-entry a[href*="dossier_document=31"]')),'Dossier timeline or protected document action missing');
      }
    }
  }
  if (isCalcStart) {
    const bounds = main?.getBoundingClientRect();
    const sidebarBounds = sidebar?.getBoundingClientRect();
    const appBar = main?.querySelector('.office-app-bar');
    const barBounds = appBar?.getBoundingClientRect();
    check(document.body.getBoundingClientRect().width >= innerWidth - 2, 'Calculation start body is still constrained');
    check(bounds && bounds.right >= innerWidth - 2 && bounds.left >= -1, 'Calculation start does not fill the workspace');
    if (config.width > 760) {
      check(bounds && sidebarBounds && Math.abs(bounds.left - sidebarBounds.right) <= 2 && bounds.width >= innerWidth - sidebarBounds.width - 2, 'Calculation start does not fill the desktop content column');
    } else {
      check(bounds && bounds.width >= innerWidth - 2, 'Calculation start does not fill the mobile width');
    }
    check(!!barBounds && bounds && barBounds.right <= bounds.right + 1, 'Calculation start header overflows the content column');
    check(main?.textContent.includes('C-000002-01') && main?.textContent.includes('C-000008-01') && main?.textContent.includes('O-000008-01'), 'Existing calculation and offer references lost');
    check(main?.querySelectorAll('a[href^="/office-test/calculatie?draft_id="]').length === 2, 'Existing calculation links lost');
    check(visible(main?.querySelector('form[action="/office-test/calculatie/start"] button[type=submit]')), 'New calculation action missing');
  }
  for (const card of cards) {
    check(card.scrollWidth <= card.clientWidth + 2, 'Card content overflows: ' + card.textContent.trim().slice(0, 100));
    check(card.getBoundingClientRect().width > 100, 'Collapsed card: ' + name(card));
  }
  for (const grid of document.querySelectorAll('.office-dash-grid,.mk-kpis')) {
    if (!grid.children.length) continue;
    check(getComputedStyle(grid).display === 'grid', 'Dashboard grid stylesheet missing');
  }
  const controls = [...document.querySelectorAll('input:not([type=hidden]),select,textarea')].filter(visible);
  for (const control of controls) {
    const labels = [...(control.labels || [])].filter(visible);
    check(labels.some(label => label.textContent.trim().length > 0) || (isSales && !!control.getAttribute('aria-label')?.trim()), 'Visible control has no visible label: ' + name(control));
    const bounds = control.getBoundingClientRect();
    const salesScroll = isSales && control.closest('.invoice-paper .scroll');
    const contained = salesScroll && salesScroll.scrollWidth > salesScroll.clientWidth + 2 && salesScroll.getBoundingClientRect().right <= innerWidth + 1 && getComputedStyle(salesScroll).overflowX === 'auto';
    check(contained || (bounds.left >= -1 && bounds.right <= innerWidth + 1), 'Control extends outside viewport: ' + name(control));
    // A native single-line input scrolls long values internally. Its own box and
    // line height must still fit; wrapped textarea content must not overflow.
    const singleLine = control.matches('input:not([type=checkbox]):not([type=radio])');
    check(control.scrollWidth <= control.clientWidth + 2 || singleLine || control.matches('select,input[type=checkbox],input[type=radio]'), 'Control content is clipped horizontally: ' + name(control));
    if (singleLine) check(control.scrollHeight <= control.clientHeight + 2, 'Control content is clipped vertically: ' + name(control));
  }
  if (config.fixture === 'projects') {
    const labour = main?.querySelector('#arbeid-kpi');
    check(visible(labour?.querySelector('.office-main-week-chart')), 'Portfolio labour chart missing');
    check(labour?.querySelector('a[href*="tab=controle"][href*="week="]'), 'Dashboard has no direct week control link');
    check(labour?.querySelector('.office-main-chart-scroll')?.getBoundingClientRect().right <= innerWidth + 1, 'Week chart escapes viewport');
  }
  if (config.fixture.startsWith('builder')) {
    check(controls.some(control => control.name === 'name'), 'Dashboard name field missing');
    check(controls.some(control => control.name === 'columns'), 'Dashboard columns field missing');
    check(document.querySelector('input[name=name]')?.value === 'Mijn privé-indeling', 'Stored dashboard name lost');
  }
  if (config.fixture.endsWith('-zero')) {
    check(!!document.querySelector('[data-data-state=zero]'), 'Known zero state missing');
    check(main?.textContent.includes('Nul voor deze selectie'), 'Known zero lacks its label');
  }
  if (config.fixture === 'builder') check(!!document.querySelector('[data-data-state=unavailable]'), 'Missing source state lost');
  if (isSales) {
    const paper = main?.querySelector('.invoice-paper');
    const region = paper?.querySelector('.scroll');
    const style = paper && getComputedStyle(paper);
    check(visible(paper) && style.backgroundImage.includes('linear-gradient') && style.backgroundImage.includes('rgb(188, 223, 249)') && style.backgroundImage.includes('rgb(241, 245, 252)') && style.backgroundImage.includes('rgb(224, 200, 242)'), 'Soft BREBO paper gradient missing in active theme');
    check(style?.backgroundColor === 'rgb(255, 255, 255)', 'Paper has lost the light readable base');
    check(visible(main?.querySelector('.invoice-sidebar .sales-financial-status')) && visible(main?.querySelector('.sales-moneybird')), 'Financial status or Moneybird flag missing');
    check(region?.tabIndex === 0 && region?.getAttribute('aria-label') === 'Factuurregels', 'Invoice table needs a named keyboard scroll region');
    check(region && region.getBoundingClientRect().right <= innerWidth + 1, 'Invoice table escapes the paper');
    if (config.width >= 1440) {
      check(region && region.scrollWidth <= region.clientWidth + 2, 'Desktop invoice lines still require horizontal scrolling');
    } else if (region && region.scrollWidth > region.clientWidth + 2) {
      region.scrollLeft = region.scrollWidth;
      check(region.scrollLeft > 0, 'Narrow invoice columns cannot be reached');
      region.scrollLeft = 0;
    }
    check(document.querySelector('#sales-gross')?.textContent === '€ 3.025,00', 'Term amount changed in visual update');
    const moneybird = main?.querySelector('.sales-moneybird');
    moneybird?.querySelector('summary')?.click();
    check(moneybird?.open && moneybird.textContent.includes('Nog niet verzonden'), 'Moneybird explanation does not open');
  }
  if (config.fixture === 'finance') {
    const picker = document.getElementById('office-role-preview');
    const status = document.getElementById('office-role-preview-status');
    const groups = Array.from(document.querySelectorAll('.office-global-nav-v2 [data-office-nav-area]'));
    check(!!picker && !!status && groups.length > 0, 'Role preview and tagged live navigation missing');
    if (picker && status && groups.length) {
      const initial = picker.value;
      const choose = value => { picker.value = value; picker.dispatchEvent(new Event('change', {bubbles:true})); };
      choose('actual');
      check(groups.every(group => !group.hidden), 'Own account did not restore full navigation');
      choose('RL-007');
      const focus = new Set(['werkplek','directie','projecten','bedrijfsvoering','informatie']);
      check(groups.every(group => group.hidden === (!focus.has(group.dataset.officeNavArea) && !group.querySelector('[aria-current="page"]'))), 'Controller preview did not filter the authorized menu correctly');
      check(groups.some(group => group.hidden), 'Controller preview did not change navigation');
      check(status.textContent.includes('menufocus') && status.textContent.includes('rechten ongewijzigd'), 'Role focus incorrectly implies permission changes');
      choose('actual');
      check(groups.every(group => !group.hidden), 'Role preview left navigation hidden after restore');
      choose(initial);
    }
    check(document.querySelectorAll('.fd').length === 1, 'Duplicate financial overview');
    check(visible(document.querySelector('svg.fd-donut')), 'Native invoice data did not render a debtor chart');
    check(main?.textContent.includes('€ 1.234.567,89'), 'Native long currency amount lost');
  }
  if (isExecution) {
    const execution = document.querySelector('.office-budget-execution');
    check(document.querySelectorAll('.office-work-budget').length === 1 && visible(execution), 'Native accepted execution panel missing or duplicated');
    check(execution?.textContent.includes('10 begrote arbeidsuren') && execution?.textContent.includes('1,2345 m'), 'Exact accepted hours or physical quantity missing');
    check(execution?.textContent.includes('Fysiek <materiaal>'), 'Escaped accepted source description missing');
    for (const selector of ['.office-work-budget__table', '.office-work-budget__cost-table']) {
      const region = document.querySelector(selector);
      check(visible(region) && region?.tabIndex === 0 && !!region?.getAttribute('aria-label'), 'Budget table lacks a named keyboard scroll region: ' + selector);
    }
    for (const region of document.querySelectorAll('.office-work-budget__table,.office-work-budget__cost-table,.office-budget-execution__scroll')) {
      check(getComputedStyle(region).overflowX === 'auto', 'Wide budget table is not contained in its scroll region');
      if (region.scrollWidth > region.clientWidth + 2) {
        region.scrollLeft = region.scrollWidth;
        check(region.scrollLeft > 0, 'Wide budget table columns are clipped instead of reachable');
        region.scrollLeft = 0;
      }
    }
    const details = execution?.querySelector('details');
    details?.querySelector('summary')?.click();
    check(details?.open && details.textContent.includes('sales:price:88'), 'Accepted price provenance does not open');
  }
  if (isMarketing) {
    check(document.querySelectorAll('nav[aria-label="Marketingonderdelen"]').length === 1, 'Marketing subnavigation missing or duplicated');
    check(document.querySelectorAll('nav[aria-label="Marketingonderdelen"] a[aria-current=page]').length === 1, 'Marketing active section is ambiguous');
  }
  if (isMarketingResults) {
    check(document.querySelectorAll('.mk-kpi').length === 4, 'Marketing summary cards missing');
    for (const field of ['jaar', 'bron', 'campagne']) {
      check(controls.some(control => control.name === field), 'Marketing filter missing: ' + field);
    }
    check(document.querySelector('.mk-filters')?.getAttribute('method') === 'get', 'Marketing filters changed from read-only GET');
    check(!!document.querySelector('#mk-intake-title'), 'Separate verified website attribution section missing');
    if (config.fixture === 'marketing') {
      check(main?.textContent.includes('Fictief project:'), 'Real lead rows missing from Marketing');
      check(document.querySelectorAll('.mk-breakdown-row').length > 0, 'Source and campaign groups missing');
      check(document.querySelectorAll('.mk-lead-row').length > 0, 'Lead follow-up list missing');
      check(/van .+ geldige leads/.test(document.querySelector('[data-metric=conversion] .mk-kpi-note')?.textContent || ''), 'Conversion denominator is not visible');
    }
    if (config.fixture === 'marketing-empty') {
      check(document.querySelector('[data-metric=leads]')?.dataset.dataState === 'zero', 'Empty Marketing cohort is not a known zero');
      check(document.querySelector('[data-metric=conversion]')?.dataset.dataState === 'empty', 'Empty Marketing cohort implies a conversion percentage');
      check(main?.textContent.includes('Geen leads in deze selectie'), 'Empty Marketing selection is not explained');
    }
    if (config.fixture === 'marketing-unavailable') {
      check([...document.querySelectorAll('.mk-kpi')].every(card => card.dataset.dataState === 'unavailable'), 'Unavailable Marketing source presented as a count');
      check(!document.querySelector('.mk-lead-row'), 'Unavailable Marketing source retained stale leads');
    }
  }
  if (config.fixture === 'marketing-editor') {
    const form = document.querySelector('[data-marketing-editor]');
    check(!!form && form.method === 'post', 'Editorial form missing or not POST');
    check(!!form?.querySelector('input[name=csrf][value]'), 'Editorial CSRF token missing');
    const type = form?.elements.namedItem('content_type');
    check(!!type && type.options.length === 4, 'Website/Ads/social types missing');
    if (type) {
      const original = type.value;
      for (const channel of ['website','website_project','google_ads','social']) {
        type.value = channel;
        type.dispatchEvent(new Event('change', {bubbles:true}));
        for (const section of form.querySelectorAll('[data-content-section]')) {
          check(visible(section) === section.dataset.contentSection.split(' ').includes(channel), 'Incorrect channel fields for ' + channel);
        }
      }
      type.value = original;
      type.dispatchEvent(new Event('change', {bubbles:true}));
    }
    check(!!form?.querySelector('button[value=export]'), 'Concept download missing');
    check(!!document.querySelector('.mk-content-preview'), 'Editorial preview missing');
    check(!document.querySelector('.mk-content-preview img,.mk-content-preview script'), 'Private preview loads external content');
  }
  if (config.fixture === 'marketing-annual-plan') {
    const form=document.querySelector('[data-marketing-editor]');
    const budget=form?.querySelector('[data-plan-row-editor=plan_budget]');
    const campaign=form?.querySelector('[data-plan-row-editor=plan_campaigns]');
    check(!!budget && !!campaign,'Structured annual plan editors missing');
    check(budget?.querySelectorAll('[data-plan-row]').length===2 && campaign?.querySelectorAll('[data-plan-row]').length===1,'Imported plan rows changed');
    check(document.querySelectorAll('.mk-plan-calendar .mk-plan-active').length===3,'Campaign calendar month allocation incorrect');
    check(!form?.querySelector('button[value=ai],button[value=prompt]'),'Internal plan exposed external AI actions');
    for(const region of document.querySelectorAll('.mk-plan-table')) {
      check(region.getBoundingClientRect().right<=innerWidth+1 && getComputedStyle(region).overflowX==='auto','Plan table escapes its scroll region');
    }
    const raw=form?.elements.namedItem('plan_budget');
    if(budget && raw) {
      const original=raw.value;
      budget.querySelector('[data-plan-add]')?.click();
      const last=budget.querySelector('[data-plan-row]:last-child');
      check(!!last && budget.querySelectorAll('[data-plan-row]').length===3,'Cannot add a budget row');
      const label=last?.querySelector('[data-plan-field="1"]');
      const amount=last?.querySelector('[data-plan-field="2"]');
      if(label && amount) {
        label.value='Fictieve extra regel';label.dispatchEvent(new Event('input',{bubbles:true}));
        amount.value='12,50';amount.dispatchEvent(new Event('input',{bubbles:true}));
        check(raw.value.includes('media | Fictieve extra regel | 12,50'),'Row editing did not update canonical submitted form');
      }
      last?.querySelector('[data-plan-remove]')?.click();
      check(raw.value===original,'Removing temporary budget row changed original values');
    }
  }
  if (config.fixture === 'marketing-12build') {
    check(!!document.querySelector('[data-integration-state=unverified]'), '12Build connection incorrectly claimed verified');
    check(document.querySelectorAll('.mk-kpi').length === 4, '12Build stored intake summary missing');
  }
  if (config.fixture === 'marketing-monitoring') {
    check(!!document.querySelector('button[name=action][value=check]'), 'Explicit website-check action missing');
    check(main?.textContent.includes('Fictieve websitecontrole'), 'Stored fictitious website observation missing');
    check(document.querySelector('[data-metric=website-http] .mk-kpi-value')?.textContent === '200', 'Observed HTTP status changed');
    check(main?.textContent.includes('09-12-2026 15:00:00 CET'), 'Website observation lost its actual checked-at time');
  }
  check(!/\b(?:undefined|NaN|Fatal error|Uncaught|Warning:)\b/.test(main?.innerText || ''), 'Undefined or runtime diagnostic text displayed');
  check(window.__workspaceRuntimeErrors.length === 0, 'JavaScript errors: ' + window.__workspaceRuntimeErrors.join('; '));

  if (config.fixture==='inzet-dashboard') {
    const cards=main.querySelector('.inzet-kpis');
    const grid=main.querySelector('.inzet-dash-grid');
    check(cards?.querySelectorAll('.inzet-kpi').length===7 && getComputedStyle(cards).display==='grid','Central Inzet dashboard KPI grid missing');
    check(!!grid && getComputedStyle(grid).display==='grid','Central Inzet dashboard worklist grid missing');
    check(main.querySelector('.inzet-tabs [aria-current=page]')?.textContent==='Dashboard','Active dashboard tab missing');
    for(const panel of main.querySelectorAll('.inzet-kpi,.inzet-dash-panel'))check(panel.scrollWidth<=panel.clientWidth+2,'Inzet dashboard panel overflows');
  }
  if (config.fixture==='inzet-planning') {
    const roster=main.querySelector('.inzet-week');
    const teams=main.querySelector('details.inzet-planning');
    check(visible(roster) && !!teams && !teams.open, 'Roster missing or project teams not collapsed');
    check(!!roster && !!teams && !!(roster.compareDocumentPosition(teams)&Node.DOCUMENT_POSITION_FOLLOWING),'Roster must precede project teams');
    check(main.querySelector('.inzet-tabs [aria-current=page]')?.textContent==='Arbeidsplanning','Active Inzet tab not accessible');
    const scroll=roster?.querySelector('.inzet-layout-2');
    check(!!scroll && getComputedStyle(scroll).overflowX==='auto' && scroll.getBoundingClientRect().right<=innerWidth+1,'Roster not contained in its own scroll region');
    if(config.width<=760)check(scroll?.scrollWidth>scroll?.clientWidth,'Mobile roster lost horizontal scrolling');
    for(const state of ['green','orange','red','neutral'])check(!!roster?.querySelector('td.inzet-status-'+state),'Missing status '+state);
    if(teams){teams.open=true;check(visible(teams.querySelector('.inzet-team-member')),'Authorized project team cannot be expanded');}
  }

  if (isMail) {
    check(document.body.classList.contains('office-mail-page'), 'Native mail scope missing');
    const panel = document.querySelector(config.fixture === 'mail-inbox' ? '.mail-inbox-panel' : '.mail-reading');
    check(visible(panel), 'Native mail panel missing');
    check(visible(document.querySelector('.mail-toolbar')), 'Mail search toolbar missing');
    if (config.fixture === 'mail-inbox') {
      check(visible(document.querySelector('.mail-folder-nav')) && visible(document.querySelector('.mail-inbox-item')), 'Mail navigation or stored message missing');
      check(document.querySelector('.mail-inbox-item')?.textContent.includes('Factuur <proef>'), 'Mail subject lost');
    } else {
      check(document.querySelector('.mail-body')?.textContent.includes('Fictieve factuurtekst & controle.'), 'Stored reader text lost');
      check(visible(document.querySelector('.mail-attachments')), 'Attachment section missing');
    }
  }
  // Contrast of the real computed colors on opaque card surfaces. Financial
  // figures are large text; labels and source notes must meet normal text contrast.
  const rgb = color => (color.match(/[\d.]+/g) || []).map(Number);
  const luminance = color => rgb(color).slice(0, 3).map(v => { v /= 255; return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
  const background = node => {
    for (let current = node; current; current = current.parentElement) {
      const color = getComputedStyle(current).backgroundColor;
      const parts = rgb(color);
      if (parts.length === 3 || (parts.length === 4 && parts[3] >= 0.999)) return color;
    }
    return 'rgb(255,255,255)';
  };
  const contrastTargets = [...document.querySelectorAll('.office-dash-card > strong,.office-dash-card > span:first-child,.office-dash-card small,.fd-kpi > strong,.fd-kpi-top > span:first-child,.fd-kpi p,.office-dash-tabs a[aria-current=page],.mk-kpi-label,.mk-kpi-value,.mk-kpi-note,.mk-muted,.mk-note,.mk-empty,.mk-filters label,.mk-row-metrics dt,.mk-intake-counts dt,.mk-intro,.mk-eyebrow,.mk-overview .mk-section-heading p,.mk-field,.mk-field small,.mk-section-nav a,.mk-preview-note,.mk-preview-label,.office-work-budget__kpi strong,.office-work-budget__kpi span,.office-work-budget > h2,.office-work-budget > h3,.office-work-budget > p,.office-budget-execution h3,.office-budget-execution h4,.office-budget-execution p,.office-budget-execution td,.office-budget-execution small,.office-budget-execution summary,.project-workspace-tile-label,.project-workspace-tile-description,.project-workspace-status,.project-workspace-heading p,.project-handover-metric small,.project-handover-metric strong,.project-package-card h3,.project-package-card-head small,.project-package-description,.project-category-card span,.project-dossier-entry h3,.project-dossier-entry-meta small,.inzet-tabs a,.inzet-week h2,.inzet-week p,.inzet-week th,.inzet-week small,.inzet-week .inzet-layout-7 strong,.inzet-planning summary,.inzet-planning p,.inzet-planning h3 a,.inzet-planning small,.inzet-project-team h2,.inzet-team-member strong,.inzet-team-edit,.inzet-kpi span,.inzet-kpi strong,.inzet-kpi small,.inzet-dash-panel h3,.inzet-dash-action,.inzet-dash-panel p,.inzet-chart h4,.inzet-source-note,.mail-toolbar label,.mail-toolbar a,.mail-toolbar .muted,.mail-folder-nav summary,.mail-folder-nav a,.mail-folder-nav small,.mail-inbox-heading strong,.mail-inbox-heading small,.mail-inbox-filters label,.mail-inbox-item strong,.mail-inbox-item span,.mail-inbox-meta,.mail-pagination span,.mail-feature-note,.mail-reading h2,.mail-reading p,.mail-body,.mail-attachments h3,.mail-attachments p,.mail-reader-tools button')].filter(visible);
  for (const target of contrastTargets) {
    const style = getComputedStyle(target);
    const a = luminance(style.color), b = luminance(background(target));
    const contrast = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    const fontSize = parseFloat(style.fontSize);
    const large = fontSize >= 24 || (fontSize >= 18.66 && parseFloat(style.fontWeight) >= 700);
    const minimum = large ? 3 : 4.5;
    check(contrast + 0.01 >= minimum, 'Text contrast ' + contrast.toFixed(2) + ':1 < ' + minimum + ':1: ' + target.textContent.trim().slice(0, 90));
  }
  const report = {
    fixture: config.fixture, theme: config.theme, viewport: innerWidth,
    documentWidth, cardCount: cards.length, labelledControls: controls.length,
    brandLoaded, brandWidth: brandRect?.width || 0, brandHeight: brandRect?.height || 0,
    height: Math.max(document.documentElement.scrollHeight, document.body.scrollHeight),
    mainTop: main ? Math.max(0, main.getBoundingClientRect().top + scrollY) : 0,
    failures
  };
  // Keep the frame viewport fixed. Scroll the actual page after assertions so
  // mobile screenshots show its working surface instead of the navigation.
  // The projects cases retain branding in view on both desktop and mobile;
  // the other cases continue to show their working surfaces.
  const screenshotTarget = isProjectWorkspace ? (config.width > 760 ? main : document.querySelector('.project-workspace-heading')) : (config.fixture === 'projects' ? brand
    : (config.fixture === 'finance' ? document.querySelector('.fd')
    : (config.width < 700 && config.fixture.startsWith('builder') ? document.querySelector('.office-dash-builder') : main)));
  if (screenshotTarget) window.scrollTo(0, screenshotTarget.getBoundingClientRect().top + scrollY);
  setTimeout(() => parent.postMessage({kind: 'companycontrol-workspace-fixture', report}, '*'), 50);
}, 180));
"""


def page_for(source: str, fixture: str, width: int, theme: str) -> str:
    config = json.dumps({"fixture": fixture, "width": width, "theme": theme}, ensure_ascii=False)
    bootstrap = BOOTSTRAP.replace("__THEME__", json.dumps(theme))
    page = inline_assets(source)
    page = page.replace("<head>", "<head><script>" + bootstrap + "</script>", 1)
    return page.replace("</body>", "<script>" + CHECKS.replace("__CONFIG__", config) + "</script></body>", 1)


def wrapper_for(page: Path, width: int, theme: str) -> str:
    # The frame provides an exact CSS viewport even on Chromium builds whose
    # outer headless window cannot be narrower than 500px. App HTML is unmodified
    # apart from asset inlining and non-mutating assertions in the test copy.
    background = "#0c1018" if theme == "night" else "#f3f6fa"
    return f'''<!doctype html><html><head><meta charset="utf-8"><style>
html,body{{margin:0;padding:0;background:{background};width:{width}px}}
iframe{{display:block;width:{width}px;height:1200px;border:0}}
</style></head><body><iframe title="Isolated CompanyControl test viewport" src="{escape(page.as_uri(), quote=True)}"></iframe>
<pre id="{RESULT_ID}" hidden></pre><script>
const frame = document.querySelector('iframe');
window.addEventListener('message', event => {{
  if (event.source !== frame.contentWindow || event.data?.kind !== 'companycontrol-workspace-fixture') return;
  const report = event.data.report;
  document.getElementById('{RESULT_ID}').textContent = JSON.stringify(report);
}});
</script></body></html>'''


def check_responsive_login(browser: str, php: str, work: Path, artifacts: Path | None) -> None:
    """Verify CSS trajectories on the real Sandbox login renderer, not a mock form."""
    php_source = (
        "putenv('OFFICE_BASE_PATH=/office-test');"
        "require 'office-independent/src/Intake/OfficeMount.php';"
        "require 'office-independent/src/Intake/WebsiteOfficeLoginFormRenderer.php';"
        "echo (new Brebo\\Office\\Intake\\WebsiteOfficeLoginFormRenderer())->render('fixture',false);"
    )
    source = subprocess.check_output([php, "-r", php_source], cwd=ROOT, text=True)
    source = inline_assets(source)
    for name in ("companycontrol-login-globe.svg", "companycontrol-login-motion.svg"):
        encoded = base64.b64encode((ROOT / "office-independent/resources" / name).read_bytes()).decode("ascii")
        source = source.replace('url("' + name + '")', 'url("data:image/svg+xml;base64,' + encoded + '")')
    checks = r"""
<script>
window.addEventListener('load', () => {
  const failures = [];
  const check = (condition, message) => { if (!condition) failures.push(message); };
  const layer = () => getComputedStyle(document.body, '::before');
  const control = document.querySelector('#office-login-motion-paused');
  const card = document.querySelector('.office-login-card');
  check(layer().animationName === 'office-login-travel', 'Shared CSS motion missing');
  const motion = () => document.getAnimations().find(a => a.animationName === 'office-login-travel');
  const animation = motion();
  check(!!animation, 'Shared trajectory is not an actual CSS animation');
  if (animation) {
    animation.pause();
    animation.currentTime = 0;
    const before = layer().backgroundPosition;
    animation.currentTime = 1500;
    const after = layer().backgroundPosition;
    check(before !== after, 'Light points do not change position');
  }
  check(getComputedStyle(card).backgroundColor === 'rgba(9, 18, 36, 0.67)' ||
        parseFloat(getComputedStyle(card).backgroundColor.split(',').pop()) < 0.75,
        'Login card obscures the globe');
  check(card.getBoundingClientRect().width <= innerWidth && document.documentElement.scrollWidth <= innerWidth,
        'Login overflows viewport');
  check(card.getBoundingClientRect().width <= 448 && (innerWidth <= 480 || card.getBoundingClientRect().width === 448),
        'Desktop form width changed or card is too wide');
  check(document.querySelector('form').contains(control) === false && !control.name,
        'Motion control must not change credential POST');
  control.click();
  check(layer().content === 'none' && !motion(), 'Pause does not stop shared animation');
  control.click();
  check(layer().animationName === 'office-login-travel', 'Motion cannot resume');
  parent.postMessage({kind: 'companycontrol-workspace-fixture', report: {failures, viewport: innerWidth}}, '*');
});
</script>
"""
    for width, height in ((320, 640), (390, 844), (430, 932), (768, 1024), (1280, 800), (1440, 900), (1920, 1080)):
        orientation = "PORTRAIT" if width <= 480 else "DESKTOP"
        case = f"login-{orientation.lower()}-{width}"
        page = work / f"{case}.html"
        page.write_text(source.replace("</body>", checks + "</body>", 1))
        wrapper = work / f"{case}-viewport.html"
        wrapper.write_text(wrapper_for(page, width, "night").replace("height:1200px", f"height:{height}px"))
        command = [browser, "--headless", "--disable-gpu", "--no-first-run", "--disable-background-networking",
                   "--force-device-scale-factor=1", f"--window-size={max(500, width)},{height+100}",
                   "--virtual-time-budget=1500", "--dump-dom", "--user-data-dir=" + str(work / f"profile-{case}")]
        if os.getuid() == 0:
            command.append("--no-sandbox")
        if artifacts:
            command.append("--screenshot=" + str(artifacts / f"{case}.png"))
        result = subprocess.run(command + [wrapper.as_uri()], cwd=ROOT, capture_output=True, text=True, timeout=60)
        parser = ResultParser()
        parser.feed(result.stdout)
        if result.returncode or not parser.result:
            raise AssertionError(f"{case}: no valid browser result (exit {result.returncode})")
        report = json.loads(parser.result)
        if report["failures"] or report["viewport"] != width:
            raise AssertionError(f"{case}: {report}")
        print(f"COMPANYCONTROL_LOGIN_{orientation} {width}x{height}=PASS")



def check_bank_mutation_layout(browser: str, php: str, work: Path) -> None:
    """Render the native bank panel with deliberately wide fictitious text."""
    php_source = (
        "require 'office-independent/src/Finance/OfficeFinanceBankPanel.php';"
        "echo Brebo\\Office\\Finance\\OfficeFinanceBankPanel::render(["
        "'provider'=>'moneybird','balances_available'=>false,'period'=>'this_month',"
        "'accounts'=>[],'transactions'=>["
        "['booking_date'=>'2026-12-17','description'=>str_repeat('FICTIEVEOMSCHRIJVING',30),"
        "'amount'=>'-1234.5678','currency'=>'EUR'],"
        "['booking_date'=>'2026-12-16','description'=>str_repeat('Fictieve lange omschrijving ',50),"
        "'amount'=>'50.00','currency'=>'EUR','transaction_id'=>'moneybird:fixture:paid'],"
        "['booking_date'=>'2026-12-16','description'=>'Fictieve deelbetaling','amount'=>'25.00','currency'=>'EUR',"
        "'transaction_id'=>'moneybird:fixture:partial']]],['rows'=>["
        "['status'=>'not_verifiable'],"
        "['status'=>'exact','reference'=>'moneybird:fixture:paid','mutation'=>['cents'=>5000,'date'=>'2026-12-16'],"
        "'target'=>['type'=>'sale','id'=>1],'payment_state'=>'paid'],"
        "['status'=>'partially_allocated','reference'=>'moneybird:fixture:partial','mutation'=>['cents'=>2500,'date'=>'2026-12-16'],"
        "'target'=>['type'=>'sale','id'=>2],'payment_state'=>'partially_paid']]],null,'fixture');"
    )
    panel = subprocess.check_output([php, "-r", php_source], cwd=ROOT, text=True)
    checks = r"""
<script>
window.addEventListener('load', () => {
  const failures = [];
  const check = (condition, message) => { if (!condition) failures.push(message); };
  const wrap = document.querySelector('.office-bank-transactions');
  const table = wrap?.querySelector('table');
  const headers = [...(table?.querySelectorAll('th') || [])].map(th => th.textContent);
  check(headers.join('|') === 'Datum|Bedrag|Omschrijving|Office-bankreferentie|Controle', 'Amount must precede long descriptions');
  check(!!wrap && !!table && getComputedStyle(table).tableLayout === 'fixed', 'Bank-specific table layout missing');
  const cells = [...(table?.querySelectorAll('tbody td.office-bank-amount') || [])];
  check(cells.map(cell => cell.textContent).join('|') === '-€ 1.234,5678|€ 50,00|€ 25,00', 'Exact signed amount changed');
  const paid = table?.querySelector('tr.office-bank-paid'), partial = table?.querySelector('tr.office-bank-partial');
  check(!!paid && !!partial && paid.textContent.includes('Volledig gekoppeld') && partial.textContent.includes('Gedeeltelijk gekoppeld'), 'Paid/partial row labels missing');
  check(paid && partial && getComputedStyle(paid.cells[1]).backgroundColor !== getComputedStyle(partial.cells[1]).backgroundColor, 'Distinct visible row colours missing');
  check(!!paid?.querySelector('a.office-bank-link') && paid.dataset.bankLink === paid.querySelector('a.office-bank-link').getAttribute('href'), 'Keyboard and double-click route mismatch');
  check(table?.querySelectorAll('tr[data-bank-link]').length === 2, 'Unverifiable bank row must not become linkable');
  if (wrap) {
    const viewport = wrap.getBoundingClientRect();
    for (const cell of cells) {
      const rect = cell.getBoundingClientRect();
      const range = document.createRange();
      range.selectNodeContents(cell);
      const text = range.getBoundingClientRect();
      check(rect.left >= viewport.left - 1 && rect.right <= viewport.right + 1 &&
            text.width > 0 && text.left >= rect.left - 1 && text.right <= rect.right + 1 &&
            text.right <= innerWidth + 1 && wrap.scrollLeft === 0, 'Mutation amount starts outside visible table');
    }
    if (innerWidth >= 1363) check(wrap.scrollWidth <= wrap.clientWidth + 2, 'Long description creates desktop horizontal scrolling');
  }
  check(document.documentElement.scrollWidth <= innerWidth + 2, 'Bank panel overflows page');
  parent.postMessage({kind: 'companycontrol-workspace-fixture', report: {failures, viewport: innerWidth}}, '*');
});
</script>
"""
    for width in (1363, 390, 320):
        for theme in ("day", "night"):
            case = f"bank-mutations-{width}-{theme}"
            source = (
                f'<!doctype html><html lang="nl" data-office-theme="{theme}"><head><meta charset="utf-8">'
                '<link rel="stylesheet" href="/office-test/assets/office-finance.css">'
                '<link rel="stylesheet" href="/office-test/assets/office-theme.css"></head>'
                '<body class="office-ui"><div class="office-shell"><aside class="office-sidebar"></aside>'
                '<main>' + panel + '</main></div>' + checks + '</body></html>'
            )
            page = work / f"{case}.html"
            page.write_text(inline_assets(source))
            wrapper = work / f"{case}-viewport.html"
            wrapper.write_text(wrapper_for(page, width, theme))
            command = [browser, "--headless", "--disable-gpu", "--no-first-run", "--disable-background-networking",
                       "--force-device-scale-factor=1", f"--window-size={max(500, width)},1200",
                       "--virtual-time-budget=1500", "--dump-dom", "--user-data-dir=" + str(work / f"profile-{case}")]
            if os.getuid() == 0:
                command.append("--no-sandbox")
            result = subprocess.run(command + [wrapper.as_uri()], cwd=ROOT, capture_output=True, text=True, timeout=60)
            parser = ResultParser()
            parser.feed(result.stdout)
            if result.returncode or not parser.result:
                raise AssertionError(f"{case}: no valid browser result (exit {result.returncode})")
            report = json.loads(parser.result)
            if report["failures"] or report["viewport"] != width:
                raise AssertionError(f"{case}: {report}")
            print(f"COMPANYCONTROL_BANK_AMOUNTS {width} {theme}=PASS")


def main() -> None:
    browser = os.environ.get("OFFICE_WORKSPACE_BROWSER") or shutil.which("google-chrome") or shutil.which("chromium")
    if not browser:
        raise RuntimeError("Chromium is required for the CompanyControl workspace browser gate")
    php = shutil.which("php")
    if not php:
        raise RuntimeError("PHP is required to generate the native view fixtures")
    output = os.environ.get("OFFICE_WORKSPACE_BROWSER_ARTIFACTS")
    artifacts = Path(output).resolve() if output else None
    if artifacts:
        artifacts.mkdir(parents=True, exist_ok=True)
    reports = []
    failures = []
    with tempfile.TemporaryDirectory(prefix="companycontrol-browser-") as temporary:
        work = Path(temporary)
        check_bank_mutation_layout(browser, php, work)
        check_responsive_login(browser, php, work, artifacts)
        fixtures = work / "http-fixtures"
        for route_test in ("OfficePersonalDashboardRouteTest.php", "OfficeMarketingAuthenticatedHttpTest.php", "OfficeMarketingEditorialHttpTest.php", "OfficeCalcExecutionHandoffReadModelTest.php", "OfficeWorkspaceLinksHttpTest.php"):
            result = subprocess.run(
                [php, str(ROOT / "office-independent/tests" / route_test), "--fixtures", str(fixtures)],
                cwd=ROOT, capture_output=True, text=True, timeout=60,
            )
            if result.returncode:
                raise RuntimeError(f"Native view fixture generation failed ({route_test}):\n{result.stdout}\n{result.stderr}")
            print(result.stdout.strip())
        result = subprocess.run(
            [php, str(ROOT / "office-independent/tests/OfficeSalesBillingTest.php"), "--workspace-fixture", str(fixtures / "sales-invoice.html")],
            cwd=ROOT, capture_output=True, text=True, timeout=60,
        )
        if result.returncode:
            raise RuntimeError(f"Native sales fixture generation failed:\n{result.stdout}\n{result.stderr}")
        print(result.stdout.strip())
        # Preserve native PDF render examples alongside the existing browser artifacts.
        # These are generated by the production renderer using only fictitious data.
        if artifacts:
            for name, args in (
                ("OfficeSalesPdfTest.php", ["--pdf-fixtures", str(artifacts)]),
                ("OfficeSalesBillingTest.php", ["--sample", str(artifacts / "sales-term-example.pdf")]),
            ):
                result = subprocess.run(
                    [php, str(ROOT / "office-independent/tests" / name), *args],
                    cwd=ROOT, capture_output=True, text=True, timeout=60,
                )
                if result.returncode:
                    raise RuntimeError(f"Native PDF fixture generation failed ({name}):\n{result.stdout}\n{result.stderr}")
                print(result.stdout.strip())
        for fixture in FIXTURES:
            source = (fixtures / f"{fixture}.html").read_text()
            if "COMPANYCONTROL TEST FIXTURE" not in source or "office-shell" not in source:
                raise AssertionError(f"Unannotated or undecorated native view fixture: {fixture}")
            for width in (1440, 390):
                for theme in ("day", "night"):
                    case = f"{fixture}-{width}-{theme}"
                    page = work / f"{case}.html"
                    page.write_text(page_for(source, fixture, width, theme))
                    wrapper = work / f"{case}-viewport.html"
                    wrapper.write_text(wrapper_for(page, width, theme))
                    command = [browser, "--headless", "--disable-gpu", "--no-first-run", "--disable-background-networking",
                               "--force-device-scale-factor=1", f"--window-size={max(500, width)},1200",
                               "--virtual-time-budget=1500", "--dump-dom", "--user-data-dir=" + str(work / f"profile-{case}")]
                    if os.getuid() == 0:
                        command.append("--no-sandbox")
                    if artifacts:
                        command.append("--screenshot=" + str(artifacts / f"{case}.png"))
                    command.append(wrapper.as_uri())
                    try:
                        rendered = subprocess.run(command, cwd=ROOT, capture_output=True, text=True, timeout=60)
                    except subprocess.TimeoutExpired as error:
                        failures.append(f"{case}: Chromium timed out after 60s")
                        if artifacts:
                            (artifacts / f"{case}.log").write_text(str(error.stderr or ""))
                        continue
                    parser = ResultParser()
                    parser.feed(rendered.stdout)
                    try:
                        report = json.loads(parser.result)
                    except (ValueError, TypeError):
                        failures.append(f"{case}: browser returned no valid layout result (exit {rendered.returncode})")
                        if artifacts:
                            (artifacts / f"{case}.log").write_text(rendered.stderr)
                            (artifacts / f"{case}-failed-dom.html").write_text(rendered.stdout)
                        continue
                    if rendered.returncode:
                        report["failures"].append(f"Chromium exited with {rendered.returncode}")
                    reports.append(report)
                    failures.extend(f"{case}: {failure}" for failure in report["failures"])
                    print(f"WORKSPACE_BROWSER {case}: {'FAIL' if report['failures'] else 'PASS'}; "
                          f"viewport={report['viewport']} document={report['documentWidth']} cards={report['cardCount']}")
        if artifacts:
            (artifacts / "workspace-browser-report.json").write_text(json.dumps({
                "source": "Isolated PHP HTTP handlers, native project budget read-model render and shared navigation; fictitious data only",
                "reports": reports, "failures": failures,
            }, ensure_ascii=False, indent=2))
    if failures:
        raise AssertionError("CompanyControl workspace browser regression:\n" + "\n".join(failures))
    print("COMPANYCONTROL_WORKSPACE_BROWSER=PASS")


if __name__ == "__main__":
    main()
