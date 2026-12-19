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
