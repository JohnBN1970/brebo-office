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
checkGantt(str_contains($html, 'background:#b91c1c'), 'critical project has red bar');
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
checkGantt(!str_contains($invalid, 'portfolio-gantt-bar"'), 'invalid schedule has no bar');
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
// The plan reader must reject invalid and reversed dates before portfolio aggregation.
require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanReader.php';
$dateCheck = new ReflectionMethod(\\Brebo\\Office\\Project\\OfficeProjectPlanReader::class, 'validDate');
checkGantt($dateCheck->invoke(null, '2026-12-04') === true, 'valid schedule date accepted');
checkGantt($dateCheck->invoke(null, '2026-02-30') === false, 'impossible schedule date rejected');
checkGantt($dateCheck->invoke(null, '2026-12-04 10:00') === false, 'timestamp rejected as date');
checkGantt($dateCheck->invoke(null, '2026-13-01') === false, 'invalid month rejected');
echo "GANTT_RENDER_TEST_OK\\n";
