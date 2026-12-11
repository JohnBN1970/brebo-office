<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceInput.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePlan.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceYearMatrix.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceReport.php';
require_once dirname(__DIR__).'/src/Maintenance/OfficeMaintenancePlanningBoard.php';

use Brebo\Office\Maintenance\OfficeMaintenanceInput;
use Brebo\Office\Maintenance\OfficeMaintenancePlan;
use Brebo\Office\Maintenance\OfficeMaintenanceYearMatrix;
use Brebo\Office\Maintenance\OfficeMaintenancePlanningBoard;

$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    $checks++;
    if (!$ok) throw new RuntimeException('PLANNING_BOARD_TEST: '.$message);
};
$check(OfficeMaintenancePlanningBoard::majorCode('310400', 'custom') === '31',
    'Classified element uses entered NL-SfB classification');
$check(OfficeMaintenancePlanningBoard::majorCode('', '41.01') === '41',
    'Numeric element code can provide a display group');
$check(OfficeMaintenancePlanningBoard::majorCode('custom', '310400') === '',
    'Never substitute a conflicting custom classification with an inferred code');
$check(OfficeMaintenancePlanningBoard::majorCode('', 'dak-zuid') === '',
    'Unclassified elements do not gain invented NL-SfB mappings');

foreach ([10,30,60] as $horizon) {
    $d = OfficeMaintenanceInput::defaults(2027);
    $d['settings']['horizon'] = $horizon;
    $d['elements'] = [
        ['id'=>'e1','code'=>'310100','name'=>'Kozijnen','classification'=>'310100','zone'=>'Gevel A',
            'quantity'=>10,'unit'=>'m2','condition_score'=>3,'condition_verified'=>true,
            'inspection_coverage'=>'inspected','inspection_date'=>'2026-12-10',
            'inspector'=>'Fictieve inspecteur','norm_reference'=>'Handmatige testbeoordeling'],
        ['id'=>'e2','code'=>'410100','name'=>'Vloer','zone'=>'Begane grond','quantity'=>15,'unit'=>'m2'],
        ['id'=>'e3','code'=>'interieur','name'=>'Ongeclassificeerd bouwdeel','zone'=>'Kamer',
            'quantity'=>1,'unit'=>'st'],
    ];
    $d['measures'] = [
        ['id'=>'m1','element_id'=>'e1','description'=>'Cyclisch schilderwerk','quantity'=>10,'unit'=>'m2',
            'unit_cost_cents'=>5000,'vat_bps'=>2100,'first_year'=>2027,'latest_year'=>2027,
            'cycle_years'=>5,'source'=>'Fictieve raming'],
        ['id'=>'m2','element_id'=>'e2','description'=>'Herstel vloer','quantity'=>15,'unit'=>'m2',
            'unit_cost_cents'=>500,'vat_bps'=>2100,'first_year'=>2028,'latest_year'=>2028,
            'cycle_years'=>0,'source'=>'Fictieve raming'],
        ['id'=>'m3','element_id'=>'e3','description'=>'Controle afwerking','quantity'=>1,'unit'=>'st',
            'unit_cost_cents'=>1000,'vat_bps'=>2100,'first_year'=>2029,'latest_year'=>2029,
            'cycle_years'=>0,'source'=>'Fictieve raming'],
    ];
    $d = OfficeMaintenanceInput::validate($d);
    $plan = OfficeMaintenancePlan::build($d);
    $building = ['id'=>25,'building_name'=>'Fictief gebouw 25'];
    $matrix = OfficeMaintenanceYearMatrix::forPlan($d, $plan, $building);
    $context = [
        'dossier'=>$d,'building'=>$building,'can_manage'=>true,'scenario_id'=>'basis'
    ];
    $html = OfficeMaintenancePlanningBoard::render($matrix,$context);
    $check(str_contains($html,'MJOP-planning met horizontaal doorlopende jaren'),
        'A named scroll region makes 60-year board keyboard accessible');
    $check(str_contains($html,'data-mjop-board-head="31"')
        && str_contains($html,'data-mjop-board-head="41"')
        && str_contains($html,'Geen vastgestelde hoofdcode'),
        'Numeric codes group separately from unclassified elements');
    $check(str_contains($html,'>Conditie</th>') && str_contains($html,'>Start plan</th>')
        && str_contains($html,'>Cyclus</th>') && str_contains($html,'>Eenheidsraming</th>'),
        'Planning has all requested metadata fields');
    $check(str_contains($html,'>2027</th>') && str_contains($html,'>'.(2027+$horizon-1).'</th>'),
        'All continuous plan years render');
    $check(str_contains($html,'Bewerken</a>') && str_contains($html,'tab=measures')
        && str_contains($html,'edit=m1'),
        'Editable board links to existing revisioned measure editor');
    $check(str_contains($html,'Jaartotaal · volledige selectie')
        && str_contains($html,'Filteren')===false
        && str_contains($html,'jaartotalen blijven die van de volledige selectie'),
        'Grand totals are explicitly unfiltered');
    $check(str_contains($html,'n.v.') && str_contains($html,'>3</td>'),
        'Only verified condition scores render and absent scores are unknown');
    $check(str_contains($html,'data-mjop-board-subtotal="31"'),
        'A classified group has an own amount subtotal');
    $check(str_contains($html,'data-measure-id="m1"') && str_contains($html,'data-year="2027"')
        && str_contains($html,'data-cents="60500"'),
        'HTTP planning cells retain exact cents while displaying rounded euros');
    $check(str_contains($html,'<option value="">Alle hoofdgroepen</option>')
        && str_contains($html,'<option value="__unclassified__">Niet geclassificeerd</option>')
        && str_contains($html,'data-mjop-board-major="__unclassified__"')
        && str_contains($html,'data-mjop-board-subtotal="__unclassified__"'),
        'Unclassified selection must not share the all-groups value');
    $check(str_contains($html,'€'), 'Actual planned costs display in euro');

    $context['can_manage'] = false;
    $viewerHtml = OfficeMaintenancePlanningBoard::render($matrix, $context);
    $check(!str_contains($viewerHtml,'Bewerken</a>')
        && !str_contains($viewerHtml,'edit=m1'), 'Read-only actor receives no edit links');
    $check(str_contains($viewerHtml,'Jaartotaal · volledige selectie'),
        'Read-only actor retains full year totals');
}
$board = file_get_contents(dirname(__DIR__).'/src/Maintenance/OfficeMaintenanceView.php');
$css = file_get_contents(dirname(__DIR__).'/resources/office-maintenance.css');
$js = file_get_contents(dirname(__DIR__).'/resources/office-maintenance.js');
$check(is_string($board) && str_contains($board,'OfficeMaintenancePlanningBoard::render($matrix,$c)'),
    'Planning panel calls new board instead of replacing existing report model');
$check(is_string($css) && str_contains($css,'.mjop-workbench.mjop-planning-mode'),
    'Planning mode has screen-wide stylesheet rather than inline width rules');
$check(is_string($js) && str_contains($js,'[data-mjop-board-controls]')
    && str_contains($js,'Jaartotalen blijven ongewijzigd'),
    'Client-side filters leave computed totals unchanged');
$check(is_string($css) && str_contains($css,'.mjop-standalone .mjop-workbench{width:100%;max-width:none;')
    && preg_match('~html\[data-office-theme=night\] body\.mjop-standalone\{[^}]*background:var\(--office-bg,#10141d\);color:#e7edf8;color-scheme:dark;~',$css)===1,
    'Standalone workspace retains full width and its own contrasting night background without the Office shell');
echo "MJOP_WIDE_PLANNING_BOARD_CONTRACTS_PASS checks=".$checks."\n";
