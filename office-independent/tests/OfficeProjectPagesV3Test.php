<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/Project/OfficeProjectPageStructure.php';
require_once __DIR__ . '/../src/Project/OfficeProjectPortfolioView.php';
require_once __DIR__ . '/../src/Project/OfficeProjectTrafficLight.php';
use Brebo\Office\Project\OfficeProjectPageStructure as S;
use Brebo\Office\Project\OfficeProjectPortfolioView as V;
$rows=[
 ['id'=>1,'code'=>'TEST-2026-001','title'=>'TEST - Renovatie 232 woningen','status'=>'preparation','building_count'=>1],
 ['id'=>2,'code'=>'X','title'=>'<script>alert(1)</script>','status'=>'active','building_count'=>2],
];
assert(S::statusLabel('preparation')==='Voorbereiding');
assert(S::statusLabel('')==='Niet vastgelegd');
assert(S::portfolioSummary($rows)===['projects'=>2,'buildings'=>3,'preparation'=>1,'active'=>1]);
assert(count(S::detailTabs())===6);
assert(S::detailTabs()['arbeid-inzet']==='Arbeid & Inzet');
$html=V::render($rows,'/office-test');
assert(!str_contains($html,'office-portfolio-kpis'));
assert(!str_contains($html,'office-portfolio-attention'));
assert(str_contains($html,'Projectenlijst'));
assert(str_contains($html,'/office-test/projecten/detail?id=1'));
assert(str_contains($html,'Voorbereiding'));
assert(!str_contains($html,'<script>'));
assert(!str_contains($html,'GOTIK'));
echo "PROJECT_PAGES_V3_FOUNDATION_OK\n";

require_once __DIR__ . '/../src/Project/OfficeProjectWorkspace.php';
$workspace = \Brebo\Office\Project\OfficeProjectWorkspace::class;
$available = array_fill_keys(['overzicht','gebouwen','werkvoorbereiding','wbs-rbs','uitvoering','werkbegroting','arbeid-inzet','inkoop','verkoop','dossier','vgm','extra-werk','planning','oplevering'], true);
$base = '/office-test/projecten/detail?id=42';
$main = $workspace::navigation($base,'overzicht',$available);
assert(substr_count($main,'<a') === 8);
assert(!str_contains($main,'Werkonderdelen'));
assert(!str_contains($main,'tab=wbs-rbs'));
assert($workspace::resolve('werk') === 'werkvoorbereiding');
assert($workspace::resolve('kickstart') === 'werkvoorbereiding');
assert($workspace::resolve('werkpakketten') === 'wbs-rbs');
assert($workspace::resolve('financieel') === 'werkbegroting');
assert($workspace::resolve('inzet') === 'arbeid-inzet');
assert($workspace::group('gebouwen') === 'overzicht');
$work = $workspace::navigation($base,'wbs-rbs',$available);
assert(substr_count($work,'<a') === 14);
assert(str_contains($work,'aria-current="page" href="/office-test/projecten/detail?id=42&amp;tab=werk">'));
assert(str_contains($work,'aria-current="page" href="/office-test/projecten/detail?id=42&amp;tab=wbs-rbs">'));
assert(strpos($work,'>Kickstart</span>') < strpos($work,'>Werkpakketten</span>'));
assert(substr_count($main,'class="project-workspace-tile"')===8);
assert(substr_count($work,'class="project-workspace-tile"')===14);
assert(substr_count($work,'<svg class="project-workspace-icon"')===14);
assert(str_contains($main,'Budgetbewaking') && str_contains($work,'Controle en afronding'));
$head=$workspace::heading('Project <test>','CRM-42',42,'Voorbereiding','G-123');
assert(str_contains($head,'Project &lt;test&gt;') && str_contains($head,'CRM-42') && str_contains($head,'G-123'));
assert(str_contains($head,'aria-label="Projectstatus">Voorbereiding'));
assert(substr_count($workspace::handoverSummary(5,2,1,2,1),'class="project-handover-metric"')===5);
unset($available['planning'],$available['oplevering']);
$limited = $workspace::navigation($base,'kickstart',$available);
assert(!str_contains($limited,'tab=planning'));
assert(!str_contains($limited,'tab=oplevering'));
assert(str_contains($limited,'>Kickstart</span>'));
assert(str_contains($limited,'>Werkpakketten</span>'));
assert(str_contains($limited,'id=42&amp;tab=werk'));
$controller = file_get_contents(__DIR__.'/../public/office-project.php');
assert(str_contains($controller,'OfficeProjectWorkspace::navigation($projectUrl, $activeTab, $tabs)'));
assert(str_contains($controller,'Vrijgeven aan OnSite'));
assert(str_contains($controller,'$activeTab === \'wbs-rbs\''));
assert(str_contains($controller,'OfficeProjectKickstartFormView::render'));
$phaseHtml=$workspace::phaseChevron('active');
assert(substr_count($phaseHtml,'aria-current="step"')===1);
assert(str_contains($phaseHtml,'class="phase-uitvoering active" aria-current="step"'));
assert(!str_contains($phaseHtml,'<form') && !str_contains($phaseHtml,'<button'));
assert(str_contains($workspace::phaseChevron('preparation'),'phase-voorbereiding active'));
assert(str_contains($workspace::phaseChevron('completed'),'phase-gereed active'));
assert(!str_contains($workspace::phaseChevron('cancelled'),'aria-current="step"'));
assert(!str_contains($workspace::phaseChevron('unknown'),'aria-current="step"'));
assert(str_contains($controller,'OfficeProjectWorkspace::phaseChevron((string)($project[\'status\']??\'\'))'));
assert(str_contains($controller,'/office-test/assets/office-forms.css'));
$marker=$workspace::reportMarker(42,123456,789012,'accepted');
assert(str_contains($marker,'cx="12.3456%" cy="78.9012%"'));
assert(str_contains($marker,'project-report-marker-accepted'));
assert(!str_contains($marker,'style=') && !str_contains($marker,'<style'));
assert($workspace::reportMarker(42,-1,100,'open')==='');
assert(str_contains($workspace::reportMarker(42,0,1000000,'recheck'),'project-report-marker-recheck'));
assert(str_contains($workspace::reportMarker(42,0,0,'<unsafe>'),'project-report-marker-open'));
assert(!str_contains($controller,' style="'));
$projectStyles=file_get_contents(__DIR__.'/../resources/office-project.css');
assert(str_contains($projectStyles,'.project-report-markers') && str_contains($projectStyles,'.project-report-marker-accepted'));
echo "PROJECT_WORKSPACE_NAVIGATION_OK\n";

require_once __DIR__.'/../src/Project/OfficeProjectDossier.php';
$dossierClass=\Brebo\Office\Project\OfficeProjectDossier::class;
assert(count($dossierClass::forTab('vgm'))===4);
assert($dossierClass::forTab('extra-werk')===['extra-werk'=>'Extra werk (signalering)']);
assert($dossierClass::accepts('spraak','audio/mp4'));
assert(!$dossierClass::accepts('spraak','text/plain'));
assert(!$dossierClass::accepts('foto','image/svg+xml'));
assert(!$dossierClass::accepts('document','text/html'));
$register=$dossierClass::render(42,'vgm','<csrf>',true,[
 ['id'=>8,'category'=>'toolbox','title'=>'<script>','created_at'=>'2026-12-10','original_filename'=>'a.txt','mime_type'=>'text/plain'],
 ['id'=>9,'category'=>'vergadering','title'=>'not-vgm','created_at'=>'2026-12-10','original_filename'=>'b.txt','mime_type'=>'text/plain'],
]);
assert(str_contains($register,'dossier_action'));
assert(str_contains($register,'value="&lt;csrf&gt;"'));
assert(str_contains($register,'&lt;script&gt;'));
assert(!str_contains($register,'not-vgm'));
assert(str_contains($register,'dossier_document=8'));
assert(!str_contains($dossierClass::render(42,'dossier','csrf',false,[]),'dossier_action'));
$packages=$workspace::packages([['id'=>5,'project_id'=>42,'code'=>'WP-1','title'=>'<script>','description'=>'werk']],$base,'csrf',true,true);
assert(str_contains($packages,'id=42&amp;node=5'));
assert(str_contains($packages,'name="breakdown_action" value="create_wbs"'));
assert(str_contains($packages,'&lt;script&gt;'));
assert(!str_contains($workspace::packages([],$base,'csrf',false,false),'create_wbs'));
echo "PROJECT_WORKSPACE_DOSSIER_VIEW_OK\n";

assert(str_contains($controller,'$projectHeadingHtml'));
assert(str_contains($controller,'if ($reportListReady &&'));
assert(str_contains($controller,'if ($rows===\'\') $handoverHtml.'));
assert(str_contains($controller,'OfficeProjectWorkspace::handoverSummary'));
echo "PROJECT_WORKSPACE_CARD_LAYOUT_OK\n";

assert(str_contains($packages,'class="project-package-card"')&&!str_contains($packages,'<table'));
assert(!str_contains($workspace::packages([],$base,'csrf',false,false),'+ Werkpakket aanmaken'));
assert(str_contains($register,'class="project-dossier-entry"')&&!str_contains($register,'<table'));
$categories=$dossierClass::categoryNavigation(42,'dossier','email','a&b');
assert(substr_count($categories,'class="project-category-card"')===10);
assert(str_contains($categories,'category=email&amp;q=a%26b'));
assert(substr_count($categories,'aria-current="page"')===1);
assert(substr_count($dossierClass::categoryNavigation(42,'vgm','toolbox'),'class="project-category-card"')===5);
assert($dossierClass::categoryNavigation(42,'extra-werk')==='');
$onsiteRoute='/office-test/projecten/onsite-meldingen?id=42';
$enabledCategories=$dossierClass::categoryNavigation(42,'dossier','spraak','',true);
assert(substr_count($enabledCategories,'class="project-category-card"')===10);
assert(substr_count($enabledCategories,'aria-current="page"')===1);
assert(!str_contains($enabledCategories,$onsiteRoute));
assert(substr_count($controller,'class="project-onsite-action"')===1);
assert(!str_contains($categories,'onsite-meldingen'));
assert(!str_contains($dossierClass::categoryNavigation(42,'vgm','toolbox','',true),'onsite-meldingen'));
assert(!isset($dossierClass::forTab('dossier')['onsite-meldingen']));
assert(str_contains($dossierClass::speechNotice(42,'spraak',true,true),'OnSite-functie bovenaan'));
assert(str_contains($dossierClass::speechNotice(42,'spraak',false,true),'nog niet vrijgegeven'));
assert(!str_contains($dossierClass::speechNotice(42,'spraak',false,false),$onsiteRoute));
assert(!str_contains($dossierClass::speechNotice(42,'spraak',false,false),'nog niet vrijgegeven'));
assert($dossierClass::speechNotice(42,'foto',true,true)==='');
echo "PROJECT_WORKSPACE_CONTENT_CARDS_OK\n";

$onsiteController=file_get_contents(__DIR__.'/../public/office-onsite-project-reports.php');
assert(str_contains($onsiteController,'project-onsite-canvas'));
assert(str_contains($onsiteController,'project-onsite-photo'));
assert(str_contains($onsiteController,'loading="lazy"'));
assert(str_contains($onsiteController,'managerPhoto($operatorId,$project'));
assert(str_contains($onsiteController,"?'inline':'attachment'"));
assert(str_contains($onsiteController,"media-src 'self'"));
assert(str_contains($onsiteController,'<audio controls preload="none"'));
assert(!str_contains($onsiteController,'<audio autoplay'));
assert(str_contains($onsiteController,'&amp;download=1'));
assert(str_contains($onsiteController,'voiceByteRange'));
assert(str_contains($onsiteController,'transcribe_voice'));
assert(str_contains($onsiteController,'OnSiteEmployeeLanguageClient::readiness()'));
echo "PROJECT_ONSITE_CANVAS_CONTRACT_OK\n";


// Native portfolio list, board and planschema share the deployed external assets.
// Keep all existing tests on authorization-independent rendering and source data.
require_once __DIR__.'/../src/Project/OfficeProjectPortfolioKanban.php';
require_once __DIR__.'/../src/Project/OfficeProjectPortfolioGantt.php';
$portfolioController=file_get_contents(__DIR__.'/../public/office-projects.php');
$portfolioCss=file_get_contents(__DIR__.'/../resources/office-project.css');
$themeCss=file_get_contents(__DIR__.'/../resources/office-theme.css');
$portfolioList=V::render($rows,'/office-test');
$portfolioBoard=\Brebo\Office\Project\OfficeProjectPortfolioKanban::render($rows,'/office-test');
$portfolioPlan=\Brebo\Office\Project\OfficeProjectPortfolioGantt::render($rows,'/office-test');
foreach ([$portfolioList,$portfolioBoard,$portfolioPlan] as $nativeHtml) {
    assert(!preg_match('/<style\b|\sstyle\s*=/i',$nativeHtml));
    assert(str_contains($nativeHtml,'/office-test/projecten/detail?id=1'));
    assert(!str_contains($nativeHtml,'<script>'));
}
assert(str_contains($portfolioBoard,'Fase nog niet vastgesteld'));
assert(str_contains($portfolioList,'office-traffic-dot-gray'));
assert(str_contains($portfolioPlan,'Planning nog niet beschikbaar'));
assert(str_contains($portfolioController,'href="/office-test/assets/office-project.css"'));
assert(str_contains($portfolioController,"style-src 'self';"));
foreach (['office-portfolio-page','office-portfolio-list-header','office-kanban-card','portfolio-gantt-bar-critical','portfolio-gantt-standline'] as $class) assert(str_contains($portfolioCss,$class));
foreach (['office-traffic-dot-red','office-traffic-dot-orange','office-traffic-dot-green','office-traffic-dot-gray','office-inzet-supplier-weeks'] as $class) assert(str_contains($themeCss,$class));
echo "PROJECT_PORTFOLIO_EXTERNAL_CSS_OK\n";
