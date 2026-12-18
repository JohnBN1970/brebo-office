<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Project/OfficeProjectPortfolioGantt.php';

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
checkGantt($window['from']->format('Y-m-d')==='2026-12-28'&&$window['weeks']===4,'validated window');
$compact=OfficeProjectPortfolioGantt::renderCompact([
 ['id'=>21,'title'=>'Project <compact>','status'=>'active','planned_start'=>'2026-12-27','planned_end'=>'2027-01-03','critical_note'=>'<unsafe>'],
 ['id'=>22,'title'=>'Onbekende planning','status'=>'active'],
 ['id'=>23,'title'=>'Afgerond project','status'=>'completed','planned_start'=>'2026-12-29','planned_end'=>'2026-12-31'],
],'/office-test',$window,[3600,0,null,7200]);
checkGantt(str_contains($compact,'W53')&&str_contains($compact,'2027'),'ISO year boundary');
checkGantt(str_contains($compact,'x1="2" x2="2"'),'standline actual day');
checkGantt(str_contains($compact,'<rect x="0" y="9" width="7" height="14"/>'),'clipped inclusive dates');
checkGantt(str_contains($compact,'overall-bar overall-red'),'critical source shown');
checkGantt(str_contains($compact,'Project &lt;compact&gt;')&&!str_contains($compact,'<unsafe>'),'safe text');
checkGantt(str_contains($compact,'Planning nog niet beschikbaar'),'missing source visible');
checkGantt(str_contains($compact,'<td>1,0</td><td>0,0</td><td>—</td><td>2,0</td>'),'zero and unknown capacity distinct');
checkGantt(!preg_match('/<style\b|\sstyle\s*=/i',$compact),'compact uses external CSS');
$open=OfficeProjectPortfolioGantt::window(['from'=>'2026-02-30','weeks'=>999],$today);
checkGantt($open['weeks']===13&&$open['from']->format('Y-m-d')==='2026-12-14','invalid range falls back');
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact([['id'=>23,'title'=>'Afgerond project','status'=>'completed']],'/office-test',$open),'Afgerond project'),'closed excluded by default');
$outside=OfficeProjectPortfolioGantt::window(['from'=>'2027-03-01','weeks'=>4],$today);
checkGantt(!str_contains(OfficeProjectPortfolioGantt::renderCompact($projects,'/office-test',$outside),'class="overall-standline"'),'no misleading standline outside period');
checkGantt(!str_contains($compact,'<script'),'no script without page nonce');
$interactive=OfficeProjectPortfolioGantt::renderCompact($projects,'/office-test',$open,null,false,'test-nonce');
checkGantt(str_contains($interactive,'<script nonce="test-nonce">') && str_contains($interactive,"addEventListener('dblclick'"),'CSP protected row navigation');
checkGantt(str_contains($interactive,'event.detail === 0') && str_contains($interactive,'event.preventDefault()'),'preserve keyboard links and select on mouse click');
echo "OVERALL_PLANNING_RENDER_TEST_OK\n";
