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
$html = OfficeProjectPlanningGantt::render($rows);
check(str_contains($html, 'A-010 Werkvoorbereiding'), 'First activity absent');
check(str_contains($html, 'A-020 Montage'), 'Second activity absent');
check(!str_contains($html, '<script>'), 'HTML injection possible');
check(str_contains($html, '&lt;script&gt;'), 'Title not escaped');
check(!str_contains($html, 'A-030'), 'Unscheduled row incorrectly rendered');
check(substr_count($html, '<tr>') === 3, 'Unexpected row count');
check(str_contains($html, 'left:0.0000%'), 'First activity should start at zero');
echo "PROJECT_PLANNING_GANTT_RENDER_OK\n";
