<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/Project/OfficeProjectPlanningGantt.php';

use Brebo\Office\Project\OfficeProjectPlanningGantt;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$empty = OfficeProjectPlanningGantt::render([]);
check(str_contains($empty, 'Vul start- en einddatums in'), 'Missing empty state');

$rows = [
    ['code'=>'A-010', 'title'=>'Werkvoorbereiding', 'starts_at'=>'2026-12-07 08:00:00', 'ends_at'=>'2026-12-08 16:00:00'],
    ['code'=>'A-020', 'title'=>'Montage <script>alert(1)</script>', 'starts_at'=>'2026-12-09 08:00:00', 'ends_at'=>'2026-12-10 16:00:00'],
    ['code'=>'A-030', 'title'=>'Nog niet gepland', 'starts_at'=>null, 'ends_at'=>null],
];
$rows[0]['status']='planned';
$rows[1]['status']='in_progress';
$html = OfficeProjectPlanningGantt::render($rows, new DateTimeImmutable('2026-12-09 12:00:00',new DateTimeZone('Europe/Amsterdam')));
check(str_contains($html, 'A-010 Werkvoorbereiding'), 'First activity absent');
check(str_contains($html, 'A-020 Montage'), 'Second activity absent');
check(!str_contains($html, '<script>'), 'HTML injection possible');
check(str_contains($html, '&lt;script&gt;'), 'Title not escaped');
check(!str_contains($html, 'A-030'), 'Unscheduled row incorrectly rendered');
check(substr_count($html, '<tr>') === 3, 'Unexpected row count');
check(str_contains($html, 'x="0.0000"'), 'First activity should start at zero');
check(substr_count($html, 'class="project-plan-today"')===2, 'Standline missing');
check(substr_count($html, 'class="project-plan-bar project-plan-late"')===1, 'Overdue status incorrect');
check(substr_count($html, 'class="project-plan-bar project-plan-unknown"')===1, 'Unknown progress must remain neutral');
check(!str_contains($html,' style='), 'Inline style prohibited');
check(str_contains($html,'1 activiteiten zonder geldige planning'), 'Undated activity notice missing');
$outside=OfficeProjectPlanningGantt::render($rows,new DateTimeImmutable('2026-12-20 12:00:00',new DateTimeZone('Europe/Amsterdam')));
check(!str_contains($outside,'class="project-plan-today"'), 'Standline outside period must not imply a false date');
$zone=new DateTimeZone('Europe/Amsterdam');
$now=new DateTimeImmutable('2026-12-09 12:00:00',$zone);
$activity=['code'=>'P-1','title'=>'Montage','starts_at'=>'2026-12-09 08:00:00','ends_at'=>'2026-12-09 16:00:00','status'=>'in_progress'];
foreach([[50,'project-plan-on-track'],[75,'project-plan-ahead'],[25,'project-plan-late']] as [$percent,$color]){
    $row=$activity+['progress_evidence'=>json_encode(['progress_percent'=>$percent,'observed_at'=>'2026-12-09 11:59:00','status'=>'in_progress'],JSON_THROW_ON_ERROR)];
    $output=OfficeProjectPlanningGantt::render([$row],$now);
    check(str_contains($output,'class="project-plan-bar '.$color.'"'),'Incorrect progress color');
    $expectedFill = ['project-plan-on-track'=>'#22a559','project-plan-ahead'=>'#166534','project-plan-late'=>'#9333b7'][$color];
    check(str_contains($output,'fill="'.$expectedFill.'"'),'SVG fallback color missing');
    check(str_contains($output,'class="project-plan-actual"'),'Actual bar missing');
    check(str_contains($output,$percent.'% gemeld'),'Reported percentage missing');
}
$stale=$activity+['progress_evidence'=>json_encode(['progress_percent'=>75,'observed_at'=>'2026-12-08 12:00:00','status'=>'in_progress'])];
check(str_contains(OfficeProjectPlanningGantt::render([$stale],$now),'class="project-plan-bar project-plan-unknown"'),'Stale lead must not be green');
$future=$activity+['progress_evidence'=>json_encode(['progress_percent'=>75,'observed_at'=>'2026-12-09 13:00:00','status'=>'in_progress'])];
check(!str_contains(OfficeProjectPlanningGantt::render([$future],$now),'class="project-plan-actual"'),'Future evidence must be ignored');
$done=array_replace($activity,['status'=>'done','progress_evidence'=>json_encode(['progress_percent'=>100,'observed_at'=>'2026-12-09 11:00:00','status'=>'done'])]);
check(str_contains(OfficeProjectPlanningGantt::render([$done],$now),'Vroeg gereed'),'Actual completion timing missing');
echo "PROJECT_PLANNING_GANTT_RENDER_OK\n";
