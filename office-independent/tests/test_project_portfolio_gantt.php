<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioGantt.php';
require_once dirname(__DIR__) . '/src/Project/OfficeProjectTrafficLight.php';

use Brebo\Office\Project\OfficeProjectPortfolioGantt;

function checkGantt(bool $ok, string $message): void {
  if (!$ok) {
    fwrite(STDERR, "FAIL: {$message}\n");
    exit(1);
  }
}

$projects = [
  ['id'=>7, 'title'=>'Project <test>', 'status'=>'kritiek', 'planned_start'=>(new DateTimeImmutable('today'))->modify('-7 days')->format('Y-m-d'), 'planned_end'=>(new DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d'), 'critical_note'=>'Levering vertraagd'],
  ['id'=>8, 'title'=>'Zonder planning', 'status'=>'in wacht'],
];
$html = OfficeProjectPortfolioGantt::render($projects, '/office-test');
checkGantt(str_contains($html, 'portfolio-gantt-today'), 'standline present');
checkGantt(str_contains($html, 'Project &lt;test&gt;'), 'project title escaped');
checkGantt(!str_contains($html, 'Project <test>'), 'raw HTML rejected');
checkGantt(str_contains($html, '/office-test/projecten/detail?id=7'), 'detail route');
checkGantt(str_contains($html, 'Levering vertraagd'), 'critical note available');
checkGantt(str_contains($html, 'portfolio-gantt-bar-critical'), 'critical project has red bar class');
checkGantt(!preg_match('/<style\b|\sstyle\s*=/i',$html), 'native planschema must not render inline CSS');
$origin=(new DateTimeImmutable('today'))->modify('monday this week')->modify('-14 days');
$start=(new DateTimeImmutable('today'))->modify('-7 days');
$end=(new DateTimeImmutable('today'))->modify('+14 days');
$left=max(0,min(84,(int)$origin->diff($start)->format('%r%a')));
$right=max(0,min(84,(int)$origin->diff($end)->format('%r%a')+1));
$todayDay=(int)$origin->diff(new DateTimeImmutable('today'))->format('%r%a');
checkGantt(str_contains($html,'x1="'.$todayDay.'" y1="0" x2="'.$todayDay.'" y2="42"'),'standline geometry preserves source date');
checkGantt(str_contains($html,'<rect x="'.$left.'" y="13" width="'.($right-$left).'" height="17"/>'),'inclusive source dates and clipped SVG geometry');
$legacy=OfficeProjectPortfolioGantt::render($projects,'/office');
checkGantt(str_contains($legacy,'background:#b91c1c')&&str_contains($legacy,'style="--today:'),'legacy mount keeps existing presentation');
checkGantt(str_contains($html, 'Planning nog niet beschikbaar'), 'missing dates explicitly reported');
checkGantt(str_contains($html, 'In wacht'), 'status label');
$unsafe = OfficeProjectPortfolioGantt::render([
  ['id'=>9,'title'=>'Controle','status'=>'kritiek',
   'planned_start'=>(new DateTimeImmutable('today'))->format('Y-m-d'),
   'planned_end'=>(new DateTimeImmutable('today'))->modify('+2 days')->format('Y-m-d'),
   'critical_note'=>'<script>alert(1)</script>'],
], '/office-test');
checkGantt(!str_contains($unsafe, '<script>'), 'critical note HTML escaped');
checkGantt(str_contains($unsafe, '&lt;script&gt;'), 'critical note safely displayed');
checkGantt(str_contains($unsafe, 'title="&lt;script&gt;'), 'critical note shown on project hover');
$invalid = OfficeProjectPortfolioGantt::render([
  ['id'=>10,'title'=>'Ongeldige datum','status'=>'op schema',
   'planned_start'=>'2026-02-30','planned_end'=>'2026-03-02'],
], '/office-test');
checkGantt(str_contains($invalid, 'Planning nog niet beschikbaar'), 'invalid schedule never rendered as valid');
checkGantt(!str_contains($invalid, 'class="portfolio-gantt-bar '), 'invalid schedule has no bar');
$phases = OfficeProjectPortfolioGantt::render([
  ['id'=>11,'title'=>'Faseproject','status'=>'concept',
   'planned_start'=>(new DateTimeImmutable('today'))->modify('-7 days')->format('Y-m-d'),
   'planned_end'=>(new DateTimeImmutable('today'))->modify('+28 days')->format('Y-m-d'),
   'plan_items'=>[
     ['title'=>'DEMO-GANTT | Opname','status'=>'done',
      'planned_start'=>(new DateTimeImmutable('today'))->modify('-7 days')->format('Y-m-d'),
      'planned_end'=>(new DateTimeImmutable('today'))->modify('+2 days')->format('Y-m-d')],
     ['title'=>'DEMO-GANTT | Levering','status'=>'critical','critical_note'=>'Faselevering vertraagd',
      'planned_start'=>(new DateTimeImmutable('today'))->modify('+4 days')->format('Y-m-d'),
      'planned_end'=>(new DateTimeImmutable('today'))->modify('+14 days')->format('Y-m-d')],
   ]],
], '/office-test');
checkGantt(!str_contains($phases, 'DEMO-GANTT | Opname'), 'subtasks hidden in portfolio');
checkGantt(str_contains($phases, 'DEMO-GANTT | Levering'), 'risk phase visible only in hover text');
checkGantt(str_contains($phases, 'Faselevering vertraagd'), 'risk reason shown');
checkGantt(str_contains($phases, 'portfolio-gantt-risk-panel'), 'accessible risk popover');
checkGantt(substr_count($phases, 'class="portfolio-gantt-row"') === 2, 'only header and project row');
checkGantt(str_contains($phases, 'W'.(new DateTimeImmutable('monday this week'))->modify('-14 days')->format('W / o')), 'year included in timeline');
echo "GANTT_RENDER_TEST_OK\n";


$today=new DateTimeImmutable('2026-12-30',new DateTimeZone('Europe/Amsterdam'));
$window=OfficeProjectPortfolioGantt::window(['from'=>'2026-12-28','weeks'=>'4','scope'=>'all','mode'=>'capacity'],$today);
checkGantt($window['from']->format('Y-m-d')==='2026-12-28'&&$window['weeks']===4&&$window['range']==='4','validated weekly window');
$fourYearWindow=OfficeProjectPortfolioGantt::window([],$today);
checkGantt($fourYearWindow['range']==='4y'&&$fourYearWindow['from']->format('Y-m-d')==='2026-01-01'&&$fourYearWindow['months']===48,'default four-year monthly overview');
$fourYearHtml=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>31,'title'=>'Vierjaarsproject','status'=>'active','planned_start'=>'2026-01-01','planned_end'=>'2029-12-31'],
],'/office-test',$fourYearWindow);
checkGantt(str_contains($fourYearHtml,'overall-months-48')&&substr_count($fourYearHtml,'colspan="12"')===4,'four calendar years grouped by month');
checkGantt(str_contains($fourYearHtml,'2026')&&str_contains($fourYearHtml,'2029')&&str_contains($fourYearHtml,'jan')&&str_contains($fourYearHtml,'dec'),'Dutch monthly labels and four-year range');
checkGantt(str_contains($fourYearHtml,'<rect x="0" y="9" width="4800" height="14"/>'),'four-year project bar spans full monthly range');
$pastProjectHtml=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>32,'title'=>'Project buiten periode','status'=>'active','planned_start'=>'2025-01-01','planned_end'=>'2025-12-31'],
],'/office-test',$fourYearWindow);
checkGantt(str_contains($pastProjectHtml,'Project buiten periode')&&str_contains($pastProjectHtml,'Buiten periode'),'out-of-period project label is independent of today\'s position');
$capacityFourYear=OfficeProjectPortfolioGantt::window(['range'=>'4y','mode'=>'capacity'],$today);
checkGantt($capacityFourYear['range']==='13'&&$capacityFourYear['weeks']===13,'weekly planned-hours mode resets from four-year view');
$compact=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>21,'title'=>'Project <compact>','status'=>'active','planned_start'=>'2026-12-27','planned_end'=>'2027-01-03','critical_note'=>'<unsafe>'],
 ['id'=>22,'title'=>'Onbekende planning','status'=>'active'],
 ['id'=>23,'title'=>'Afgerond project','status'=>'completed','planned_start'=>'2026-12-29','planned_end'=>'2026-12-31'],
],'/office-test',$window,[3600,0,null,7200]);
checkGantt(str_contains($compact,'W53')&&str_contains($compact,'2027'),'ISO year boundary');
checkGantt(str_contains($compact,'x1="28.571" x2="28.571"'),'weekly standline fractional position');
checkGantt(str_contains($compact,'<rect x="0" y="9" width="100" height="14"/>'),'clipped inclusive weekly dates');
checkGantt(str_contains($compact,'overall-gray')&&str_contains($compact,'&lt;unsafe&gt;'),'unknown progress stays gray while registered risk detail remains visible and escaped');
checkGantt(str_contains($compact,'Project &lt;compact&gt;')&&!str_contains($compact,'<unsafe>'),'safe text');
checkGantt(str_contains($compact,'Planning nog niet beschikbaar'),'missing source visible');
checkGantt(str_contains($compact,'<td>1,0</td><td>0,0</td><td>—</td><td>2,0</td>'),'zero and unknown capacity distinct');
checkGantt(!preg_match('/<style\b|\sstyle\s*=/i',$compact),'compact uses external CSS');
$weekProject=['id'=>81,'title'=>'Weekproef','status'=>'active','planned_start'=>'2026-12-28',
 'planned_end'=>'2027-01-10','planning_source'=>'wbs','plan_items'=>[
 ['starts_at'=>'2026-12-28 08:00:00','ends_at'=>'2026-12-28 16:00:00','status'=>'in_progress','planned_minutes'=>480],
 ['starts_at'=>'2027-01-03 22:00:00','ends_at'=>'2027-01-04 02:00:00','status'=>'planned','planned_minutes'=>240]],
 'progress_summary'=>['available'=>true,'fresh'=>true,'actual_percent'=>25,'planned_percent'=>50,
 'delta_percent_points'=>-25,'observed_at'=>'2026-12-30 10:00:00']];
$weekBoard=OfficeProjectPortfolioGantt::renderCompact([$weekProject],'/office-test',$window,null,false,null,false,
 [[81=>21600,82=>72000],[],null,[]]);
checkGantt(str_contains($weekBoard,'0,5 wk achter'),'Two inclusive ISO weeks across New Year');
checkGantt(str_contains($weekBoard,'10,0<br>6,0<br><strong>4,0</strong>'),'Only own scheduled shifts count');
checkGantt(str_contains($weekBoard,'2,0<br>0,0<br><strong>2,0</strong>'),'Split overnight work across weeks');
checkGantt(str_contains($weekBoard,'0,0<br>—<br><strong>—</strong>'),'Unknown shifts do not imply zero');
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact([$weekProject],'/office-test',$fourYearWindow),'wk achter'),'Keep overall in percentages');
$weekProject['plan_items'][0]['status']='draft';
$weekProject['planning_draft_count']=1;
$early=$weekProject;
$early['plan_items'][1]['status']='draft';
$early['planning_draft_count']=2;
unset($early['progress_summary']);
$earlyBoard=OfficeProjectPortfolioGantt::renderCompact([$early],'/office-test',$window);
checkGantt(str_contains($earlyBoard,'overall-bar overall-preview')&&str_contains($earlyBoard,'12,0 uur begroot')&&str_contains($earlyBoard,'Concepturen</td><td>10,0</td><td>2,0</td>'),'Preview before release');
$early['plan_items'][0]['planned_minutes']=0;
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact([$early],'/office-test',$window),'overall-bar overall-preview'),'Incomplete labor remains unknown');
$draftBoard=OfficeProjectPortfolioGantt::renderCompact([$weekProject],'/office-test',$window,null,false,null,false,[[81=>21600]]);
checkGantt(str_contains($draftBoard,'—<br>6,0<br><strong>—</strong>')&&!str_contains($draftBoard,'wk achter'),'Do not forecast from drafts');
$open=OfficeProjectPortfolioGantt::window(['from'=>'2026-02-30','weeks'=>999],$today);
checkGantt($open['range']==='4y'&&$open['weeks']===0&&$open['from']->format('Y-m-d')==='2026-01-01','invalid range falls back to safe four-year overview');
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact([['id'=>23,'title'=>'Afgerond project','status'=>'completed']],'/office-test',$open),'Afgerond project'),'closed excluded by default');
$outside=OfficeProjectPortfolioGantt::window(['from'=>'2027-03-01','weeks'=>4],$today);
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact($projects,'/office-test',$outside),'class="overall-standline"'),'no misleading standline outside period');
checkGantt(!str_contains($compact,'<script'),'no script without page nonce');
checkGantt(str_contains($compact,'Geplande uren') && !str_contains($compact,'>Capaciteit</a>'),'do not call gross scheduled hours capacity');
checkGantt(str_contains($compact,'geen capaciteits- of bezettingsgraad'),'capacity limitation explicit');
checkGantt(!str_contains($compact,'Sorteren') && !str_contains($compact,'Groeperen'),'keep overall toolbar compact');
$plannedStatus=\Brebo\Office\Project\OfficeProjectTrafficLight::assess([
  'status'=>'active','plan_items'=>[['status'=>'planned']]
]);
checkGantt($plannedStatus['color']==='gray' && $plannedStatus['label']==='Nog niet beoordeeld','planned activities are not evidence of being on schedule');
$explicitOnTrack=\Brebo\Office\Project\OfficeProjectTrafficLight::assess([
  'status'=>'active','plan_items'=>[['status'=>'ontrack'],['status'=>'op schema']]
]);
checkGantt($explicitOnTrack['color']==='green' && $explicitOnTrack['label']==='Op schema','green requires explicit on-track assessment');
$allDone=\Brebo\Office\Project\OfficeProjectTrafficLight::assess([
  'status'=>'active','plan_items'=>[['status'=>'done'],['status'=>'gereed']]
]);
checkGantt($allDone['color']==='gray' && $allDone['label']==='Activiteiten afgerond','completed activities do not imply project was on schedule');
$projectStatus=\Brebo\Office\Project\OfficeProjectTrafficLight::assess(['status'=>'op schema','plan_items'=>[]]);
checkGantt($projectStatus['color']==='green','explicit project-level on-track status remains green');
$interactive=OfficeProjectPortfolioGantt::renderCompact($projects,'/office-test',$open,null,false,'test-nonce');
checkGantt(str_contains($interactive,'<script nonce="test-nonce">') && str_contains($interactive,"addEventListener('dblclick'"),'CSP protected row navigation');
checkGantt(str_contains($interactive,'event.detail===0') && str_contains($interactive,'event.preventDefault()'),'preserve keyboard row selection');
checkGantt(str_contains($interactive,"event.target.closest('a,details,button,input,select,textarea')"),'normal project name and timeline links are not intercepted');

$interactive=OfficeProjectPortfolioGantt::renderCompact($projects,'/office-test',$window,null,false,'fixture-nonce');
checkGantt(str_contains($interactive,'<script nonce="fixture-nonce">'),'row interaction script is bound to the page CSP nonce');
checkGantt(str_contains($interactive,"event.target.closest('a,details,button,input,select,textarea')"),'project-name and timeline links are not intercepted by row selection');
checkGantt(str_contains($interactive,'event.detail===0')&&str_contains($interactive,'event.preventDefault()'),'keyboard activation is not intercepted by row selection');
checkGantt(str_contains($interactive,"pointer.type==='touch'")&&str_contains($interactive,'window.location.assign(target.dataset.projectUrl)'),'touch and double-click open the selected project');
checkGantt(str_contains($interactive,'href="/office-test/projecten/detail?id=7"'),'compact project row keeps a direct project link');
$progressBoard=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>41,'title'=>'Voortgang aantoonbaar','status'=>'active','planned_start'=>'2026-01-01','planned_end'=>'2029-12-31',
  'progress_summary'=>['available'=>true,'actual_percent'=>62.5,'planned_percent'=>50.0,'delta_percent_points'=>12.5,
    'observed_at'=>'2026-12-19 10:00:00','color'=>'darkgreen','reason'=>'Voor op lineaire kalenderreferentie']],
 ['id'=>42,'title'=>'Einddatum verstreken','status'=>'active','planned_start'=>'2025-01-01','planned_end'=>'2025-12-31',
  'progress_summary'=>['available'=>false,'color'=>'purple','reason'=>'Einddatum aantoonbaar verstreken']],
 ['id'=>43,'title'=>'Geen voortgangsbewijs','status'=>'active','planned_start'=>'2026-01-01','planned_end'=>'2029-12-31',
  'progress_summary'=>['available'=>false,'color'=>'gray','reason'=>'Voortgangsbewijs ontbreekt']],
],'/office-test',$fourYearWindow);
checkGantt(str_contains($progressBoard,'overall-darkgreen'),'BREBO dark green means verified ahead of linear calendar reference');
checkGantt(str_contains($progressBoard,'overall-purple'),'BREBO purple remains the overdue/behind state');
checkGantt(str_contains($progressBoard,'overall-gray'),'unknown progress remains gray');
checkGantt(str_contains($progressBoard,'Werkelijk 62,5%')&&str_contains($progressBoard,'kalenderreferentie 50,0%'),'show actual and planned progress separately');
checkGantt(str_contains($progressBoard,'procentpunt'),'show variance in percentage points');
checkGantt(str_contains($progressBoard,'class="overall-actual-progress"'),'show actual progress as an inner progress bar');
checkGantt(str_contains($progressBoard,'Voortgang niet beschikbaar'),'do not invent missing percentages');
checkGantt(str_contains($progressBoard,'</details><span class="overall-progress-value">62,5% werkelijk'),'Keep actual progress visible beside the timeline');
checkGantt(!preg_match('~<td[^>]*class="overall-track"[^>]*>[^<]*(?:(?!</td>).)*overall-progress-value~s',$progressBoard),'Progress must not overlap SVG bars');
$completedEarlyBoard=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>45,'title'=>'Werk aantoonbaar op tijd afgerond','status'=>'active','planned_start'=>'2025-01-01','planned_end'=>'2025-12-31',
  'progress_summary'=>['available'=>true,'actual_percent'=>100.0,'planned_percent'=>100.0,'delta_percent_points'=>0.0,
    'all_done'=>true,'overdue'=>false,'observed_at'=>'2025-12-20 10:00:00','color'=>'darkgreen','reason'=>'Alle werkpakketten aantoonbaar tijdig afgerond']],
],'/office-test',$fourYearWindow);
preg_match('/<tr class="overall-project-row" data-project-url="[^"]*id=45".*?<\/tr>/s',$completedEarlyBoard,$completedEarlyRow);
checkGantt(isset($completedEarlyRow[0])&&str_contains($completedEarlyRow[0],'overall-darkgreen')
  &&!str_contains($completedEarlyRow[0],'overall-purple'),
  'verified early completion is not relabelled overdue after the planned end date');
$octoberWindow=OfficeProjectPortfolioGantt::window(['from'=>'2026-10-05','range'=>'4'],$today);
$pastProgressEndpoint=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>44,'title'=>'Voortgang voor zichtvenster','status'=>'active','planned_start'=>'2026-01-01','planned_end'=>'2026-12-31',
  'progress_summary'=>['available'=>true,'actual_percent'=>50.0,'planned_percent'=>48.0,'delta_percent_points'=>2.0,
    'observed_at'=>'2026-12-19 10:00:00','color'=>'darkgreen','reason'=>'Voor op lineaire kalenderreferentie']],
],'/office-test',$octoberWindow);
checkGantt(!str_contains($pastProgressEndpoint,'class="overall-actual-progress"'),
  'progress endpoint before visible window must not be redrawn across the visible fragment');
echo "OVERALL_PLANNING_RENDER_TEST_OK\n";

require_once dirname(__DIR__).'/src/Project/OfficeProjectPortfolioSourceSnapshot.php';
use Brebo\Office\Project\OfficeProjectPortfolioSourceSnapshot as Snapshot;
$sourceProject=['id'=>8,'code'=>'PB25-0001','title'=>'Bron <test>','status'=>'completed','critical_note'=>'Actueel niet als bronlabel'];
$sourceMemo=['source_key'=>'PB25-0001','source_snapshot_date'=>Snapshot::DATE,'source_sha256'=>Snapshot::HASH,
 'source_system'=>'BREBO_Planbord_Compleet_Definitief-v25','import_classification'=>'FICTITIOUS_OFFICE_TEST_SOURCE_SNAPSHOT',
 'project_name'=>'Bron <test>','planned_start_date'=>'2026-01-01','planned_end_date'=>'2026-12-31',
 'source_actual_progress_percent'=>62.5,'source_plan_progress_percent'=>50.0,'source_status'=>'Op schema',
 'financials'=>['planboard_total_budget'=>'PRIVATE_FINANCIAL_VALUE']];
$sourceProject['source_snapshot']=Snapshot::project($sourceProject,$sourceMemo);
checkGantt($sourceProject['source_snapshot']['color']==='darkgreen','source comparator uses both original source percentages');
checkGantt(!isset($sourceProject['source_snapshot']['financials']),'source projection excludes finances');
$sourceWindow=OfficeProjectPortfolioGantt::window(['mode'=>'source','scope'=>'open','filter'=>'kritiek'],$today);
checkGantt($sourceWindow['today']->format('Y-m-d')===Snapshot::DATE,'historic standline uses source date instead of current date');
$sourceBoard=OfficeProjectPortfolioGantt::renderCompact([$sourceProject,['id'=>6,'title'=>'Niet uit bron','status'=>'active']],'/office-test',$sourceWindow);
checkGantt(str_contains($sourceBoard,'Historische stand · 24-11-2026')&&str_contains($sourceBoard,'geen vastgestelde basisplanning of actuele voortgang'),'source mode explicitly historical and unestablished');
checkGantt(str_contains($sourceBoard,'class="overall-bar overall-darkgreen"')&&str_contains($sourceBoard,'62,5% werkelijk · 50,0% gepland (bron)'),'historical bar and progress percentages visible');
checkGantt(str_contains($sourceBoard,'Bron &lt;test&gt;')&&!str_contains($sourceBoard,'Bron <test>')&&!str_contains($sourceBoard,'Niet uit bron')&&!str_contains($sourceBoard,'PRIVATE_FINANCIAL_VALUE'),'no unrelated project, unescaped title or finance disclosure');
checkGantt(!str_contains($sourceBoard,'Projectbewaking:')&&!str_contains($sourceBoard,'Actueel niet als bronlabel'),'historical view never mixes current operating risk');
checkGantt(!preg_match('/<style\b|\sstyle\s*=/i',$sourceBoard),'source mode uses existing CSS');
checkGantt(stripos($sourceBoard, 'Bronplanning')===false, 'historical tab avoids obsolete terminology');
$referenceFixtures = [
  ['id'=>71,'title'=>'Historisch met datum','status'=>'active',
   'source_snapshot'=>['start'=>'2026-01-05','end'=>'2026-11-30','actual'=>99.0,'plan'=>50.0,'color'=>'darkgreen']],
  ['id'=>72,'title'=>'Historisch zonder datum','status'=>'active',
   'source_snapshot'=>['start'=>null,'end'=>null,'actual'=>10.0,'plan'=>20.0,'color'=>'gray']],
  ['id'=>73,'title'=>'Actuele WBS-datums','status'=>'active','planned_start'=>'2026-12-01','planned_end'=>'2027-01-05',
   'source_snapshot'=>['start'=>'2026-01-05','end'=>'2026-11-30','actual'=>99.0,'plan'=>50.0,'color'=>'darkgreen'],
   'progress_summary'=>['available'=>true,'actual_percent'=>90.0,'planned_percent'=>80.0,'delta_percent_points'=>10.0,
      'observed_at'=>'2026-12-30 10:00:00','color'=>'darkgreen']],
  ['id'=>74,'title'=>'Kritieke melding','status'=>'active','planned_start'=>'2026-12-01','planned_end'=>'2027-01-05','critical_note'=>'Fictieve blokkade'],
  ['id'=>75,'title'=>'Concept voorbij einddatum','status'=>'active','planned_start'=>'2026-01-05','planned_end'=>'2026-11-30',
   'planning_source'=>'wbs','planning_draft_count'=>1],
];
$currentBoard = OfficeProjectPortfolioGantt::renderCompact($referenceFixtures,'/office-test',$fourYearWindow);
checkGantt(str_contains($currentBoard,'Vandaag · 30-12-2026') && !str_contains($currentBoard,'99,0%'),'current reference date and no historic actual percentage');
checkGantt(str_contains($currentBoard,'Historische datumreferentie; actuele planning niet vastgesteld'),'historical dates explicitly not approved');
checkGantt(str_contains($currentBoard,'05-01-2026 / 30-11-2026')&&str_contains($currentBoard,'Niet vastgesteld'),'retain real historic dates without inventing missing pair');
checkGantt(str_contains($currentBoard,'01-12-2026 / 05-01-2027')&&str_contains($currentBoard,'90,0% werkelijk'),'current WBS dates and progress take precedence');
checkGantt(substr_count($currentBoard,'class="overall-bar overall-gray"')===3 && substr_count($currentBoard,'class="overall-bar overall-red"')===0,'historic, concept and unknown progress neutral; risk separate');
checkGantt(substr_count($currentBoard,'class="overall-standline"')===5 && substr_count($currentBoard,'class="overall-actual-progress"')===1,'today line for every row and only current verified progress fill');
checkGantt(stripos($currentBoard,'Bronplanning')===false && str_contains($currentBoard,'Overallplanning'),'current board terminology');
checkGantt(!str_contains($currentBoard,'>Historische stand</a>') && !str_contains($currentBoard,'mode=source'), 'current planning offers no separate historical tab');

$liveFixtures=$referenceFixtures;
$liveFixtures[2]['planning_source']='wbs';
$liveFixtures[2]['plan_items']=[['status'=>'in_progress']];
$liveFixtures[2]['progress_summary']['fresh']=false;
$liveBoard=OfficeProjectPortfolioGantt::renderCompact($liveFixtures,'/office-test',$fourYearWindow,null,false,'fixture-nonce',true);
checkGantt(str_contains($liveBoard,'Automatische verversing elke minuut')&&str_contains($liveBoard,'window.setInterval(')&&str_contains($liveBoard,'window.location.reload()'),'live board re-reads current authorized source periodically');
checkGantt(str_contains($liveBoard,'document.hidden')&&str_contains($liveBoard,'search.value!==search.defaultValue'),'refresh preserves hidden and edited search state');
checkGantt(str_contains($liveBoard,'id=73&amp;tab=uitvoering')&&str_contains($liveBoard,'id=71&amp;tab=planning'),'link to existing actual entry or planning, not duplicate entry');
checkGantt(str_contains($liveBoard,'Actualisatie nodig') && substr_count($liveBoard,'class="overall-actual-marker"')===1,'stale observation distinguished and only native actual progress marked');
$demoBoard=OfficeProjectPortfolioGantt::renderCompact($liveFixtures,'/office-test',$fourYearWindow,null,true,'fixture-nonce',true);
checkGantt(!str_contains($demoBoard,'window.setInterval(')&&!str_contains($demoBoard,'tab=uitvoering'),'demo cannot provide live progress entry');
$historicalBoard=OfficeProjectPortfolioGantt::renderCompact([$sourceProject],'/office-test',$sourceWindow,null,false,'fixture-nonce',true);
checkGantt(!str_contains($historicalBoard,'window.setInterval(')&&!str_contains($historicalBoard,'tab=uitvoering'),'historical audit remains non-live');

checkGantt(!str_contains($sourceBoard,'>Historische stand</a>') && str_contains($sourceBoard,'>Overallplanning</a>'), 'historical audit deep link remains read-only and offers return to overallplanning');

checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['source_sha256'=>str_repeat('a',64)]))===null,'unverified workbook hash rejected');
checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['source_key'=>'PB25-0002']))===null,'another project identity rejected');
checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['project_name'=>'Other']))===null,'mismatched project title rejected');
$withoutDates=$sourceProject;
$withoutDates['source_snapshot']=Snapshot::project($sourceProject,array_replace($sourceMemo,['planned_start_date'=>null,'planned_end_date'=>null]));
$noDatesBoard=OfficeProjectPortfolioGantt::renderCompact([$withoutDates],'/office-test',$sourceWindow);
checkGantt(!str_contains($noDatesBoard,'class="overall-bar ')&&str_contains($noDatesBoard,'62,5% werkelijk')&&str_contains($noDatesBoard,'Onvolledig'),'missing dates never invented; source percent remains visible');
checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['source_actual_progress_percent'=>40]))['color']==='purple','source behind is purple');
checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['source_actual_progress_percent'=>50]))['color']==='green','source on track is green');
checkGantt(Snapshot::project($sourceProject,array_replace($sourceMemo,['source_actual_progress_percent'=>101]))['color']==='gray','invalid progress remains unknown');
$qbuild=['id'=>7,'code'=>'CRM-DIRECT-11','title'=>'Loevesteinlaan glas vervangen'];
checkGantt(Snapshot::project($qbuild,array_replace($sourceMemo,['source_key'=>'PB25-0009','project_name'=>'Loevestein / Qbuild']))!==null,'existing project source memo included with explicit identity');
checkGantt(Snapshot::project(array_replace($qbuild,['id'=>77]),array_replace($sourceMemo,['source_key'=>'PB25-0009','project_name'=>'Loevestein / Qbuild']))===null,'Qbuild reuse cannot point to another project');
// Regression of the read-only projection using the same query on in-memory PDO.
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE office_projectmanager_records (id INTEGER PRIMARY KEY,project_id INTEGER,record_type TEXT,record_key TEXT,archived_at TEXT,payload TEXT)');
$insert=$db->prepare('INSERT INTO office_projectmanager_records(project_id,record_type,record_key,archived_at,payload) VALUES(?,?,?,?,?)');
$insert->execute([8,'memo','pb25-v25',null,json_encode($sourceMemo)]);
$insert->execute([7,'memo','pb25-v25',null,json_encode(array_replace($sourceMemo,['source_key'=>'PB25-0009','project_name'=>'Loevestein / Qbuild']))]);
$insert->execute([8,'memo','pb25-v25','2026-12-01',json_encode($sourceMemo)]);
$read=Snapshot::read($db,[$sourceProject]);
checkGantt($read===[],'unverified synthetic memo never presented as imported history');
checkGantt(!Snapshot::verified($sourceMemo),'source label alone is not import evidence');
checkGantt(Snapshot::fingerprint(['b'=>[1.0,1.25,null],'a'=>'Test / é'])==='3435d58cff9a30514465aec69bd2dc9ad176a5133dac4d6db505cf2b776c5bd5','canonical source digest contract');
checkGantt(Snapshot::fingerprint(['a'=>'Test / é','b'=>[1,1.25,null]])===Snapshot::fingerprint(['b'=>[1.0,1.25,null],'a'=>'Test / é']),'storage order and integer spelling independent');
require_once dirname(__DIR__).'/src/Project/OfficeProjectmanagerRepository.php';
$reservedRepo=new \Brebo\Office\Project\OfficeProjectmanagerRepository($db);
foreach (['pb25-v25','PB25-V25'] as $reservedKey) {
  try { $reservedRepo->save(8,1,'memo',$reservedKey,'Bron',$sourceMemo,0); checkGantt(false,'reserved historical key unexpectedly writable'); }
  catch (DomainException $e) { checkGantt($e->getMessage()==='Historische bronregistratie is alleen-lezen.','generic writes to reserved historical record denied'); }
}

$insert->execute([8,'memo','pb25-v25',null,json_encode($sourceMemo)]);
checkGantt(Snapshot::read($db,[$sourceProject])===[],'ambiguous active memo fails closed');
echo "PLANBOARD_V25_SOURCE_VIEW_TEST_OK\n";

// Wallboard regression: authorized titles and real rendering, not only legend entries.
$wallWindow=OfficeProjectPortfolioGantt::window(['from'=>'2026-12-28','range'=>'4','mode'=>'planning','scope'=>'all'],new DateTimeImmutable('2026-12-30',new DateTimeZone('Europe/Amsterdam')));
$wallBase=['id'=>901,'title'=>'Wallboard <fictief>','status'=>'active','planned_start'=>'2026-12-28','planned_end'=>'2027-01-15','critical_note'=>'PRIVATE-RISK'];
foreach (['green','darkgreen','red','purple','gray'] as $expectedColor) {
  $fixture=$wallBase;
  [$actual,$planned,$delay]=match($expectedColor) {'green'=>[50.0,50.0,0.0],'darkgreen'=>[70.0,50.0,-3.0],'red'=>[30.0,50.0,3.0],'purple'=>[0.0,80.0,12.0],default=>[0.0,0.0,0.0]};
  $fixture['progress_summary']=$expectedColor==='gray'
    ? ['available'=>false,'color'=>'gray','reason'=>'Voortgangsbewijs ontbreekt']
    : ['available'=>true,'fresh'=>true,'actual_percent'=>$actual,'planned_percent'=>$planned,'delta_percent_points'=>$actual-$planned,'delay_days'=>$delay,
      'observed_at'=>'2026-12-30 10:00:00','all_done'=>false,'overdue'=>false,'color'=>$expectedColor];
  $wall=OfficeProjectPortfolioGantt::renderCompact([$fixture],'/office-test',$wallWindow,null,false,null,false,[],true);
  $overall=OfficeProjectPortfolioGantt::renderCompact([$fixture],'/office-test',$wallWindow);
  checkGantt(str_contains($wall,'Wallboard &lt;fictief&gt;')&&!str_contains($wall,'Wallboard <fictief>'),'authorized title visible and escaped');
  checkGantt(str_contains($wall,'<g class="overall-bar overall-'.$expectedColor.'">'),'wallboard SVG bar uses actual color '.$expectedColor);
  checkGantt(str_contains($overall,'<a class="overall-bar overall-'.$expectedColor.'"'),'overallplanning matches wallboard '.$expectedColor);
  checkGantt(!str_contains($wall,'/projecten/detail?id=901')&&!str_contains($wall,'PRIVATE-RISK'),'wallboard remains read-only without private risk details');
  checkGantt(str_contains($wall,'class="overall-standline"'),'wallboard retains the standline');
}
$draftWall=array_replace($wallBase,['planning_source'=>'wbs','planning_draft_count'=>1,'planning_missing_dates'=>0,
  'plan_items'=>[['status'=>'draft','planned_minutes'=>480,'starts_at'=>'2026-12-28 08:00:00','ends_at'=>'2026-12-28 16:00:00']],
  'progress_summary'=>['available'=>false,'color'=>'gray','reason'=>'WBS bevat conceptactiviteiten']]);
$draftHtml=OfficeProjectPortfolioGantt::renderCompact([$draftWall],'/office-test',$wallWindow,null,false,null,false,[],true);
checkGantt(str_contains($draftHtml,'<g class="overall-bar overall-gray">')&&!str_contains($draftHtml,'<g class="overall-bar overall-preview">'),'unknown concept is gray on wallboard, not a progress claim');
checkGantt(str_contains($draftHtml,'Conceptplanning'),'explicit explanation for draft planning');
echo "WALLBOARD_NAMES_AND_BAR_COLORS=PASS\n";
