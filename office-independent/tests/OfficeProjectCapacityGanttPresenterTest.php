<?php
declare(strict_types=1);
require_once __DIR__.'/../src/Project/OfficeProjectCapacityGanttPresenter.php';
require_once __DIR__.'/../src/Project/OfficeProjectPortfolioGantt.php';
use Brebo\Office\Project\OfficeProjectCapacityGanttPresenter;
use Brebo\Office\Project\OfficeProjectPortfolioGantt;
function checkCapacity(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$projects = [
    ['id'=>11,'title'=>'Project A','status'=>'op schema','critical_note'=>'Bestaand risico','planned_start'=>'2026-12-01','planned_end'=>'2026-12-20'],
    ['id'=>12,'title'=>'Project B','status'=>'op schema','planned_start'=>'2026-12-01','planned_end'=>'2026-12-20'],
];
$capacity = [[
    'person_id'=>7,'date'=>'2026-12-04','status'=>'overbooked','overload_minutes'=>60,
    'projects'=>[11=>300,99=>240],
]];
$result = OfficeProjectCapacityGanttPresenter::enrich($projects,$capacity);
checkCapacity($result[0]['status']==='critical','visible affected project must be critical');
checkCapacity(str_contains($result[0]['critical_note'],'Bestaand risico'),'preserve existing warning');
checkCapacity(str_contains($result[0]['critical_note'],'60 min overbezet'),'show capacity warning');
checkCapacity($result[1]['status']==='op schema','unaffected project unchanged');
checkCapacity(!str_contains($result[0]['critical_note'],'99'),'do not expose unauthorized project ID');
$html = OfficeProjectPortfolioGantt::render($result,'/office-test');
checkCapacity(str_contains($html,'Personeelscapaciteit overschreden'),'warning must appear in Gantt');
checkCapacity(str_contains($html,'Bestaand risico'),'existing warning must appear in Gantt');
echo "OfficeProjectCapacityGanttPresenterTest OK\n";
